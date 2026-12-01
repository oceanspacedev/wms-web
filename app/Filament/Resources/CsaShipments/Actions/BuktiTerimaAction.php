<?php

namespace App\Filament\Resources\CsaShipments\Actions;

use App\Filament\Resources\TrackingOrders\Schemas\PairComparisonEntries;
use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\TrackingOrderPairComparison;
use App\Support\MediaUrl;
use Filament\Actions\Action;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Tombol "Bukti terima" di Data Pengiriman: menampilkan surat jalan pasangannya (penerima, foto, lokasi terima)
 * langsung dari menu Surat Jalan, tanpa menyalin foto/lokasi ke Data Pengiriman.
 */
class BuktiTerimaAction
{
    public static function make(): Action
    {
        return Action::make('buktiTerima')
            ->label(fn (?CsaShipment $record): string => ($indicator = self::indicator($record)) ? 'Bukti terima · '.$indicator['label'] : 'Bukti terima')
            ->icon(Heroicon::OutlinedCamera)
            ->color(fn (?CsaShipment $record): string => self::indicator($record)['color'] ?? 'gray')
            ->visible(fn (CsaShipment $record): bool => $record->relationLoaded('trackingOrder') && $record->trackingOrder !== null)
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (CsaShipment $record): string => "Bukti terima SJ {$record->no_sj}")
            ->modalDescription(fn (CsaShipment $record): ?string => collect([
                $record->tujuan_dealer,
                TrackingOrderPairComparison::sharedIssuerExplanation($record->no_sj, self::user()),
            ])->filter()->implode(' · ') ?: null)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->schema(fn (CsaShipment $record): array => self::orders($record)
                ->flatMap(fn (TrackingOrder $order): array => self::orderBlocks($order, $record))
                ->all());
    }

    /**
     * Akun yang boleh melihat bukti terima: punya akses menu Surat Jalan.
     */
    public static function canView(): bool
    {
        return self::user()?->can('viewAny', TrackingOrder::class) ?? false;
    }

    /**
     * Muat hanya surat jalan yang dapat dilihat, sekaligus untuk indikator pada setiap baris.
     *
     * @param  Builder<CsaShipment>  $query
     * @return Builder<CsaShipment>
     */
    public static function modifyTableQuery(Builder $query): Builder
    {
        $user = self::user();

        return $user !== null && self::canView()
            ? $query->with(['trackingOrder' => fn ($orders) => $orders->visibleTo($user)->with('badanUsaha')])
            : $query;
    }

    /** @return array{label: string, color: string, text: string}|null */
    private static function indicator(?CsaShipment $shipment): ?array
    {
        if ($shipment === null || ! $shipment->relationLoaded('trackingOrder') || $shipment->trackingOrder === null) {
            return null;
        }

        return app(TrackingOrderPairComparison::class)->viewData($shipment->trackingOrder, $shipment)['summary'];
    }

    /**
     * @return Collection<int, TrackingOrder>
     */
    private static function orders(CsaShipment $shipment): Collection
    {
        $user = self::user();

        if ($user === null || ! self::canView()) {
            return new Collection;
        }

        return TrackingOrder::query()
            ->visibleTo($user)
            ->pairedWith($shipment)
            ->with('badanUsaha')
            ->latest('id')
            ->get();
    }

    /**
     * Susun status pasangan, bukti fisik (foto & lokasi), lalu perbandingan data kunci sebagai blok terpisah
     * agar mudah dipindai di slide-over.
     *
     * @return list<Component>
     */
    private static function orderBlocks(TrackingOrder $order, CsaShipment $shipment): array
    {
        $key = "sj_{$order->id}";
        $hasLocation = $order->latitude !== null && $order->longitude !== null;

        $heading = filled($order->nama_penerima) ? 'Diterima '.$order->nama_penerima
            : (filled($order->foto_penerima) ? 'Foto penerimaan tersedia' : 'Belum ada bukti penerimaan');

        $description = collect([
            $order->tanggal_pengiriman?->translatedFormat('d M Y'),
            filled($order->nama_pengirim) ? 'kurir '.$order->nama_pengirim : null,
        ])->filter()->implode(' · ');

        return [
            PairComparisonEntries::statusCallout($order, $shipment),

            Section::make($heading)
                ->description($description ?: null)
                ->icon(Heroicon::OutlinedCamera)
                ->compact()
                ->headerActions([
                    Action::make("{$key}_detail")
                        ->label('Detail surat jalan')
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->url(TrackingOrderResource::getUrl('view', ['record' => $order]))
                        ->openUrlInNewTab()
                        ->link()
                        ->size(Size::Small),
                ])
                ->schema([
                    Grid::make(['default' => 1, 'sm' => 2])
                        ->schema([
                            ImageEntry::make("{$key}_foto_penerima")
                                ->label('Foto penerima')
                                ->afterLabel(filled($order->foto_penerima) ? Action::make("{$key}_buka_penerima")
                                    ->label('Buka')
                                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                                    ->url(MediaUrl::for($order->foto_penerima))
                                    ->openUrlInNewTab() : null)
                                ->state($order->foto_penerima)
                                ->imageHeight(200)
                                ->imageWidth('100%')
                                ->extraImgAttributes(['class' => 'rounded-lg ring-1 ring-gray-950/10', 'style' => 'max-width: 100%;'])
                                ->checkFileExistence(false)
                                ->placeholder('Tidak ada foto'),
                            ImageEntry::make("{$key}_foto_nota")
                                ->label('Foto nota')
                                ->afterLabel(filled($order->foto_nota_sj) ? Action::make("{$key}_buka_nota")
                                    ->label('Buka')
                                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                                    ->url(MediaUrl::for($order->foto_nota_sj))
                                    ->openUrlInNewTab() : null)
                                ->state($order->foto_nota_sj)
                                ->imageHeight(200)
                                ->imageWidth('100%')
                                ->extraImgAttributes(['class' => 'rounded-lg ring-1 ring-gray-950/10', 'style' => 'max-width: 100%;'])
                                ->checkFileExistence(false)
                                ->placeholder('Tidak ada foto'),
                        ]),
                    TextEntry::make("{$key}_lokasi")
                        ->label('Lokasi terima')
                        ->state($order->address ?: ($hasLocation ? "Lihat di Google Maps ({$order->latitude}, {$order->longitude})" : null))
                        ->placeholder('Tidak tercatat')
                        ->icon($hasLocation ? Heroicon::OutlinedMapPin : null)
                        ->iconColor($hasLocation ? 'primary' : null)
                        ->color($hasLocation ? 'primary' : null)
                        ->url($hasLocation ? "https://www.google.com/maps?q={$order->latitude},{$order->longitude}" : null)
                        ->openUrlInNewTab()
                        ->columnSpanFull(),
                    TextEntry::make("{$key}_notes")
                        ->label('Catatan kurir')
                        ->state($order->notes)
                        ->visible(filled($order->notes))
                        ->columnSpanFull(),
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
