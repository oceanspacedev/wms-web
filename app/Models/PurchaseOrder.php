<?php

namespace App\Models;

use App\Models\Concerns\HasOwner;
use Database\Factories\PurchaseOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrder extends Model
{
    /** @use HasFactory<PurchaseOrderFactory> */
    use HasFactory, HasOwner;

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
