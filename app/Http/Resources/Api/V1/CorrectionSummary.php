<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Correction;
use App\Models\CorrectionStep;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Models\User;
use App\Services\Corrections\CorrectionService;

/**
 * Kunci `correction` di detail SJ dan PO untuk aplikasi: boleh diperbaiki atau tidak, kolom yang perlu
 * persetujuan dan siapa penyetujunya, perbaikan yang menunggu, dan riwayatnya (termasuk perbaikan AI pada SJ).
 */
class CorrectionSummary
{
    public const HISTORY_LIMIT = 20;

    public const SOURCE_USER = 'user';

    public const SOURCE_SYSTEM = 'system';

    /**
     * @return array{editable: bool, approval_fields: list<string>, approval_route: list<string>, pending: ?array<string, mixed>, history: list<array<string, mixed>>}
     */
    public static function for(TrackingOrder|PurchaseOrder $record, User $viewer): array
    {
        $pending = $record->corrections()->pending()->with('steps')->first();
        $plan = app(CorrectionService::class)->plan($record, $viewer);

        $history = $record->corrections()
            ->where('status', '!=', Correction::STATUS_PENDING)
            ->with('steps')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->map(fn (Correction $correction): array => self::item($correction, $viewer))
            ->concat($record instanceof TrackingOrder ? self::systemItems($record) : [])
            ->sortByDesc('created_at')
            ->take(self::HISTORY_LIMIT)
            ->values()
            ->all();

        return [
            /** Bisa mengirim perbaikan; false selama ada yang menunggu persetujuan. @var bool */
            'editable' => $pending === null,
            /** Mengubah salah satu kolom ini mengirim perbaikan ke persetujuan; [] bila langsung tersimpan. @var list<string> */
            'approval_fields' => $plan['fields'],
            /** Penyetuju berurutan; [] bila langsung tersimpan. @var list<string> */
            'approval_route' => $plan['route'],
            'pending' => $pending !== null ? self::item($pending, $viewer) : null,
            'history' => $history,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(Correction $correction, User $viewer): array
    {
        return [
            'id' => $correction->id,
            'source' => self::SOURCE_USER,
            'status' => $correction->status,
            'reason' => $correction->reason,
            'changes' => $correction->displayChanges(),
            'created_by' => $correction->user_name,
            'created_at' => $correction->created_at?->toISOString(),
            'reviewed_by' => $correction->reviewer_name,
            'reviewed_at' => $correction->reviewed_at?->toISOString(),
            'review_note' => $correction->review_note,
            'steps' => $correction->steps->map(fn (CorrectionStep $step): array => [
                'label' => $step->label,
                'status' => $step->status,
                'decided_by' => $step->decider_name,
                'decided_at' => $step->decided_at?->toISOString(),
                'note' => $step->note,
            ])->values()->all(),
            'can_cancel' => $correction->isPending() && $correction->user_id === $viewer->id,
        ];
    }

    /**
     * Perbaikan AI dari foto nota (dan pengembaliannya), kolom yang diterapkan saja.
     *
     * @return list<array<string, mixed>>
     */
    private static function systemItems(TrackingOrder $order): array
    {
        return $order->revisions()
            ->with('user:id,name')
            ->whereIn('source', [...TrackingOrderRevision::REPAIR_SOURCES, TrackingOrderRevision::SOURCE_REVERT])
            ->limit(self::HISTORY_LIMIT * 3)
            ->get()
            ->filter(fn (TrackingOrderRevision $revision): bool => $revision->appliedChanges() !== [])
            ->take(self::HISTORY_LIMIT)
            ->map(fn (TrackingOrderRevision $revision): array => [
                'id' => $revision->id,
                'source' => self::SOURCE_SYSTEM,
                'status' => Correction::STATUS_APPLIED,
                'reason' => null,
                'changes' => array_map(fn (array $change): array => [
                    'field' => $change['field'],
                    'label' => $change['label'],
                    'kind' => 'text',
                    'old' => self::shown($change['old_display'] ?? null),
                    'new' => self::shown($change['new_display'] ?? null),
                ], $revision->appliedChanges()),
                // Perbaikan AI dibuat sistem walau admin yang menekan tombolnya; pengembalian oleh orangnya
                'created_by' => $revision->source === TrackingOrderRevision::SOURCE_REVERT ? $revision->user?->name : null,
                'created_at' => $revision->created_at?->toISOString(),
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_note' => null,
                'steps' => [],
                'can_cancel' => false,
            ])
            ->values()
            ->all();
    }

    /**
     * Riwayat AI menulis "-" untuk kosong.
     */
    private static function shown(?string $display): ?string
    {
        return in_array($display, [null, '', '-'], true) ? null : $display;
    }
}
