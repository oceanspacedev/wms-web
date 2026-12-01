<?php

namespace App\Filament\Resources\TrackingOrders\Schemas;

use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Services\TrackingOrderPairComparison;
use Filament\Infolists\Components\TextEntry;

/**
 * Perbandingan satu pasangan Surat Jalan dan Data Pengiriman sebagai entri infolist biasa: satu status, lalu satu
 * baris per kolom kunci. Nilai Data Pengiriman hanya ditulis di bawahnya kalau tidak persis sama, supaya pasangan
 * yang sinkron terbaca sekilas.
 */
class PairComparisonEntries
{
    /**
     * @return list<TextEntry>
     */
    public static function make(TrackingOrder $order, CsaShipment $shipment, string $key): array
    {
        ['rows' => $rows, 'summary' => $summary] = app(TrackingOrderPairComparison::class)->viewData($order, $shipment);

        return [
            TextEntry::make("{$key}_status")
                ->label('Status')
                ->state($summary['label'] ?? $summary['text'])
                ->badge()
                ->color($summary['color'])
                ->belowContent(isset($summary['label']) ? $summary['text'] : null)
                ->inlineLabel()
                ->columnSpanFull(),
            ...array_map(fn (array $row): TextEntry => self::entry($row, $key), $rows),
        ];
    }

    /**
     * @param  array{field: string, label: string, surat_jalan: ?string, data_pengiriman: ?string, verdict: string, note: ?string}  $row
     */
    private static function entry(array $row, string $key): TextEntry
    {
        $isPlain = in_array($row['verdict'], [TrackingOrderPairComparison::SAME, TrackingOrderPairComparison::INFO], true);
        $sameText = $row['surat_jalan'] === $row['data_pengiriman'];

        // Baris "Sama" tetap membawa catatannya (mis. No SJ yang dirapikan dari ketikan kurir); catatan Info tidak
        $below = collect([
            $isPlain || $sameText ? null : 'Data Pengiriman: '.($row['data_pengiriman'] ?? 'belum ada'),
            $row['verdict'] === TrackingOrderPairComparison::INFO ? null : $row['note'],
        ])->filter()->implode(' · ');

        return TextEntry::make("{$key}_{$row['field']}")
            ->label($row['label'])
            ->state($row['surat_jalan'] ?? ($isPlain ? $row['data_pengiriman'] : null))
            ->placeholder('Belum ada')
            ->color(match ($row['verdict']) {
                TrackingOrderPairComparison::DIFFERENT => 'danger',
                TrackingOrderPairComparison::MISSING => 'warning',
                default => null,
            })
            ->belowContent(filled($below) ? $below : null)
            ->inlineLabel()
            ->columnSpanFull();
    }
}
