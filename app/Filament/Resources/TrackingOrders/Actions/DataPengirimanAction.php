<?php

namespace App\Filament\Resources\TrackingOrders\Actions;

use App\Filament\Resources\CsaShipments\CsaShipmentResource;
use App\Filament\Resources\TrackingOrders\Schemas\PairComparisonEntries;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\TrackingOrderPairComparison;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Tombol "Data Pengiriman" di Surat Jalan: menampilkan baris Data Pengiriman pasangannya (data resmi CSA/TO/
 * spreadsheet/manual) dengan aturan pasangan yang sama, hanya cabang yang boleh dilihat akun ini.
 */
class DataPengirimanAction
{
    public static function make(): Action
    {
        return Action::make('dataPengiriman')
            ->label('Data Pengiriman')
            ->icon(Heroicon::OutlinedTruck)
            ->color('gray')
            ->visible(fn (TrackingOrder $record): bool => self::canView()
                && ($record->match_status ?? $record->currentMatchStatus()) === TrackingOrder::MATCH_MATCHED)
            ->slideOver()
            ->modalHeading(fn (TrackingOrder $record): string => "Data Pengiriman SJ {$record->no_sj}")
            ->modalDescription('Data resmi pasangan surat jalan ini. Ubah datanya di menu Data Pengiriman.')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->schema(fn (TrackingOrder $record): array => self::shipments($record)
                ->map(fn (CsaShipment $shipment): Section => self::shipmentSection($shipment, $record))
                ->whenEmpty(fn (Collection $sections): Collection => $sections->push(
                    Section::make('Tidak ada yang bisa ditampilkan')
                        ->description('Data Pengiriman pasangannya ada di cabang lain yang tidak bisa diakses akun ini.'),
                ))
                ->all());
    }

    public static function canView(): bool
    {
        return self::user()?->can('viewAny', CsaShipment::class) ?? false;
    }

    /** @param Builder<TrackingOrder> $query */
    public static function modifyTableQuery(Builder $query): Builder
    {
        $user = self::user();
        $query->withMatchStatus();

        return $user !== null && self::canView()
            ? $query->with(['badanUsaha', 'linkedShipments' => fn ($rows) => $rows->visibleTo($user)])
            : $query;
    }

    /**
     * Bila ada beberapa baris pengiriman, tampilkan selisih yang masih perlu perhatian terlebih dahulu.
     *
     * @return array{color: string, label: string, text: string}
     */
    public static function tableIndicator(TrackingOrder $order): array
    {
        $status = $order->match_status;
        $indicator = [
            'color' => $status === TrackingOrder::MATCH_MATCHED ? 'gray' : TrackingOrder::MATCH_COLORS[$status],
            'label' => TrackingOrder::MATCH_LABELS[$status],
            'text' => TrackingOrder::MATCH_DESCRIPTIONS[$status],
        ];
        if ($status !== TrackingOrder::MATCH_MATCHED || ! $order->relationLoaded('linkedShipments')) {
            return $indicator;
        }

        $comparison = app(TrackingOrderPairComparison::class);
        $priorities = ['gray' => 0, 'success' => 1, 'warning' => 2, 'danger' => 3];

        return $order->linkedShipments
            ->map(fn (CsaShipment $shipment): array => $comparison->viewData($order, $shipment)['summary'])
            ->sortByDesc(fn (array $summary): int => $priorities[$summary['color']])
            ->first() ?? $indicator;
    }

    /**
     * @return Collection<int, CsaShipment>
     */
    private static function shipments(TrackingOrder $order): Collection
    {
        $cabang = self::user()?->cabangScope();

        return $order->linkedShipments()->get()
            ->when(filled($cabang), fn (Collection $shipments): Collection => $shipments->where('target_sheet', $cabang)->values());
    }

    private static function shipmentSection(CsaShipment $shipment, TrackingOrder $order): Section
    {
        $key = "pengiriman_{$shipment->id}";
        $date = fn ($value): ?string => $value?->translatedFormat('d M Y');

        return Section::make(collect([$shipment->target_sheet, $shipment->badan_usaha])->filter()->implode(' · '))
            ->description('Sumber: '.(CsaShipment::SOURCE_LABELS[$shipment->source] ?? $shipment->source))
            ->columns(2)
            ->schema([
                // Kolom kunci dulu: langsung kelihatan pasangan ini sinkron atau ada yang salah
                ...PairComparisonEntries::make($order, $shipment, $key),
                TextEntry::make("{$key}_kirim")->label('Tanggal kirim')->state($date($shipment->tanggal_kirim))->placeholder('-'),
                TextEntry::make("{$key}_ekspedisi")->label('Ekspedisi')->state($shipment->nama_ekspedisi)->placeholder('-'),
                TextEntry::make("{$key}_resi")->label('No resi / AWB')->state($shipment->no_resi_awb)->placeholder('-'),
                TextEntry::make("{$key}_status")->label('Status pengiriman')->state($shipment->status_pengiriman)->placeholder('Belum diisi')->badge(),
                TextEntry::make("{$key}_buka")
                    ->label('Data Pengiriman')
                    ->state('Buka di menu Data Pengiriman')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(CsaShipmentResource::getUrl('index', ['search' => $shipment->no_sj]))
                    ->openUrlInNewTab(),
            ]);
    }

    private static function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
