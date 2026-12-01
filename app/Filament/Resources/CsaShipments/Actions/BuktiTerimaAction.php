<?php

namespace App\Filament\Resources\CsaShipments\Actions;

use App\Filament\Resources\TrackingOrders\Schemas\PairComparisonEntries;
use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\TrackingOrderPairComparison;
use Filament\Actions\Action;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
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
            ->modalHeading(fn (CsaShipment $record): string => "Bukti terima SJ {$record->no_sj}")
            ->modalDescription(fn (CsaShipment $record): ?string => $record->tujuan_dealer)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->schema(fn (CsaShipment $record): array => self::orders($record)
                ->map(fn (TrackingOrder $order): Section => self::orderSection($order, $record))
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
            ->latest('id')
            ->get();
    }

    private static function orderSection(TrackingOrder $order, CsaShipment $shipment): Section
    {
        $key = "sj_{$order->id}";
        $hasLocation = $order->latitude !== null && $order->longitude !== null;

        $heading = filled($order->nama_penerima) ? 'Diterima '.$order->nama_penerima
            : (filled($order->foto_penerima) ? 'Foto penerimaan tersedia' : 'Belum ada bukti penerimaan');

        return Section::make($heading)
            ->description(collect([
                $order->tanggal_pengiriman?->translatedFormat('d M Y'),
                filled($order->nama_pengirim) ? 'kurir '.$order->nama_pengirim : null,
            ])->filter()->implode(' · '))
            ->columns(2)
            ->schema([
                // Kolom kunci dulu: langsung kelihatan pasangan ini sinkron atau ada yang salah
                ...PairComparisonEntries::make($order, $shipment, $key),
                ImageEntry::make("{$key}_foto_penerima")
                    ->label('Foto penerima')
                    ->state($order->foto_penerima)
                    ->imageHeight(220)
                    ->checkFileExistence(false)
                    ->placeholder('Tidak ada foto'),
                ImageEntry::make("{$key}_foto_nota")
                    ->label('Foto nota')
                    ->state($order->foto_nota_sj)
                    ->imageHeight(220)
                    ->checkFileExistence(false)
                    ->placeholder('Tidak ada foto'),
                TextEntry::make("{$key}_lokasi")
                    ->label('Lokasi terima')
                    ->state($order->address ?: ($hasLocation ? "{$order->latitude}, {$order->longitude}" : null))
                    ->placeholder('Tidak tercatat')
                    ->icon($hasLocation ? Heroicon::OutlinedMapPin : null)
                    ->url($hasLocation ? "https://www.google.com/maps?q={$order->latitude},{$order->longitude}" : null)
                    ->openUrlInNewTab()
                    ->columnSpanFull(),
                TextEntry::make("{$key}_detail")
                    ->label('Surat Jalan')
                    ->state('Buka detail surat jalan')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(TrackingOrderResource::getUrl('view', ['record' => $order]))
                    ->openUrlInNewTab(),
            ]);
    }

    private static function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
