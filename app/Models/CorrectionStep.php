<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Salinan satu langkah jalur persetujuan pada sebuah perbaikan, berikut siapa yang memutuskannya.
 */
class CorrectionStep extends Model
{
    public const STATUS_WAITING = 'waiting';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** Tanpa penyetuju selain pengaju, atau tidak diperlukan lagi setelah perbaikan diputuskan atau dibatalkan. */
    public const STATUS_SKIPPED = 'skipped';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_WAITING => 'Menunggu',
        self::STATUS_APPROVED => 'Disetujui',
        self::STATUS_REJECTED => 'Ditolak',
        self::STATUS_SKIPPED => 'Dilewati',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUS_COLORS = [
        self::STATUS_WAITING => 'warning',
        self::STATUS_APPROVED => 'success',
        self::STATUS_REJECTED => 'danger',
        self::STATUS_SKIPPED => 'gray',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'correction_id',
        'position',
        'label',
        'kind',
        'depo_id',
        'user_ids',
        'status',
        'decided_by',
        'decider_name',
        'decided_at',
        'note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'depo_id' => 'integer',
            'user_ids' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Correction, $this>
     */
    public function correction(): BelongsTo
    {
        return $this->belongsTo(Correction::class);
    }

    public function isWaiting(): bool
    {
        return $this->status === self::STATUS_WAITING;
    }
}
