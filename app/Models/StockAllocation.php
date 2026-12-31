<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu kali hitung saran alokasi stok antar gudang dari file stok, penjualan & incoming.
 */
class StockAllocation extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'upload_id',
        'badan_usaha_id',
        'file_name',
        'stock_date',
        'sales_import_id',
        'sales_sheet',
        'import_issue',
        'sales_start',
        'sales_end',
        'target_dos',
        'use_brand_targets',
        'direct_transfer',
        'min_transfer_qty',
        'warehouse_count',
        'sku_count',
        'transfer_count',
        'transfer_qty',
        'po_qty_before',
        'po_qty_after',
        'created_by',
    ];

    protected static function booted(): void
    {
        // Dokumen mutasi adalah riwayat barang yang dipindah; alokasinya tidak boleh dihapus (dokumen ikut terhapus)
        static::deleting(fn (StockAllocation $allocation): bool => ! $allocation->mutations()->exists());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stock_date' => 'date',
            'sales_start' => 'date',
            'sales_end' => 'date',
            'target_dos' => 'integer',
            'use_brand_targets' => 'boolean',
            'direct_transfer' => 'boolean',
            'min_transfer_qty' => 'integer',
            'warehouse_count' => 'integer',
            'sku_count' => 'integer',
            'transfer_count' => 'integer',
            'transfer_qty' => 'integer',
            'po_qty_before' => 'integer',
            'po_qty_after' => 'integer',
        ];
    }

    /** @return HasMany<StockAllocation, $this> */
    public function uploadAllocations(): HasMany
    {
        return $this->hasMany(self::class, 'upload_id', 'upload_id');
    }

    /**
     * @return HasMany<StockAllocationLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(StockAllocationLine::class);
    }

    /**
     * @return HasMany<StockAllocationTransfer, $this>
     */
    public function transfers(): HasMany
    {
        return $this->hasMany(StockAllocationTransfer::class);
    }

    /**
     * @return HasMany<StockMutation, $this>
     */
    public function mutations(): HasMany
    {
        return $this->hasMany(StockMutation::class);
    }

    /**
     * @return BelongsTo<BadanUsaha, $this>
     */
    public function badanUsaha(): BelongsTo
    {
        return $this->belongsTo(BadanUsaha::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Laporan penjualan yang dipakai sebagai angka laku (alokasi dari laporan stok ERP).
     *
     * @return BelongsTo<CsaImport, $this>
     */
    public function salesImport(): BelongsTo
    {
        return $this->belongsTo(CsaImport::class, 'sales_import_id');
    }

    public function salesSource(): string
    {
        return match (true) {
            $this->sales_sheet !== null => 'Excel gabungan',
            ! $this->usesStockReport() => 'File DOS',
            $this->import_issue !== null && $this->sales_import_id === null => 'Belum tersedia',
            default => 'Penjualan CSA',
        };
    }

    public function usesStockReport(): bool
    {
        return $this->stock_date !== null;
    }

    /**
     * Persentase kebutuhan PO yang tertutup oleh transfer antar gudang.
     */
    public function poReductionPercent(): int
    {
        return $this->po_qty_before > 0
            ? (int) round(($this->po_qty_before - $this->po_qty_after) / $this->po_qty_before * 100)
            : 0;
    }
}
