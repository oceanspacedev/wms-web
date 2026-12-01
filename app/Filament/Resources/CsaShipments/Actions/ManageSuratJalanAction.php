<?php

namespace App\Filament\Resources\CsaShipments\Actions;

use App\Filament\Resources\TrackingOrders\Schemas\PairComparisonEntries;
use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\DealerMatcher;
use App\Services\TrackingOrderPairComparison;
use App\Services\TrackingOrderShipmentSyncService;
use App\Support\MediaUrl;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Atur pasangan Surat Jalan langsung dari menu Data Pengiriman: menautkan SJ yang perlu dicek, memindahkan
 * pasangan antar badan usaha atau antar SJ, melepas tautan, atau mengembalikan ke pencocokan otomatis.
 */
class ManageSuratJalanAction
{
    /**
     * @param  Builder<CsaShipment>  $query
     * @return Builder<CsaShipment>
     */
    public static function modifyTableQuery(Builder $query): Builder
    {
        $user = self::user();
        if ($user === null || ! self::canManage($user)) {
            return $query;
        }

        return $query
            ->withExists([
                'ordersWithSameNumber as has_candidate_sj' => fn (Builder $orders): Builder => $orders
                    ->visibleTo($user)
                    ->whereNull('bukan_csa_at'),
                'ordersWithSameNumber as has_unpaired_sj' => fn (Builder $orders): Builder => $orders
                    ->visibleTo($user)
                    ->whereNull('bukan_csa_at')
                    ->whereDoesntHave('linkedShipments'),
            ])
            ->with([
                'ordersWithSameNumber' => fn ($orders) => $orders
                    ->visibleTo($user)
                    ->whereNull('bukan_csa_at')
                    ->with([
                        'badanUsaha:id,kode,nama',
                        'linkedShipments:id,no_sj,badan_usaha_id,badan_usaha,tujuan_dealer,target_sheet,tracking_order_id',
                    ]),
                'sameNoSjShipments' => fn ($rows) => $rows
                    ->select(['id', 'no_sj', 'badan_usaha', 'badan_usaha_id', 'target_sheet'])
                    ->with('badanUsaha:id,kode,nama'),
            ]);
    }

    public static function make(): Action
    {
        return Action::make('manageSuratJalan')
            ->label(fn (?CsaShipment $record): string => $record !== null && $record->tracking_order_id === null && $record->has_unpaired_sj
                ? 'Perlu dicek · Pasangan SJ'
                : 'Atur pasangan SJ')
            ->color(fn (?CsaShipment $record): string => $record !== null && $record->has_unpaired_sj ? 'warning' : 'gray')
            ->icon(Heroicon::OutlinedLink)
            ->tooltip(fn (?CsaShipment $record): ?string => self::tooltip($record))
            ->visible(fn (CsaShipment $record): bool => $record->source !== CsaShipment::SOURCE_SURAT_JALAN
                && filled($record->no_sj)
                && self::canManage(self::user())
                && ($record->tracking_order_id === null ? (bool) $record->has_candidate_sj : $record->trackingOrder !== null))
            ->modalHeading(fn (CsaShipment $record): string => "Pasangan SJ {$record->no_sj} · ".($record->badan_usaha ?: 'Badan usaha kosong'))
            ->modalDescription(fn (CsaShipment $record): string => self::modalDescription($record, self::user()))
            ->modalWidth('4xl')
            ->fillForm(fn (CsaShipment $record): array => ['previous_order_id' => $record->tracking_order_id])
            ->schema(fn (CsaShipment $record): array => self::form($record, self::user()))
            ->modalSubmitActionLabel('Simpan perubahan')
            ->modalSubmitAction(fn (Action $action, CsaShipment $record): Action|false => self::user() !== null && self::buildFormState($record, self::user())['choices'] !== []
                ? $action
                : false)
            ->action(function (CsaShipment $record, array $data, Action $action): void {
                $user = self::user();
                abort_unless($user !== null && self::canManage($user) && $user->can('update', $record), 403);

                $previous = filled($data['previous_order_id'] ?? null) ? (int) $data['previous_order_id'] : null;
                $choice = (string) ($data['choice'] ?? '');
                $isUnlink = $choice === 'unlink';
                $isUnlock = $choice === 'unlock';

                $order = TrackingOrder::query()
                    ->visibleTo($user)
                    ->when(! $isUnlink && ! $isUnlock, fn (Builder $query): Builder => $query->where('no_sj', $record->no_sj)->whereNull('bukan_csa_at'))
                    ->find($isUnlink || $isUnlock ? $previous : (int) $choice);

                try {
                    if ($order === null || (($isUnlink || $isUnlock) && $previous !== $record->tracking_order_id)) {
                        throw ValidationException::withMessages(['choice' => 'Pasangan sudah berubah. Buka kembali daftar pasangan.']);
                    }

                    $sync = app(TrackingOrderShipmentSyncService::class);
                    if ($isUnlink) {
                        $sync->unlink($order, collect([$record]), $user);
                    } elseif ($isUnlock) {
                        $sync->unlock($order, $user);
                    } else {
                        $sync->link(
                            $order,
                            collect([$record]),
                            $user,
                            rememberDealer: (bool) ($data['remember_dealer'] ?? false),
                            expectedOwners: [$record->id => $previous],
                            replaceOtherBadanUsaha: true,
                        );
                    }
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Pasangan belum diubah')
                        ->body(collect($exception->errors())->flatten()->first())
                        ->warning()
                        ->send();
                    $action->halt();
                }

                $title = match (true) {
                    $isUnlink => 'Tautan surat jalan dilepas',
                    $isUnlock => 'Pasangan surat jalan dikembalikan ke otomatis',
                    default => 'Pasangan surat jalan disimpan',
                };

                Notification::make()->title($title)->success()->send();
            });
    }

