<?php

namespace App\Models;

use App\Support\CorrectionField;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Satu perbaikan SJ atau penerimaan PO: siapa, kapan, kenapa, dan nilai lama serta baru tiap kolom. Statusnya
 * applied (langsung tersimpan) atau pending lalu approved, rejected, atau cancelled. Langkah persetujuannya
 * disalin dari jalur saat dikirim (correction_steps). Riwayat tetap ada walau datanya sudah dihapus.
 *
 * @property list<array{field: string, label: string, old: mixed, new: mixed}> $changes
 */
class Correction extends Model
{
    /** Morph alias, juga jenis data di jalur persetujuan. */
    public const TYPE_TRACKING_ORDER = 'tracking_order';

    public const TYPE_PURCHASE_ORDER = 'purchase_order';

    public const ACTION_UPDATE = 'update';

    public const ACTION_DELETE = 'delete';

    public const CHANNEL_APP = 'app';

    public const CHANNEL_PANEL = 'panel';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_APPLIED => 'Tersimpan',
        self::STATUS_PENDING => 'Menunggu persetujuan',
        self::STATUS_APPROVED => 'Disetujui',
        self::STATUS_REJECTED => 'Ditolak',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUS_COLORS = [
        self::STATUS_APPLIED => 'success',
        self::STATUS_PENDING => 'warning',
        self::STATUS_APPROVED => 'success',
        self::STATUS_REJECTED => 'danger',
        self::STATUS_CANCELLED => 'gray',
    ];

    /**
     * @var array<string, string>
     */
    public const CHANNEL_LABELS = [
        self::CHANNEL_APP => 'Aplikasi',
        self::CHANNEL_PANEL => 'Panel',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'request_id',
        'correctable_type',
        'correctable_id',
        'record_label',
        'action',
        'user_id',
        'user_name',
        'channel',
        'reason',
        'changes',
        'status',
        'reviewed_by',
        'reviewer_name',
        'reviewed_at',
        'review_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'correctable_id' => 'integer',
            'changes' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function correctable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<CorrectionStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(CorrectionStep::class)->orderBy('position');
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isDelete(): bool
    {
        return $this->action === self::ACTION_DELETE;
    }

    /**
     * Langkah yang sedang gilirannya: langkah menunggu yang pertama.
     */
    public function currentStep(): ?CorrectionStep
    {
        return $this->isPending() ? $this->steps->firstWhere('status', CorrectionStep::STATUS_WAITING) : null;
    }

    /**
     * Daftar kolom model data ini, untuk menampilkan nilai lama dan baru.
     *
     * @return array<string, CorrectionField>
     */
    public function fields(): array
    {
        $model = self::getActualClassNameForMorph($this->correctable_type);

        return $model::correctionFields();
    }

    /**
     * Nilai lama dan baru tiap kolom, siap tampil.
     *
     * @return list<array{field: string, label: string, kind: string, old: ?string, new: ?string}>
     */
    public function displayChanges(): array
    {
        $fields = $this->fields();

        // Di dalam model $this->changes adalah properti bawaan Eloquent (kolom yang baru berubah), bukan kolom ini
        return array_map(function (array $change) use ($fields): array {
            $field = $fields[$change['field']] ?? new CorrectionField($change['field'], $change['label']);

            return [
                'field' => $change['field'],
                'label' => $change['label'],
                'kind' => $field->kind(),
                'old' => $field->display($change['old']),
                'new' => $field->display($change['new']),
            ];
        }, $this->getAttribute('changes') ?? []);
    }
}
