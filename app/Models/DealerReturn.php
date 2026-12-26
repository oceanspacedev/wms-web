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

    public const CATEGORIES = [
        'FISIK' => 'Kerusakan fisik',
        'DOA' => 'Dead on Arrival',
        'DAP' => 'Dead at Purchase',
        'FRESH' => 'Retur Fresh',
    ];

    public const CATEGORY_DESCRIPTIONS = [
        'FISIK' => 'Unit mengalami cacat fisik saat diterima/dibuka (mis. bodi penyok, retak, atau segel bermasalah).',
        'DOA' => 'Dead on Arrival — unit mati total atau langsung bermasalah saat baru dibuka dari dus (belum dijual ke konsumen).',
        'DAP' => 'Dead at Purchase — unit mengalami kendala fungsi saat atau setelah dibeli konsumen akhir.',
        'FRESH' => 'Stok belum terjual, masih baru, belum digunakan, dan segel pabrik utuh. Foto dus tanpa membuka segel.',
    ];

    public const AWAITING_SIGNATURES = 'awaiting_signatures';

    public const STATUSES = [
        self::AWAITING_SIGNATURES => 'Menunggu tanda tangan dan stempel',
        'pending' => 'Menunggu verifikasi',
        'revision' => 'Perlu revisi',
        'rejected' => 'Ditolak',
        'approved' => 'Siap dikirim',
        'service' => 'Diarahkan ke Service Center',
        'awaiting_inspection' => 'Barang diterima · Dalam pemeriksaan',
        'awaiting_handover' => 'Menunggu serah terima',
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
        'invoice_adjustment' => 'Balik Nota',
        'credit' => 'Nota Kredit',
        'exchange' => 'Tukar Barang',
        'unchanged' => 'Dikembalikan tanpa penggantian',
    ];

    public const APPROVAL_NOTICE = 'Persetujuan ini hanya untuk pengiriman unit. Keputusan penggantian unit akan kami sampaikan setelah pemeriksaan fisik di depo.';

    public const INSPECTION_RESULTS = [
        'replacement' => 'Ganti unit baru',
        'unchanged' => 'Kembalikan ke dealer',
    ];

    private const FRESH_RESULTS = [
        'invoice_adjustment' => self::RESOLUTIONS['invoice_adjustment'],
        'credit' => self::RESOLUTIONS['credit'],
        'exchange' => self::RESOLUTIONS['exchange'],
        'unchanged' => 'Kembalikan ke Dealer',
    ];

    public const PROGRESS = [
        'awaiting_inspection' => 'Barang retur Anda sudah diterima di gudang dan sedang diperiksa. Kami akan mengabari Anda melalui WhatsApp setelah pemeriksaan selesai.',
        'shipped' => 'Resi pengiriman ke depo sudah tercatat. Simpan bukti pengiriman Anda.',
        'received' => 'Unit sudah diterima oleh depo.',
        'processing' => 'Unit sudah masuk tahap pemeriksaan. Hubungi admin untuk informasi lebih lanjut.',
        'resolved' => 'Hasil pemeriksaan retur sudah tersedia. Hubungi admin untuk tindak lanjut.',
        'returning' => 'Unit sudah dikirim kembali. Gunakan resi di bawah untuk melacak paket melalui ekspedisi.',
        'completed' => 'Pemeriksaan fisik sudah selesai. Simpan nomor retur ini sebagai referensi.',
    ];

    public const DECISIONS = [
        'approved' => 'Layak dikirim untuk pemeriksaan',
        'service' => 'Diarahkan ke Service Center',
        'rejected' => 'Tidak layak retur',
    ];

    public const REVIEW_LABELS = [
        'pending' => 'Menunggu keputusan',
        'awaiting_inspection' => 'Menunggu pemeriksaan',
    ] + self::STATUSES;

    public const ELIGIBILITY_LABELS = [
        'eligible' => 'Layak diretur',
        'ineligible' => 'Tidak layak diretur',
    ];

    private const ELIGIBLE_RESOLUTIONS = ['replacement', 'repair', 'refund', 'credit', 'invoice_adjustment', 'exchange'];

    public const PHOTOS = ['receipt' => 'Faktur pembelian', 'label' => 'Label IMEI dus', 'front' => 'Unit tampak depan', 'back' => 'Unit tampak belakang', 'accessories' => 'Kelengkapan unit', 'damage' => 'Detail kerusakan', 'sale' => 'Nota konsumen'];

    public const VIDEOS = ['unboxing' => 'Video unboxing', 'issue' => 'Video kendala'];

    public const CONDITIONAL = ['damage' => ['FISIK'], 'sale' => ['DAP'], 'unboxing' => ['FISIK', 'DOA'], 'issue' => ['DOA', 'DAP']];

    protected $fillable = ['dealer', 'pic', 'phone', 'invoice', 'purchased_at', 'sold_at', 'brand', 'product', 'imei', 'category', 'complaint'];

    protected $hidden = ['token', 'evidence', 'handover_recipient', 'handover_reference'];

    protected function casts(): array
    {
        return ['purchased_at' => 'date', 'sold_at' => 'date', 'handed_over_on' => 'date', 'evidence' => 'array', 'history' => 'array', 'form_fields' => 'array', 'additional_data' => 'array', 'service_center' => 'array'];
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
            $record->active_imei = in_array($record->status, ['rejected', 'completed', 'service'], true) ? null : $record->imei;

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

    public function localPhone(): string
    {
        return preg_replace('/^\+?628/', '08', $this->phone);
    }

    public function unitName(): string
    {
        return trim($this->brand.' '.$this->product) ?: '—';
    }

    public function damageSummary(): string
    {
        $answers = $this->additional_data ?? [];

        return implode(', ', array_map(
            static fn (string $type): string => $type === 'Lainnya' ? ($answers['other_damage'] ?? $type) : $type,
            $answers['damage_types'] ?? [],
        ));
    }

    public function number(): string
    {
        return 'RT-'.$this->created_at->format('Ym').'-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    public function reviewStatus(): string
    {
        return $this->status === 'revision' ? 'pending' : $this->status;
    }

    public function adminStatusLabel(): string
    {
        return self::REVIEW_LABELS[$this->status];
    }

    public function eligibility(): ?string
    {
        return match (true) {
            $this->status === 'rejected', $this->resolution === 'unchanged' => 'ineligible',
            in_array($this->resolution, self::ELIGIBLE_RESOLUTIONS, true) => 'eligible',
            default => null,
        };
    }

    public function scopeForEligibility(Builder $query, ?string $eligibility): Builder
    {
        return match ($eligibility) {
            'eligible' => $query->where('status', '!=', 'rejected')->whereIn('resolution', self::ELIGIBLE_RESOLUTIONS),
            'ineligible' => $query->where(fn (Builder $query): Builder => $query->where('status', 'rejected')->orWhere('resolution', 'unchanged')),
            default => $query,
        };
    }

    public function isFreshReturn(): bool
    {
        return $this->category === 'FRESH';
    }

    public function approvalNotice(): string
    {
        return $this->isFreshReturn()
            ? 'Persetujuan ini hanya untuk pengiriman unit. Kami akan menginformasikan hasil Retur Fresh setelah memeriksa kondisi unit, dus, dan segel di depo.'
            : self::APPROVAL_NOTICE;
    }

    public function canDealerPrint(): bool
    {
        return ! in_array($this->status, ['pending', 'revision', 'rejected', 'service'], true);
    }

    public function shippingNote(): ?string
    {
        return collect($this->history)->last(fn (array $event): bool => in_array($event['status'], [self::AWAITING_SIGNATURES, 'approved'], true)
            && filled($event['note'] ?? null))['note'] ?? null;
    }

    /** @return array<string, string> */
    public function inspectionResults(): array
    {
        return $this->isFreshReturn() ? self::FRESH_RESULTS : self::INSPECTION_RESULTS;
    }

    public function finalFormName(): string
    {
        return 'Formulir Final '.$this->number().'.'.pathinfo($this->evidence['final_form'], PATHINFO_EXTENSION);
    }

    /** @return array{imei_match: string, findings: string, final_confirmed: bool}|null */
    public function inspectionDetails(): ?array
    {
        return collect($this->history)->firstWhere('status', 'completed')['inspection'] ?? null;
    }

    public function requiresInspectionNote(?string $resolution): bool
    {
        return $resolution === 'unchanged' || ($this->isFreshReturn() && filled($resolution));
    }

    public function freshSettlementMessage(): ?string
    {
        if (! $this->isFreshReturn()) {
            return null;
        }

        return match ($this->resolution) {
            'invoice_adjustment' => 'Nilai unit yang diretur akan diperhitungkan sebagai pengurang tagihan pada faktur pembelian terkait.',
            'credit' => 'Nilai unit yang diretur akan dicatat sebagai saldo kredit untuk pembelian Anda berikutnya.',
            'exchange' => 'Unit yang diretur akan ditukar dengan barang lain sesuai keterangan admin.',
            'unchanged' => 'Unit belum memenuhi syarat Retur Fresh dan akan dikembalikan kepada Anda tanpa penggantian.',
            default => null,
        };
    }

    public function inspectionReason(): ?string
    {
        return collect($this->history)
            ->first(fn (array $event): bool => in_array($event['status'] ?? null, ['completed', 'awaiting_handover'], true) && filled($event['note'] ?? null))['note'] ?? null;
    }

    public function allowsService(): bool
    {
        return DealerReturnCategory::where('code', $this->subcategory ?? $this->category)
            ->where('allows_service', true)->exists();
    }

    /** @param array{imei_match: string, findings: string, final_confirmed: bool}|null $inspection */
    public function transition(string $status, ?string $note = null, ?User $reviewer = null, ?ServiceCenter $center = null, ?array $inspection = null): void
    {
        $allowed = $reviewer
            ? $this->exists && match ($this->status) {
                'pending', 'revision' => isset(self::DECISIONS[$status]),
                'approved' => $status === 'awaiting_inspection',
                'awaiting_inspection' => $status === 'completed' && isset($this->inspectionResults()[$this->resolution])
                    && filled($this->evidence['final_form'] ?? null)
                    && ($inspection['final_confirmed'] ?? false) === true
                    && in_array($inspection['imei_match'] ?? null, ['yes', 'no'], true)
                    && filled($inspection['findings'] ?? null)
                    && (! $this->requiresInspectionNote($this->resolution) || filled($note))
                    && ($this->resolution !== 'unchanged' || filled($this->evidence['inspection'] ?? null)),
                default => false,
            }
        : match ($status) {
            'pending' => ! $this->exists || $this->status === 'revision',
            'approved' => $this->exists && $this->status === self::AWAITING_SIGNATURES && filled($this->evidence['signed_form'] ?? null),
            default => false,
        };

        if (! $allowed) {
            throw ValidationException::withMessages(['status' => 'Keputusan tidak tersedia untuk pengajuan ini.']);
        }

        if ($reviewer && isset(self::DECISIONS[$status]) && blank($note)) {
            throw ValidationException::withMessages([
                'note' => $status === 'rejected' ? 'Alasan penolakan wajib diisi.' : 'Catatan untuk dealer wajib diisi.',
            ]);
        }

        if ($status === 'service') {
            if (! $this->allowsService()) {
                throw ValidationException::withMessages(['status' => 'Kategori ini tidak mengizinkan arahan ke Service Center.']);
            }

            $contact = ServiceCenter::active()->lockForUpdate()->find($center?->id)?->contact();
            if (! $contact || $contact !== $center?->contact()) {
                throw ValidationException::withMessages(['service_center_id' => 'Pilih kembali Service Center yang aktif.']);
            }

            $this->service_center = $contact;
        }

        if ($reviewer && $status === 'approved' && empty($this->evidence['signed_form'])) {
            $status = self::AWAITING_SIGNATURES;
        }

        $this->status = $status;
        $this->history = [...($this->history ?? []), [
            'status' => $status, 'note' => $note, 'at' => now()->format('d/m/Y H:i'),
            'user_id' => $reviewer?->id, 'by' => $reviewer?->name ?? $this->dealer,
            ...($status === 'completed' ? ['inspection' => $inspection] : []),
        ]];
        $this->save();
    }
}