    public static function canManage(?User $user): bool
    {
        return $user !== null
            && $user->can('viewAny', TrackingOrder::class)
            && $user->can('update', new TrackingOrder)
            && $user->can('viewAny', CsaShipment::class)
            && $user->can('update', new CsaShipment);
    }

    private static function tooltip(?CsaShipment $shipment): ?string
    {
        $user = self::user();
        if ($shipment === null || $user === null || ! $shipment->relationLoaded('ordersWithSameNumber') || ! $shipment->relationLoaded('sameNoSjShipments')) {
            return null;
        }

        if ($shipment->has_unpaired_sj || $shipment->sameNoSjShipments->pluck('badan_usaha_id')->filter()->unique()->count() >= 2) {
            return app(TrackingOrderPairComparison::class)->shipmentNeedsCheckDetails(
                $shipment,
                $shipment->ordersWithSameNumber,
                $shipment->sameNoSjShipments,
                $user,
            )['text'];
        }

        return 'Atur, pindahkan, atau lepas pasangan surat jalan baris ini.';
    }

    private static function modalDescription(CsaShipment $shipment, ?User $user): string
    {
        if ($user === null) {
            return 'Cocokkan badan usaha, dealer, dan nominal dengan foto nota sebelum mengubah pasangan.';
        }

        $orders = self::candidateOrders($shipment, $user);
        $sameNoSjShipments = $shipment->sameNoSjShipments()
            ->with('badanUsaha:id,kode,nama')
            ->get(['id', 'no_sj', 'badan_usaha', 'badan_usaha_id', 'target_sheet']);

        return app(TrackingOrderPairComparison::class)->shipmentNeedsCheckDetails(
            $shipment,
            $orders,
            $sameNoSjShipments,
            $user,
        )['text'];
    }

    /**
     * @return list<Section|Select|Toggle|Hidden>
     */
    private static function form(CsaShipment $shipment, ?User $user): array
    {
        if ($user === null) {
            return [];
        }

        ['sections' => $sections, 'choices' => $choices, 'show_remember_dealer' => $showRememberDealer] = self::buildFormState($shipment, $user);
        $columns = $shipment->sjFilledColumnLabels();
        $helperText = $columns === []
            ? 'Data asli pada baris ini tetap dipertahankan; hanya kolom bukti terima yang masih kosong yang dilengkapi dari SJ.'
            : 'Kolom pada baris ini yang berasal dari SJ saat ini (akan dikosongkan bila dilepas/diganti): '.implode(', ', $columns).'. Data asli tetap dipertahankan.';

        $components = [...$sections, Hidden::make('previous_order_id')];

        if ($choices !== []) {
            $components[] = Select::make('choice')
                ->label('Perubahan pasangan')
                ->options($choices)
                ->required()
                ->helperText($helperText);

            if ($showRememberDealer) {
                $components[] = Toggle::make('remember_dealer')
                    ->label('Ingat nama dealer pada SJ sebagai nama lain dari "'.$shipment->tujuan_dealer.'"')
                    ->helperText('Aktifkan jika kedua nama memang merujuk ke dealer yang sama pada transaksi berikutnya.')
                    ->default(false);
            }
        }

        return $components;
    }

