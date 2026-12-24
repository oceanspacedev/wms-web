<?php

namespace App\Services\Corrections;

use App\Models\ApprovalRoute;
use App\Models\Correction;
use App\Models\CorrectionStep;
use App\Models\Depo;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Support\ApprovalStep;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Siapa yang menyetujui: satu-satunya tempat yang menerjemahkan langkah jalur menjadi akun. Admin depo = akun
 * ber-role admin di depo pencatat; akun tertentu = akun yang disebut; super admin = semua super admin. Pengaju
 * tidak pernah termasuk. super_admin boleh memutuskan perbaikan mana pun yang menunggu.
 */
class CorrectionApprovers
{
    public const ADMIN_ROLE = 'admin';

    public const SUPER_ADMIN_ROLE = 'super_admin';

    /**
     * Langkah untuk perbaikan baru, disalin dari jalur yang berlaku. Langkah tanpa penyetuju dilewati; bila tidak ada
     * yang tersisa, super admin yang menyetujui. Null = jalurnya tanpa langkah, jadi langsung tersimpan.
     *
     * @return list<array{position: int, label: string, kind: string, depo_id: ?int, user_ids: ?list<int>, status: string}>|null
     */
    public function stepsFor(TrackingOrder|PurchaseOrder $record, User $requester): ?array
    {
        $depoId = $this->recorderDepoId($record);
        $routeSteps = ApprovalRoute::forScope($record->getMorphClass(), $depoId)->approvalSteps();

        if ($routeSteps === []) {
            return null;
        }

        $steps = [];

        foreach ($routeSteps as $step) {
            $kind = $step->type;
            $stepDepoId = $kind === ApprovalStep::DEPO_ADMIN ? $depoId : null;
            $userIds = $kind === ApprovalStep::USERS ? $step->userIds : null;

            $steps[] = [
                'position' => count($steps) + 1,
                'label' => $this->label($kind, $stepDepoId, $userIds ?? []),
                'kind' => $kind,
                'depo_id' => $stepDepoId,
                'user_ids' => $userIds,
                'status' => $this->query($kind, $stepDepoId, $userIds ?? [], $requester->id)->exists()
                    ? CorrectionStep::STATUS_WAITING
                    : CorrectionStep::STATUS_SKIPPED,
            ];
        }

        if (! in_array(CorrectionStep::STATUS_WAITING, array_column($steps, 'status'), true)) {
            $steps[] = [
                'position' => count($steps) + 1,
                'label' => $this->label(ApprovalStep::SUPER_ADMIN, null, []),
                'kind' => ApprovalStep::SUPER_ADMIN,
                'depo_id' => null,
                'user_ids' => null,
                'status' => CorrectionStep::STATUS_WAITING,
            ];
        }

        return $steps;
    }

    /**
     * Penyetuju sebuah langkah saat ini (akun bisa berganti role atau dihapus sejak perbaikan dikirim).
     *
     * @return Collection<int, User>
     */
    public function approversOf(CorrectionStep $step): Collection
    {
        return $this->query($step->kind, $step->depo_id, $step->user_ids ?? [], $step->correction->user_id)->get();
    }

    /**
     * Boleh memutuskan perbaikan ini sekarang: bukan pengajunya, dan super admin atau penyetuju langkah yang sedang giliran.
     */
    public function canDecide(Correction $correction, User $user): bool
    {
        if (! $correction->isPending() || $correction->user_id === $user->id) {
            return false;
        }

        return $this->isSuperAdmin($user) || $this->isTurnOf($correction, $user);
    }

    /**
     * Langkah yang sedang giliran menyebut orang ini (super admin tidak otomatis termasuk).
     */
    public function isTurnOf(Correction $correction, User $user): bool
    {
        $step = $correction->currentStep();

        return $step !== null
            && $correction->user_id !== $user->id
            && $this->query($step->kind, $step->depo_id, $step->user_ids ?? [], $correction->user_id)->whereKey($user->id)->exists();
    }

    /**
     * Perbaikan menunggu yang sedang menjadi giliran orang ini.
     *
     * @return list<int>
     */
    public function turnIds(User $user): array
    {
        return Correction::query()
            ->pending()
            ->where(fn (Builder $query) => $query->whereNull('user_id')->orWhere('user_id', '!=', $user->id))
            ->with('steps')
            ->get()
            ->filter(fn (Correction $correction): bool => $this->isTurnOf($correction, $user))
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * Bisa memutuskan sesuatu: super admin, admin sebuah depo, atau disebut di jalur atau di langkah yang menunggu.
     */
    public function canDecideAnything(User $user): bool
    {
        if ($this->isSuperAdmin($user) || ($user->depo_id !== null && $user->hasRole(self::ADMIN_ROLE))) {
            return true;
        }

        $namedInRoute = ApprovalRoute::query()->get()
            ->contains(fn (ApprovalRoute $route): bool => collect($route->approvalSteps())->contains(fn (ApprovalStep $step): bool => in_array($user->id, $step->userIds, true)));

        return $namedInRoute || CorrectionStep::query()
            ->where('status', CorrectionStep::STATUS_WAITING)
            ->whereJsonContains('user_ids', $user->id)
            ->exists();
    }

    /**
     * Label langkah seperti yang dibaca orang: "Admin depo BANDUNG", "Dewi atau Rina", "Super admin".
     *
     * @param  list<int>  $userIds
     */
    public function label(string $kind, ?int $depoId, array $userIds): string
    {
        return match ($kind) {
            ApprovalStep::DEPO_ADMIN => trim('Admin depo '.($depoId !== null ? Depo::query()->whereKey($depoId)->value('nama') : '')),
            ApprovalStep::USERS => User::query()->whereKey($userIds)->orderBy('name')->pluck('name')->implode(' atau ') ?: 'Akun yang sudah dihapus',
            default => 'Super admin',
        };
    }

    /**
     * Depo pencatat data: admin depo dan jalur per depo mengikuti depo akun yang mencatatnya.
     */
    public function recorderDepoId(TrackingOrder|PurchaseOrder $record): ?int
    {
        return $record->user_id !== null ? User::query()->whereKey($record->user_id)->value('depo_id') : null;
    }

    public function isSuperAdmin(User $user): bool
    {
        return $user->hasRole(self::SUPER_ADMIN_ROLE);
    }

    /**
     * Akun penyetuju sebuah langkah, tanpa pengaju. Langkah admin depo tanpa depo tidak punya penyetuju.
     *
     * @param  list<int>  $userIds
     * @return Builder<User>
     */
    private function query(string $kind, ?int $depoId, array $userIds, ?int $requesterId): Builder
    {
        $query = User::query()->when($requesterId !== null, fn (Builder $q) => $q->whereKeyNot($requesterId));

        return match ($kind) {
            ApprovalStep::DEPO_ADMIN => $depoId === null
                ? $query->whereRaw('1 = 0')
                : $query->where('depo_id', $depoId)->whereHas('roles', fn (Builder $roles) => $roles->where('name', self::ADMIN_ROLE)),
            ApprovalStep::USERS => $query->whereKey($userIds),
            default => $query->whereHas('roles', fn (Builder $roles) => $roles->where('name', self::SUPER_ADMIN_ROLE)),
        };
    }
}
