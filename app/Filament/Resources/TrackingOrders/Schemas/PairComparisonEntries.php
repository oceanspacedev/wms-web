<?php

namespace App\Filament\Resources\TrackingOrders\Schemas;

use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Services\TrackingOrderPairComparison;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;

/**
 * Perbandingan satu pasangan Surat Jalan dan Data Pengiriman memakai komponen bawaan Filament: banner status
 * (Callout) diikuti grid dua kolom untuk kolom kunci. Nilai Data Pengiriman hanya ditampilkan sebagai keterangan
 * kecil di bawah nilai saat tidak persis sama, supaya pasangan yang sinkron terbaca sekilas.
 */
class PairComparisonEntries
{
    /**
     * Banner status + grid 2 kolom pembanding, dipakai di modal pemilihan pasangan.
     *
     * @return list<Component>
     */
    public static function make(TrackingOrder $order, CsaShipment $shipment, string $key): array
    {
        ['rows' => $rows, 'summary' => $summary] = app(TrackingOrderPairComparison::class)->viewData($order, $shipment);

        return [
            self::buildCallout($summary),
            self::buildGrid($rows, $key),
        ];
    }

    /**
     * Banner status pasangan saja, supaya slide-over bisa menaruhnya di bagian paling atas.
     */
    public static function statusCallout(TrackingOrder $order, CsaShipment $shipment): Callout
    {
        $summary = app(TrackingOrderPairComparison::class)->viewData($order, $shipment)['summary'];

        return self::buildCallout($summary);
    }

    /**
     * Grid 2 kolom pembanding tanpa banner status, untuk ditempatkan di section terpisah.
     */
    public static function fieldsGrid(TrackingOrder $order, CsaShipment $shipment, string $key): Grid
    {
        $rows = app(TrackingOrderPairComparison::class)->compare($order, $shipment);

        return self::buildGrid($rows, $key);
    }

    /**
     * @param  array{color: string, label?: string, text: string}  $summary
     */
    private static function buildCallout(array $summary): Callout
    {
        $callout = Callout::make($summary['label'] ?? $summary['text'])
            ->description(isset($summary['label']) ? $summary['text'] : null)
            ->columnSpanFull();

        return match ($summary['color']) {
            'success' => $callout->success(),
            'danger' => $callout->danger(),
            'warning' => $callout->warning(),
            'info' => $callout->info(),
            default => $callout->color('gray')->icon(Heroicon::OutlinedInformationCircle),
        };
    }

    /**
     * @param  list<array{field: string, label: string, surat_jalan: ?string, data_pengiriman: ?string, verdict: string, note: ?string}>  $rows
     */
    private static function buildGrid(array $rows, string $key): Grid
    {
        return Grid::make(['default' => 1, 'sm' => 2])
            ->columnSpanFull()
            ->schema(array_map(fn (array $row): TextEntry => self::entry($row, $key), $rows));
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

        $entry = TextEntry::make("{$key}_{$row['field']}")
            ->label($row['label'])
            ->state($row['surat_jalan'] ?? ($isPlain ? $row['data_pengiriman'] : null))
            ->placeholder('Belum ada')
            ->color(match ($row['verdict']) {
                TrackingOrderPairComparison::DIFFERENT => 'danger',
                TrackingOrderPairComparison::MISSING => 'warning',
                default => null,
            })
            ->icon(match ($row['verdict']) {
                TrackingOrderPairComparison::DIFFERENT => Heroicon::OutlinedExclamationTriangle,
                TrackingOrderPairComparison::MISSING => Heroicon::OutlinedExclamationCircle,
                default => null,
            })
            ->belowContent(filled($below) ? Text::make($below)->size(TextSize::ExtraSmall)->color(match ($row['verdict']) {
                TrackingOrderPairComparison::DIFFERENT => 'danger',
                TrackingOrderPairComparison::MISSING => 'warning',
                default => 'gray',
            }) : null);

        if (in_array($row['field'], ['no_sj', 'jumlah_value_nota'], true)) {
            $entry->weight(FontWeight::SemiBold);
        }

        if ($row['field'] === 'no_sj') {
            $entry->copyable();
        }

        return $entry;
    }
}
