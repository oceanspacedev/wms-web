<?php

namespace App\Models;

use App\Jobs\SendPurchaseOrderToArsipJob;
use Database\Factories\PurchaseOrderArsipLinkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Satu PO di SCM Arsip yang menerima foto sebuah penerimaan barang.
 */
class PurchaseOrderArsipLink extends Model
{
    /** @use HasFactory<PurchaseOrderArsipLinkFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'purchase_order_id',
        'arsip_program_id',
        'po_sj_number',
        'status',
        'error_message',
        'sent_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PurchaseOrderArsipLink $link): void {
            $link->uuid ??= (string) Str::uuid();
        });
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * Pernah sampai di SCM Arsip. Dokumennya tidak bisa dihapus dari WMS, hanya dipindah ke PO lain.
     */
    public function wasSent(): bool
    {
        return $this->sent_at !== null;
    }

    /**
     * Yang akan dikirim saat ini: PO tujuan dan path foto. Job yang dibuat untuk isi lain sudah basi.
     *
     * @return list<?string>
     */
    public function payload(): array
    {
        $order = $this->purchaseOrder;

        return [
            $this->arsip_program_id,
            ...array_map(fn (string $field): ?string => $order?->getAttribute($field), array_keys(PurchaseOrder::PHOTO_FIELDS)),
        ];
    }

    /**
     * Tandai menunggu lalu kirim foto penerimaan ke SCM Arsip lewat antrean, setelah transaksi selesai,
     * supaya job membaca PO tujuan dan foto yang sudah tersimpan.
     */
    public function queueSending(): void
    {
        $this->update(['status' => self::STATUS_PENDING, 'error_message' => null]);

        SendPurchaseOrderToArsipJob::dispatch($this)->afterCommit();
    }
}
