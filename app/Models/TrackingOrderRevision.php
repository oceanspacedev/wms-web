<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat perbaikan satu surat jalan: nilai sebelum dan sesudah tiap kolom yang diperbaiki sistem
 * dari foto nota (atau dikembalikan admin), lengkap dengan provider/model AI dan hasil baca mentahnya.
 *
 * @property list<array{field: string, label: string, old: mixed, new: mixed, read: ?string, confidence: ?string, applied: bool, reason: ?string}>|null $field_changes
 */
class TrackingOrderRevision extends Model
{
    public const SOURCE_AI_VERIFICATION = 'ai_verification';

    /** Dinilai ulang dari bacaan AI yang tersimpan setelah data pengiriman masuk (AI tidak dipanggil lagi). */
    public const SOURCE_REEVALUATION = 'reevaluation';

    public const SOURCE_REVERT = 'revert';

    /** Riwayat yang memperbaiki isian dari foto nota (dan bisa dikembalikan). */
    public const REPAIR_SOURCES = [self::SOURCE_AI_VERIFICATION, self::SOURCE_REEVALUATION];

    /**
     * @var array<string, string>
     */
    public const SOURCE_LABELS = [
        self::SOURCE_AI_VERIFICATION => 'Verifikasi Nota',
        self::SOURCE_REEVALUATION => 'Dinilai ulang (data pengiriman)',
        self::SOURCE_REVERT => 'Pengembalian',
    ];

    /** Ada kolom yang diperbaiki dari foto dan tidak ada yang perlu dicek. */
    public const STATUS_APPLIED = 'applied';

    /** Foto terbaca dan isian sudah sesuai. */
    public const STATUS_NO_CHANGE = 'no_change';

    /** Ada kolom yang beda dengan foto tapi tulisannya kurang jelas: kolom itu tidak diubah dan perlu dicek admin (kolom lain bisa saja sudah diperbaiki). */
    public const STATUS_NEEDS_REVIEW = 'needs_review';

    /** Foto tidak ada / tidak bisa dibaca / semua provider AI gagal. */
    public const STATUS_FAILED = 'failed';

    /** Perbaikan sudah dikembalikan ke nilai lama (di riwayat maupun di surat jalannya). */
    public const STATUS_REVERTED = 'reverted';

    /** Kolom yang ragu sudah diputuskan admin (hanya di surat jalan, saat form disimpan). */
    public const STATUS_REVIEWED = 'reviewed';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_APPLIED => 'Diperbaiki',
        self::STATUS_NO_CHANGE => 'Sudah sesuai',
        self::STATUS_NEEDS_REVIEW => 'Perlu dicek',
        self::STATUS_FAILED => 'Gagal',
        self::STATUS_REVERTED => 'Dikembalikan',
        self::STATUS_REVIEWED => 'Dicek admin',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUS_COLORS = [
        self::STATUS_APPLIED => 'success',
        self::STATUS_NO_CHANGE => 'gray',
        self::STATUS_NEEDS_REVIEW => 'warning',
        self::STATUS_FAILED => 'danger',
        self::STATUS_REVERTED => 'info',
        self::STATUS_REVIEWED => 'primary',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tracking_order_id',
        'user_id',
        'source',
        'status',
        'provider',
        'model',
        'field_changes',
        'extraction',
        'error_message',
        'reverted_by_revision_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'field_changes' => 'array',
            'extraction' => 'array',
        ];
    }

    /**
     * @return BelongsTo<TrackingOrder, $this>
     */
    public function trackingOrder(): BelongsTo
    {
        return $this->belongsTo(TrackingOrder::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return list<array{field: string, label: string, old: mixed, new: mixed, read: ?string, confidence: ?string, applied: bool, reason: ?string}>
     */
    public function appliedChanges(): array
    {
        return array_values(array_filter($this->field_changes ?? [], fn (array $change): bool => (bool) ($change['applied'] ?? false)));
    }

    public function canBeReverted(): bool
    {
        return in_array($this->source, self::REPAIR_SOURCES, true)
            && $this->status !== self::STATUS_REVERTED
            && $this->appliedChanges() !== [];
    }
}
