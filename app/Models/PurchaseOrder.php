<?php

namespace App\Models;

use App\Models\Concerns\Correctable;
use App\Models\Concerns\HasOwner;
use App\Services\Corrections\CorrectionRefused;
use App\Support\CorrectionField;
use Database\Factories\PurchaseOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class PurchaseOrder extends Model
{
    /** @use HasFactory<PurchaseOrderFactory> */
    use Correctable, HasFactory, HasOwner;

    public const RECEIPT_COMPLETE = 'Lengkap';

    /**
     * What the warehouse found on arrival; anything but complete needs a note.
     *
     * @var list<string>
     */
    public const RECEIPT_STATUSES = [self::RECEIPT_COMPLETE, 'Kurang', 'Rusak'];

    /**
     * Foto penerimaan; nama kolomnya sama dengan nama field yang diterima SCM Arsip.
     *
     * @var array<string, string>
     */
    public const PHOTO_FIELDS = [
        'foto_do' => 'Foto DO',
        'foto_resi' => 'Foto Resi',
        'foto_penerimaan' => 'Foto Penerimaan',
    ];

    /**
     * Belum ada PO SCM Arsip yang dipilih untuk penerimaan ini.
     */
    public const ARSIP_STATUS_NONE = 'none';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'no_po',
        'no_do',
        'tanggal_do',
        'tanggal_datang',
        'nama_supplier',
        'nama_gudang',
        'alamat_gudang',
        'nama_kurir_ekspedisi',
        'no_resi',
        'penerima_gudang',
        'qty_koli',
        'qty_unit',
        'total_nominal',
        'keterangan_barang',
        'status_penerimaan',
        'catatan_gudang',
        'foto_do',
        'foto_resi',
        'foto_penerimaan',
        'address',
        'latitude',
        'longitude',
        'status_verifikasi_finance',
        'catatan_finance',
        'verified_by',
        'verified_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'tanggal_do' => 'date',
            'tanggal_datang' => 'date',
            'verified_at' => 'datetime',
            'total_nominal' => 'decimal:2',
            'qty_koli' => 'integer',
            'qty_unit' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    /**
     * Kolom yang boleh diperbaiki pencatat. Kolom panel saja tidak bisa diubah dari aplikasi.
     *
     * @return array<string, CorrectionField>
     */
    public static function correctionFields(): array
    {
        $photo = ['image', 'mimes:jpeg,png,jpg', 'max:12288'];

        return CorrectionField::keyed([
            new CorrectionField('no_do', 'No. DO', needsApproval: true, required: true, rules: ['string', 'max:100'], unique: true),
            // Memilih PO untuk penerimaan yang belum punya PO tidak perlu persetujuan
            new CorrectionField('arsip_program_id', 'PO SCM Arsip', CorrectionField::ARSIP_PO, needsApproval: true, freeWhenEmpty: true),
            new CorrectionField('no_po', 'Nomor PO', needsApproval: true, rules: ['string', 'max:100'], freeWhenEmpty: true),
            new CorrectionField('nama_supplier', 'Nama Supplier', needsApproval: true, required: true, rules: ['string', 'max:255']),
            new CorrectionField('tanggal_do', 'Tanggal DO', CorrectionField::DATE, rules: ['date']),
            new CorrectionField('tanggal_datang', 'Tanggal Datang', CorrectionField::DATE, needsApproval: true, rules: ['date']),
            new CorrectionField('qty_unit', 'Jumlah Unit', CorrectionField::INTEGER, needsApproval: true, required: true, rules: ['integer', 'min:0']),
            new CorrectionField('qty_koli', 'Jumlah Koli', CorrectionField::INTEGER, needsApproval: true, required: true, rules: ['integer', 'min:0']),
            new CorrectionField('status_penerimaan', 'Status Penerimaan', needsApproval: true, required: true, rules: ['string', Rule::in(self::RECEIPT_STATUSES)]),
            new CorrectionField('keterangan_barang', 'Keterangan Barang', rules: ['string', 'max:1000']),
            new CorrectionField('catatan_gudang', 'Catatan Gudang', rules: ['string', 'max:1000']),
            new CorrectionField('nama_kurir_ekspedisi', 'Kurir / Ekspedisi', rules: ['string', 'max:255']),
            new CorrectionField('no_resi', 'No. Resi', rules: ['string', 'max:100']),
            new CorrectionField('nama_gudang', 'Gudang Tujuan', rules: ['string', 'max:255']),
            new CorrectionField('alamat_gudang', 'Alamat Gudang', rules: ['string', 'max:1000']),
            new CorrectionField('foto_do', 'Foto DO', CorrectionField::PHOTO, needsApproval: true, required: true, rules: $photo, directory: 'purchase-orders/do'),
            new CorrectionField('foto_resi', 'Foto Resi', CorrectionField::PHOTO, needsApproval: true, rules: $photo, directory: 'purchase-orders/resi'),
            new CorrectionField('foto_penerimaan', 'Foto Penerimaan', CorrectionField::PHOTO, needsApproval: true, required: true, rules: $photo, directory: 'purchase-orders/penerimaan'),
            new CorrectionField('penerima_gudang', 'Penerima Gudang', needsApproval: true, panelOnly: true),
            new CorrectionField('total_nominal', 'Total Nilai PO', CorrectionField::MONEY, needsApproval: true, panelOnly: true),
            new CorrectionField('address', 'Lokasi Penerimaan', needsApproval: true, panelOnly: true),
            new CorrectionField('latitude', 'Latitude', CorrectionField::COORDINATE, needsApproval: true, panelOnly: true),
            new CorrectionField('longitude', 'Longitude', CorrectionField::COORDINATE, needsApproval: true, panelOnly: true),
        ]);
    }

    public function correctionLabel(): string
    {
        return "DO {$this->no_do}";
    }

    public function correctionFileIdentifier(): ?string
    {
        return $this->no_do;
    }

    /**
     * Isian akhir yang tidak sah: barang kurang atau rusak wajib dengan catatan.
     *
     * @param  array<string, mixed>  $values  nilai baru
     * @return array<string, string>
     */
    public function correctionErrors(array $values): array
    {
        $status = array_key_exists('status_penerimaan', $values) ? $values['status_penerimaan'] : $this->status_penerimaan;
        $note = array_key_exists('catatan_gudang', $values) ? $values['catatan_gudang'] : $this->catatan_gudang;

        return $status !== self::RECEIPT_COMPLETE && blank($note)
            ? ['catatan_gudang' => 'Catatan wajib diisi jika barang kurang atau rusak.']
            : [];
    }

    /**
     * Foto atau No. DO yang berubah dikirim ulang ke setiap PO di SCM Arsip (nomor DO ada di nama fotonya);
     * PO SCM Arsip yang diganti memindahkan fotonya.
     *
     * @param  array<string, mixed>  $values
     */
    public function applyCorrection(array $values, string $channel): void
    {
        $choosesArsip = array_key_exists('arsip_program_id', $values);
        $chosen = $values['arsip_program_id'] ?? [];
        unset($values['arsip_program_id']);

        $this->forceFill($values)->save();
        $resend = $this->wasChanged(['no_do', ...array_keys(self::PHOTO_FIELDS)]);
        $queued = $choosesArsip ? $this->replaceArsipLinks($chosen) : [];

        if ($resend) {
            $this->arsipLinks()->whereKeyNot($queued)->get()->each->queueSending();
        }

        $this->unsetRelation('arsipLinks');
    }

    /**
     * Samakan tautan dengan PO yang dipilih. Tautan yang dilepas dipakai ulang untuk PO yang baru dipilih
     * (uuid tetap, SCM Arsip memindahkan dokumennya). Tautan yang fotonya sudah terkirim tidak bisa dilepas
     * begitu saja karena WMS tidak bisa menghapus dokumen di SCM Arsip. Nomor PO mengikuti pilihan.
     *
     * @param  list<array{program_id: string, no_po: ?string}>  $chosen
     * @return list<int> tautan yang dikirim
     */
    public function replaceArsipLinks(array $chosen): array
    {
        $this->assertArsipReplaceable($chosen);

        $programIds = array_column($chosen, 'program_id');
        $numbers = array_column($chosen, 'no_po', 'program_id');
        $added = $this->addedArsipPrograms($programIds);
        $released = $this->releasedArsipLinks($programIds);
        $queued = [];

        foreach ($released as $index => $link) {
            $programId = $added[$index] ?? null;

            if ($programId === null) {
                $link->delete();

                continue;
            }

            $link->update(['arsip_program_id' => $programId, 'po_sj_number' => $numbers[$programId] ?? null]);
            $link->queueSending();
            $queued[] = $link->id;
        }

        foreach (array_slice($added, $released->count()) as $programId) {
            $link = $this->arsipLinks()->create(['arsip_program_id' => $programId, 'po_sj_number' => $numbers[$programId] ?? null]);
            $link->queueSending();
            $queued[] = $link->id;
        }

        $poNumbers = $this->arsipLinks()->get()
            ->sortBy(fn (PurchaseOrderArsipLink $link): int => (int) array_search($link->arsip_program_id, $programIds, true))
            ->map(fn (PurchaseOrderArsipLink $link): ?string => $link->po_sj_number)
            ->filter(fn (?string $number): bool => filled($number));

        if ($poNumbers->isNotEmpty()) {
            $this->update(['no_po' => $poNumbers->implode(', ')]);
        }

        return $queued;
    }

    /**
     * Tolak pilihan yang melepas PO yang fotonya sudah ada di SCM Arsip tanpa menggantinya.
     *
     * @param  list<array{program_id: string, no_po: ?string}>  $chosen
     *
     * @throws CorrectionRefused
     */
    public function assertArsipReplaceable(array $chosen): void
    {
        $programIds = array_column($chosen, 'program_id');
        $stillSent = $this->releasedArsipLinks($programIds)
            ->slice(count($this->addedArsipPrograms($programIds)))
            ->filter(fn (PurchaseOrderArsipLink $link): bool => $link->wasSent());

        if ($stillSent->isNotEmpty()) {
            throw new CorrectionRefused(
                'PO tidak bisa dilepas. Fotonya sudah ada di SCM Arsip ('.$stillSent->map(fn (PurchaseOrderArsipLink $link): string => $link->po_sj_number ?: $link->arsip_program_id)->implode(', ')
                    .') dan tidak bisa dihapus dari WMS. Ganti dengan PO yang benar, atau minta tim SCM menghapusnya di SCM Arsip.',
                'arsip_program_id',
            );
        }
    }

    /**
     * @param  list<string>  $programIds
     * @return list<string>
     */
    private function addedArsipPrograms(array $programIds): array
    {
        return array_values(array_diff($programIds, $this->arsipLinks()->pluck('arsip_program_id')->all()));
    }

    /**
     * Tautan yang tidak dipilih lagi; yang sudah terkirim dipasangkan lebih dulu dengan PO baru, supaya diganti, bukan ditolak.
     *
     * @param  list<string>  $programIds
     * @return Collection<int, PurchaseOrderArsipLink>
     */
    private function releasedArsipLinks(array $programIds): Collection
    {
        return $this->arsipLinks()->orderBy('id')->get()
            ->whereNotIn('arsip_program_id', $programIds)
            ->sortByDesc(fn (PurchaseOrderArsipLink $link): bool => $link->wasSent())
            ->values();
    }

    /**
     * PO di SCM Arsip yang menerima foto penerimaan ini.
     *
     * @return HasMany<PurchaseOrderArsipLink, $this>
     */
    public function arsipLinks(): HasMany
    {
        return $this->hasMany(PurchaseOrderArsipLink::class);
    }

    /**
     * Path foto yang terisi, per kolom.
     *
     * @return array<string, string>
     */
    public function photoPaths(): array
    {
        return collect(array_keys(self::PHOTO_FIELDS))
            ->mapWithKeys(fn (string $field): array => [$field => $this->getAttribute($field)])
            ->filter(fn (?string $path): bool => filled($path))
            ->all();
    }

    /**
     * Status kiriman ke SCM Arsip; dengan beberapa PO, yang terburuk: gagal, lalu menunggu, lalu terkirim.
     */
    public function arsipStatus(): string
    {
        $statuses = $this->arsipLinks->pluck('status');

        foreach ([PurchaseOrderArsipLink::STATUS_FAILED, PurchaseOrderArsipLink::STATUS_PENDING, PurchaseOrderArsipLink::STATUS_SENT] as $status) {
            if ($statuses->contains($status)) {
                return $status;
            }
        }

        return self::ARSIP_STATUS_NONE;
    }

    /**
     * Sebab foto belum sampai di SCM Arsip, per PO.
     */
    public function arsipErrors(): ?string
    {
        return $this->arsipLinks
            ->filter(fn (PurchaseOrderArsipLink $link): bool => filled($link->error_message))
            ->map(fn (PurchaseOrderArsipLink $link): string => ($link->po_sj_number ? "{$link->po_sj_number}: " : '').$link->error_message)
            ->implode('; ') ?: null;
    }

    /**
     * Penerimaan dengan status kiriman SCM Arsip tertentu, dihitung sama seperti arsipStatus().
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function whereArsipStatus(Builder $query, string $status): void
    {
        match ($status) {
            PurchaseOrderArsipLink::STATUS_FAILED => $query
                ->whereHas('arsipLinks', fn (Builder $links) => $links->where('status', PurchaseOrderArsipLink::STATUS_FAILED)),
            PurchaseOrderArsipLink::STATUS_PENDING => $query
                ->whereHas('arsipLinks', fn (Builder $links) => $links->where('status', PurchaseOrderArsipLink::STATUS_PENDING))
                ->whereDoesntHave('arsipLinks', fn (Builder $links) => $links->where('status', PurchaseOrderArsipLink::STATUS_FAILED)),
            PurchaseOrderArsipLink::STATUS_SENT => $query
                ->whereHas('arsipLinks')
                ->whereDoesntHave('arsipLinks', fn (Builder $links) => $links->where('status', '!=', PurchaseOrderArsipLink::STATUS_SENT)),
            default => $query->whereDoesntHave('arsipLinks'),
        };
    }

    /**
     * Barang yang datang pada tanggal tersebut; tanpa tanggal datang ikut tanggal dicatat.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function onDay(Builder $query, string $date): void
    {
        $query->where(function (Builder $q) use ($date): void {
            $q->whereDate('tanggal_datang', $date)
                ->orWhere(function (Builder $sub) use ($date): void {
                    $sub->whereNull('tanggal_datang')
                        ->whereDate('created_at', $date);
                });
        });
    }
}