    /**
     * @return array{sections: list<Section>, choices: array<int|string, string>, show_remember_dealer: bool}
     */
    private static function buildFormState(CsaShipment $shipment, User $user): array
    {
        $orders = self::candidateOrders($shipment, $user);
        $branch = $user->cabangScope();
        $sections = [];
        $choices = [];
        $showRememberDealer = false;

        foreach ($orders as $order) {
            $isCurrent = $order->id === $shipment->tracking_order_id;
            $label = collect([
                "SJ #{$order->id}",
                $order->badanUsaha?->nama ?? 'Penerbit belum diketahui',
                $order->nama_dealer,
                'Rp '.number_format((float) $order->jumlah_value_nota, 0, ',', '.'),
                $order->nama_pengirim,
                $order->tanggal_nota?->format('d/m/Y'),
            ])->filter()->implode(' · ');

            $otherLinkedRows = $order->linkedShipments->filter(fn (CsaShipment $row): bool => $row->id !== $shipment->id)->values();
            $conflictingOtherIssuer = $otherLinkedRows->filter(fn (CsaShipment $row): bool => $row->badan_usaha_id !== null
                && $shipment->badan_usaha_id !== null
                && $row->badan_usaha_id !== $shipment->badan_usaha_id)->values();
            $hasOutsideBranchConflict = $branch !== null
                && $conflictingOtherIssuer->contains(fn (CsaShipment $row): bool => $row->target_sheet !== $branch);

            $descriptionParts = [];
            if ($order->linkedShipments->isNotEmpty()) {
                $linkedText = $order->linkedShipments->map(function (CsaShipment $row) use ($branch): string {
                    if ($branch !== null && $row->target_sheet !== $branch) {
                        return 'baris di cabang lain ('.($row->badan_usaha ?: 'tanpa badan usaha').')';
                    }

                    return collect([$row->badan_usaha, $row->tujuan_dealer, $row->target_sheet])->filter()->implode(' · ');
                })->implode(', ');
                $descriptionParts[] = 'Tertaut ke '.$linkedText.'.';
            }

            if ($conflictingOtherIssuer->isNotEmpty()) {
                if ($hasOutsideBranchConflict) {
                    $descriptionParts[] = 'Pasangan badan usaha lain di cabang lain perlu dipindahkan oleh admin pusat.';
                } else {
                    $clearedOld = $conflictingOtherIssuer->flatMap(fn (CsaShipment $row): array => $row->sjFilledColumnLabels())->unique()->values()->all();
                    $descriptionParts[] = $clearedOld === []
                        ? 'Memindahkan ke baris ini akan melepas tautan lama tanpa menghapus data asli baris tersebut.'
                        : 'Memindahkan ke baris ini akan melepas tautan lama (mengosongkan: '.implode(', ', $clearedOld).'; data asli tetap aman).';
                }
            }

            if ($order->pair_locked_at !== null) {
                $descriptionParts[] = 'Pasangan SJ ini sedang dikunci admin.';
            }

            $sections[] = Section::make(($isCurrent ? 'Pasangan saat ini · ' : '').$label)
                ->description($descriptionParts === [] ? null : implode(' ', $descriptionParts))
                ->compact()
                ->headerActions([
                    Action::make("nota_{$order->id}")
                        ->label('Foto nota')
                        ->icon(Heroicon::OutlinedPhoto)
                        ->url(fn (): ?string => MediaUrl::for($order->foto_nota_sj))
                        ->openUrlInNewTab()
                        ->visible(filled($order->foto_nota_sj))
                        ->link()
                        ->size(Size::Small),
                    Action::make("penerima_{$order->id}")
                        ->label('Foto penerima')
                        ->icon(Heroicon::OutlinedCamera)
                        ->url(fn (): ?string => MediaUrl::for($order->foto_penerima))
                        ->openUrlInNewTab()
                        ->visible(filled($order->foto_penerima))
                        ->link()
                        ->size(Size::Small),
                    Action::make("detail_{$order->id}")
                        ->label('Detail SJ')
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->url(TrackingOrderResource::getUrl('view', ['record' => $order]))
                        ->openUrlInNewTab()
                        ->link()
                        ->size(Size::Small),
                ])
                ->schema(PairComparisonEntries::make($order, $shipment, "sj_{$order->id}"));

            if ($isCurrent) {
                $choices['unlink'] = "Lepas tautan saat ini (SJ #{$order->id})";
                $canUnlock = $order->pair_locked_at !== null
                    && ($branch === null || $order->linkedShipments->every(fn (CsaShipment $row): bool => $row->target_sheet === $branch));
                if ($canUnlock) {
                    $choices['unlock'] = "Kembalikan SJ #{$order->id} ke pencocokan otomatis";
                }
            } elseif (! $hasOutsideBranchConflict) {
                if ($conflictingOtherIssuer->isNotEmpty()) {
                    $oldIssuers = $conflictingOtherIssuer->pluck('badan_usaha')->filter()->unique()->implode(', ');
                    $choices[$order->id] = "Pindahkan dari {$oldIssuers} ke baris ini · {$label}";
                } else {
                    $choices[$order->id] = ($shipment->tracking_order_id === null ? 'Tautkan ke ' : 'Pindahkan baris ini ke ').$label;
                }

                if (! DealerMatcher::isSameSpelling($order->nama_dealer, $shipment->tujuan_dealer)) {
                    $showRememberDealer = true;
                }
            }
        }

        return [
            'sections' => $sections,
            'choices' => $choices,
            'show_remember_dealer' => $showRememberDealer,
        ];
    }

    /**
     * @return Collection<int, TrackingOrder>
     */
    private static function candidateOrders(CsaShipment $shipment, User $user): Collection
    {
        return TrackingOrder::query()
            ->visibleTo($user)
            ->where(fn (Builder $query): Builder => $query
                ->where(fn (Builder $same): Builder => $same->where('no_sj', $shipment->no_sj)->whereNull('bukan_csa_at'))
                ->orWhereKey($shipment->tracking_order_id))
            ->with(['badanUsaha', 'linkedShipments'])
            ->orderBy('id')
            ->get();
    }

    private static function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
