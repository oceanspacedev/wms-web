<?php

namespace App\Models;

use App\Support\WhatsAppNumber;
use Database\Factories\DealerReturnFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DealerReturn extends Model
{
    /** @use HasFactory<DealerReturnFactory> */
    use HasFactory;

    public const MAX_DAYS = 45;

    public const CATEGORIES = ['FISIK' => 'Kerusakan fisik', 'DOA' => 'Dead on Arrival', 'DAP' => 'Dead at Purchase'];

    public const CATEGORY_DESCRIPTIONS = [
        'FISIK' => 'Unit mengalami cacat fisik saat diterima/dibuka (mis. bodi penyok, retak, atau segel bermasalah).',
        'DOA' => 'Dead on Arrival — unit mati total atau langsung bermasalah saat baru dibuka dari dus (belum dijual ke konsumen).',
        'DAP' => 'Dead at Purchase — unit mengalami kendala fungsi saat atau setelah dibeli konsumen akhir.',
    ];

    public const STATUSES = [
        'pending' => 'Menunggu verifikasi',
        'revision' => 'Perlu revisi',
        'rejected' => 'Ditolak',
        'approved' => 'Disetujui untuk dikirim',
        'shipped' => 'Dalam pengiriman ke depo',
        'received' => 'Unit diterima depo',
        'processing' => 'Sedang diperiksa',
        'resolved' => 'Hasil retur tersedia',
        'returning' => 'Dalam pengiriman ke dealer',
        'completed' => 'Selesai',
    ];

    public const RESOLUTIONS = [
        'replacement' => 'Diganti dengan unit baru',
        'repair' => 'Perbaikan unit',
        'refund' => 'Pengembalian dana',
        'credit' => 'Nota kredit',
        'unchanged' => 'Dikembalikan tanpa penggantian',
    ];

    public const PROGRESS = [
        'shipped' => 'Resi pengiriman ke depo sudah tercatat. Simpan bukti pengiriman Anda.',
        'received' => 'Unit sudah diterima oleh depo.',
        'processing' => 'Unit sudah masuk tahap pemeriksaan. Hubungi admin untuk informasi lebih lanjut.',
        'resolved' => 'Hubungi admin untuk mengatur serah terima hasil retur.',
        'returning' => 'Unit sudah dikirim kembali. Gunakan resi di bawah untuk melacak paket melalui ekspedisi.',
        'completed' => 'Admin telah mencatat serah terima. Simpan nomor retur ini sebagai referensi.',
    ];

    public const DECISIONS = [
        'approved' => 'Layak retur',
        'rejected' => 'Tidak layak retur',
    ];

    public const REVIEW_LABELS = ['pending' => 'Menunggu keputusan'] + self::DECISIONS;

    public const REVIEW_GROUPS = [
        'pending' => ['pending', 'revision'],
        'approved' => ['approved', 'shipped', 'received', 'processing', 'resolved', 'returning', 'completed'],
        'rejected' => ['rejected'],
    ];

    public const PHOTOS = ['receipt' => 'Faktur pembelian', 'label' => 'Label IMEI dus', 'front' => 'Unit tampak depan', 'back' => 'Unit tampak belakang', 'accessories' => 'Kelengkapan unit', 'damage' => 'Detail kerusakan', 'sale' => 'Nota konsumen'];

    public const VIDEOS = ['unboxing' => 'Video unboxing', 'issue' => 'Video kendala'];

    public const CONDITIONAL = ['damage' => ['FISIK'], 'sale' => ['DAP'], 'unboxing' => ['FISIK', 'DOA'], 'issue' => ['DOA', 'DAP']];

    protected $fillable = ['dealer', 'pic', 'phone', 'invoice', 'purchased_at', 'sold_at', 'brand', 'product', 'imei', 'category', 'complaint'];

    protected $hidden = ['token', 'evidence', 'handover_recipient', 'handover_reference'];

    protected function casts(): array
    {
        return ['purchased_at' => 'date', 'sold_at' => 'date', 'handed_over_on' => 'date', 'evidence' => 'array', 'history' => 'array', 'form_fields' => 'array', 'additional_data' => 'array'];
    }

    public function categoryLabel(): string
    {
        return $this->category_label ?? $this->category.' · '.(self::CATEGORIES[$this->category] ?? $this->category);
    }

    protected static function booted(): void
    {
        static::creating(function (self $record): void {
            $record->token = Str::uuid()->toString();
        });
        static::saving(function (self $record): void {
            $record->active_imei = in_array($record->status, ['rejected', 'completed'], true) ? null : $record->imei;

            $normalizedPhone = WhatsAppNumber::normalize($record->phone);
            if ($normalizedPhone !== '') {
                $record->phone = $normalizedPhone;
            }
        });
    }

    /**
     * Cocokkan nomor WhatsApp dealer dalam format terstandar maupun format lokal lama (08... / +628...).
     */
    public function scopeForPhone(Builder $query, string $phone): Builder
    {
        $normalized = WhatsAppNumber::normalize($phone);
        $candidates = array_values(array_unique(array_filter([
            $normalized,
            '+'.$normalized,
            str_starts_with($normalized, '62') ? '0'.substr($normalized, 2) : null,
            trim($phone),
        ])));

        return $query->whereIn('phone', $candidates);
    }

    /** @return array<string, array{label: string, type: string, mode: string}> */
    public function submissionFields(): array
    {
        return $this->form_fields ?? (new DealerReturnCategory(['code' => $this->category]))->formFields();
    }

    public function unitName(): string
    {
        return trim($this->brand.' '.$this->product) ?: '—';
    }

    public function number(): string
    {
        return 'RT-'.$this->created_at->format('Ym').'-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    public function reviewStatus(): string
    {
        if ($this->resolution === 'unchanged') {
            return 'rejected';
        }

        foreach (self::REVIEW_GROUPS as $decision => $statuses) {
            if (in_array($this->status, $statuses, true)) {
                return $decision;
            }
        }

        return $this->status;
    }

    public function scopeForReviewStatus(Builder $query, string $decision): Builder
    {
        $statuses = self::REVIEW_GROUPS[$decision] ?? null;
        if (! $statuses) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($statuses, $decision): void {
            $query->whereIn('status', $statuses);

            if ($decision === 'rejected') {
                $query->orWhere('resolution', 'unchanged');
            } else {
                $query->where(fn (Builder $query): Builder => $query->whereNull('resolution')->orWhere('resolution', '!=', 'unchanged'));
            }
        });
    }

    public function transition(string $status, ?string $note = null, ?User $reviewer = null): void
    {
        $allowed = $reviewer
            ? $this->exists && $this->reviewStatus() === 'pending' && isset(self::DECISIONS[$status])
            : $status === 'pending' && (! $this->exists || $this->status === 'revision');

        if (! $allowed) {
            throw ValidationException::withMessages(['status' => 'Keputusan tidak tersedia untuk pengajuan ini.']);
        }

        if ($reviewer && blank($note)) {
            throw ValidationException::withMessages([
                'note' => $status === 'rejected' ? 'Alasan penolakan wajib diisi.' : 'Catatan untuk dealer wajib diisi.',
            ]);
        }

        $this->status = $status;
        $this->history = [...($this->history ?? []), [
            'status' => $status, 'note' => $note, 'at' => now()->format('d/m/Y H:i'),
            'user_id' => $reviewer?->id, 'by' => $reviewer?->name ?? $this->dealer,
        ]];
        $this->save();
    }
}
