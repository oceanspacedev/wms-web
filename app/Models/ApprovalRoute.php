<?php

namespace App\Models;

use App\Support\ApprovalStep;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Jalur persetujuan perbaikan untuk satu depo (atau semua depo) dan satu jenis data (atau SJ dan PO): langkah
 * berurutan yang harus menyetujui. Tanpa langkah = perbaikan langsung tersimpan. Diatur super admin.
 *
 * @property list<array{type: string, user_ids?: list<int>}> $steps
 */
class ApprovalRoute extends Model
{
    /**
     * Jenis data yang bisa punya jalur sendiri; nilainya sama dengan correctable_type perbaikan.
     *
     * @var array<string, string>
     */
    public const KIND_LABELS = [
        Correction::TYPE_TRACKING_ORDER => 'SJ',
        Correction::TYPE_PURCHASE_ORDER => 'PO',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'depo_id',
        'kind',
        'steps',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'depo_id' => 'integer',
            'steps' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ApprovalRoute $route): void {
            $route->scope_key = self::scopeKey($route->depo_id, $route->kind);
            $route->steps = array_map(fn (ApprovalStep $step): array => $step->toArray(), $route->approvalSteps());
        });

        // Jalur bawaan selalu ada supaya setiap perbaikan punya jalur
        static::deleting(fn (ApprovalRoute $route): bool => ! $route->isDefault());
    }

    public static function scopeKey(?int $depoId, ?string $kind): string
    {
        return ($depoId ?? '*').'|'.($kind ?? '*');
    }

    /**
     * Jalur yang berlaku: depo dan jenis, lalu depo saja, lalu jenis saja, lalu bawaan.
     */
    public static function forScope(string $kind, ?int $depoId): self
    {
        return self::query()
            ->where(fn (Builder $query) => $query->whereNull('depo_id')->when($depoId !== null, fn (Builder $q) => $q->orWhere('depo_id', $depoId)))
            ->where(fn (Builder $query) => $query->whereNull('kind')->orWhere('kind', $kind))
            ->orderByRaw('depo_id is null')
            ->orderByRaw('kind is null')
            ->first()
            ?? new self(['steps' => [ApprovalStep::depoAdmin()->toArray()]]);
    }

    /**
     * @return BelongsTo<Depo, $this>
     */
    public function depo(): BelongsTo
    {
        return $this->belongsTo(Depo::class);
    }

    /**
     * @return list<ApprovalStep>
     */
    public function approvalSteps(): array
    {
        return array_map(fn (array $step): ApprovalStep => ApprovalStep::fromArray($step), array_values($this->steps ?? []));
    }

    public function isDefault(): bool
    {
        return $this->depo_id === null && $this->kind === null;
    }

    /**
     * "Semua depo, SJ dan PO" atau "Depo BANDUNG, PO".
     */
    public function scopeLabel(): string
    {
        $depo = $this->depo_id === null ? 'Semua depo' : 'Depo '.($this->depo?->nama ?? $this->depo_id);

        return $depo.', '.($this->kind === null ? 'SJ dan PO' : self::KIND_LABELS[$this->kind] ?? $this->kind);
    }

    /**
     * "Admin depo, lalu Dewi", atau keterangan langsung tersimpan bila tanpa langkah.
     */
    public function stepsLabel(): string
    {
        $steps = $this->approvalSteps();

        if ($steps === []) {
            return 'Langsung tersimpan, tanpa persetujuan';
        }

        $names = User::query()->whereKey(collect($steps)->flatMap(fn (ApprovalStep $step): array => $step->userIds)->all())->pluck('name', 'id');

        return collect($steps)
            ->map(fn (ApprovalStep $step): string => $step->type === ApprovalStep::DEPO_ADMIN
                ? 'Admin depo'
                : collect($step->userIds)->map(fn (int $id): string => $names[$id] ?? "Akun #{$id}")->implode(' atau '))
            ->implode(', lalu ');
    }
}
