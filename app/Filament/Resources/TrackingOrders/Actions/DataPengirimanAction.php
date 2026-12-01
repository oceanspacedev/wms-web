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
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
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
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (TrackingOrder $record): string => "Data Pengiriman SJ {$record->no_sj}")
            ->modalDescription(fn (TrackingOrder $record): string => TrackingOrderPairComparison::sharedIssuerExplanation($record->no_sj, self::user())
                ?? 'Data resmi pasangan surat jalan ini. Ubah datanya di menu Data Pengiriman.')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->schema(fn (TrackingOrder $record): array => self::shipments($record)
                ->flatMap(fn (CsaShipment $shipment): array => self::shipmentBlocks($shipment, $record))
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

        if ($user === null || ! self::canView()) {
            return $query;
        }

        return $query
            ->with([
                'badanUsaha',
                'linkedShipments' => fn ($rows) => $rows->visibleTo($user),
                'sameNoSjShipments' => fn ($rows) => $rows
                    ->select(['id', 'no_sj', 'source', 'badan_usaha', 'badan_usaha_id', 'target_sheet', 'tujuan_dealer', 'total_nominal_sj', 'tracking_order_id', 'link_source'])
                    ->with('badanUsaha:id,kode,nama'),
            ])
            ->withCount([
                'sameNoSjOrders as same_no_sj_orders_count' => fn (Builder $orders): Builder => $orders->whereNull('bukan_csa_at'),
            ]);
    }

    /**
     * Bila ada beberapa baris pengiriman, tampilkan selisih yang masih perlu perhatian terlebih dahulu.
     * Untuk status "Perlu dicek", tampilkan alasan spesifik agar operator langsung tahu apa yang harus diperiksa.
     *
     * @return array{color: string, label: string, text: string, short?: ?string}
     */
    public static function tableIndicator(TrackingOrder $order): array
    {
        $status = $order->match_status;
        $indicator = [
            'color' => $status === TrackingOrder::MATCH_MATCHED ? 'gray' : TrackingOrder::MATCH_COLORS[$status],
            'label' => TrackingOrder::MATCH_LABELS[$status],
            'text' => TrackingOrder::MATCH_DESCRIPTIONS[$status],
            'short' => null,
        ];

        if ($status === TrackingOrder::MATCH_NEEDS_CHECK && $order->relationLoaded('sameNoSjShipments')) {
            $details = app(TrackingOrderPairComparison::class)->needsCheckDetails(
                $order,
                $order->sameNoSjShipments,
                max(1, (int) ($order->same_no_sj_orders_count ?? 1)),
                self::user(),
            );

            return [...$indicator, 'text' => $details['text'], 'short' => $details['short']];
        }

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

    /**
     * @return list<Component>
     */
    private static function shipmentBlocks(CsaShipment $shipment, TrackingOrder $order): array
    {
        $key = "pengiriman_{$shipment->id}";
        $date = fn ($value): ?string => $value?->translatedFormat('d M Y');

        return [
            PairComparisonEntries::statusCallout($order, $shipment),

            Section::make(collect([$shipment->target_sheet, $shipment->badan_usaha])->filter()->implode(' · '))
                ->description('Sumber: '.(CsaShipment::SOURCE_LABELS[$shipment->source] ?? $shipment->source))
                ->icon(Heroicon::OutlinedTruck)
                ->compact()
                ->headerActions([
                    Action::make("{$key}_buka")
                        ->label('Buka di Data Pengiriman')
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->url(CsaShipmentResource::getUrl('index', ['search' => $shipment->no_sj]))
                        ->openUrlInNewTab()
                        ->link()
                        ->size(Size::Small),
                ])
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])
                        ->schema([
                            TextEntry::make("{$key}_kirim")->label('Tanggal kirim')->state($date($shipment->tanggal_kirim))->placeholder('-'),
                            TextEntry::make("{$key}_status")->label('Status pengiriman')->state($shipment->status_pengiriman)->placeholder('Belum diisi')->badge(),
                            TextEntry::make("{$key}_ekspedisi")->label('Ekspedisi')->state($shipment->nama_ekspedisi)->placeholder('-'),
                            TextEntry::make("{$key}_resi")->label('No resi / AWB')->state($shipment->no_resi_awb)->placeholder('-')->copyable(filled($shipment->no_resi_awb)),
                        ]),
                ]),

            Section::make('Perbandingan data kunci')
                ->description('Isian Surat Jalan dibandingkan dengan baris Data Pengiriman ini.')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->compact()
                ->secondary()
                ->schema([
                    PairComparisonEntries::fieldsGrid($order, $shipment, $key),
                ]),
        ];
    }

    private static function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
