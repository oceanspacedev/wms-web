<?php

namespace App\Filament\Resources\TrackingOrders\Actions;

use App\Filament\Resources\TrackingOrders\Schemas\PairComparisonEntries;
use App\Models\BadanUsaha;
use App\Models\Correction;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Models\WarehouseMapping;
use App\Services\Corrections\CorrectionRefused;
use App\Services\Corrections\CorrectionService;
use App\Services\DealerMatcher;
use App\Services\TrackingOrderPairComparison;
use App\Services\TrackingOrderShipmentSyncService;
use App\Support\MediaUrl;
use App\Support\ShipmentOptions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Tindak lanjut pasangan Surat Jalan ↔ Data Pengiriman di menu Surat Jalan: menautkan/melepas baris (perbaikan
 * relasi), memperbaiki No SJ, menandai nota di luar CSA, dan membuatkan Data Pengiriman manual. Tautan dari admin
 * mengunci pasangan surat jalan itu dari sinkron otomatis sampai dikembalikan ke otomatis.
 */
class MatchResolutionActions
{
    public static function make(): ActionGroup
    {
        return ActionGroup::make([
            self::linkShipments(),
            self::fixNoSj(),
            self::markNonCsa(),
            self::createShipment(),
            self::unlinkShipments(),
            self::unmarkNonCsa(),
            self::unlockPair(),
        ])
            ->label('Tindak lanjut')
            ->icon(Heroicon::OutlinedWrenchScrewdriver)
            ->color('warning')
            ->tooltip('Tindak lanjut pasangan Data Pengiriman');
    }

    /**
     * Tautkan baris Data Pengiriman dengan No SJ yang sama ke surat jalan ini, setelah admin mencocokkan foto nota.
     * Baris yang tertaut ke surat jalan lain dipindahkan; memilih badan usaha lain mengganti tautan badan usaha lama.
     */
    public static function linkShipments(): Action
    {
        return Action::make('linkShipments')
            ->label('Tautkan Data Pengiriman')
            ->icon(Heroicon::OutlinedLink)
            ->visible(fn (TrackingOrder $record): bool => self::hasStatus($record, TrackingOrder::MATCH_NEEDS_CHECK, TrackingOrder::MATCH_MATCHED)
                && self::canManagePair($record)
                && self::linkCandidates($record)->isNotEmpty())
            ->modalHeading(fn (TrackingOrder $record): string => "Tautkan Data Pengiriman ke SJ {$record->no_sj}")
            ->modalDescription(fn (TrackingOrder $record): HtmlString => self::linkModalDescription($record))
            ->modalWidth('4xl')
            ->fillForm(fn (TrackingOrder $record): array => [
                'expected_owners' => json_encode(
                    self::linkCandidates($record)
                        ->mapWithKeys(fn (CsaShipment $shipment): array => [$shipment->id => $shipment->tracking_order_id])
                        ->all(),
                ),
            ])
            ->schema(fn (TrackingOrder $record): array => [
                ...self::linkCandidates($record)
                    ->map(fn (CsaShipment $shipment): Section => Section::make(self::shipmentLabel($shipment, $record))
                        ->description(self::candidateDescription($shipment, $record))
                        ->compact()
                        ->schema(PairComparisonEntries::make($record, $shipment, "kandidat_{$shipment->id}")))
                    ->all(),
                Hidden::make('expected_owners'),
                CheckboxList::make('shipment_ids')
                    ->label('Baris yang ditautkan')
                    ->helperText('Pilih yang badan usaha, dealer, dan nominalnya sesuai foto nota. Bila tidak ada yang sesuai, kemungkinan No SJ salah ketik: pakai "Perbaiki No SJ".')
                    ->options(fn (): array => self::linkCandidates($record)
                        ->mapWithKeys(fn (CsaShipment $shipment): array => [$shipment->id => self::shipmentLabel($shipment, $record)])
                        ->all())
                    ->required(),
                Toggle::make('remember_dealer')
                    ->label(fn (): string => 'Ingat "'.$record->nama_dealer.'" sebagai nama lain dealer laporan yang dipilih')
                    ->helperText('Aktifkan jika kedua nama memang merujuk ke dealer yang sama pada transaksi berikutnya.')
                    ->default(false)
                    ->visible(fn (): bool => self::linkCandidates($record)
                        ->contains(fn (CsaShipment $shipment): bool => ! DealerMatcher::isSameSpelling($record->nama_dealer, $shipment->tujuan_dealer))),
            ])
            ->modalSubmitActionLabel('Tautkan')
            ->action(function (TrackingOrder $record, array $data, Action $action): void {
                $selectedIds = array_map('intval', $data['shipment_ids'] ?? []);
                $shipments = self::linkCandidates($record)->whereIn('id', $selectedIds)->values();
                $decodedOwners = is_string($data['expected_owners'] ?? null) ? json_decode($data['expected_owners'], true) : null;
                $expectedOwners = [];

                if (is_array($decodedOwners)) {
                    foreach ($selectedIds as $id) {
                        if (array_key_exists((string) $id, $decodedOwners) || array_key_exists($id, $decodedOwners)) {
                            $raw = $decodedOwners[(string) $id] ?? $decodedOwners[$id] ?? null;
                            $expectedOwners[$id] = $raw !== null ? (int) $raw : null;
                        }
                    }
                }

                try {
                    app(TrackingOrderShipmentSyncService::class)->link(
                        $record,
                        $shipments,
                        self::user(),
                        rememberDealer: (bool) ($data['remember_dealer'] ?? false),
                        expectedOwners: $expectedOwners,
                        replaceOtherBadanUsaha: true,
                    );
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Pasangan belum diubah')
                        ->body(collect($exception->errors())->flatten()->first())
                        ->warning()
                        ->send();
                    $action->halt();
                }

                self::notifyStatus($record);
            });
    }

    /**
     * Lepas baris yang salah tertaut. Isian dari surat jalan ini di baris itu dikosongkan, dan pasangan dikunci
     * supaya sinkron otomatis tidak menautkannya lagi.
     */
    public static function unlinkShipments(): Action
    {
        return Action::make('unlinkShipments')
            ->label('Lepas tautan')
            ->icon(Heroicon::OutlinedLinkSlash)
            ->color('danger')
            ->visible(fn (TrackingOrder $record): bool => self::canManagePair($record) && $record->linkedShipments()->visibleTo(self::user())->exists())
            ->modalHeading(fn (TrackingOrder $record): string => "Lepas tautan SJ {$record->no_sj}")
            ->modalDescription('Setiap pilihan mencantumkan kolom yang akan dikosongkan ketika tautan dilepas.')
            ->schema(fn (TrackingOrder $record): array => [
                CheckboxList::make('shipment_ids')
                    ->label('Baris yang dilepas')
                    ->options($record->linkedShipments()->visibleTo(self::user())->get()
                        ->mapWithKeys(fn (CsaShipment $shipment): array => [$shipment->id => self::unlinkLabel($shipment, $record)])
                        ->all())
                    ->required(),
            ])
            ->modalSubmitActionLabel('Lepas')
            ->action(function (TrackingOrder $record, array $data, Action $action): void {
                $shipments = $record->linkedShipments()->visibleTo(self::user())->whereKey(array_map('intval', $data['shipment_ids'] ?? []))->get();

                try {
                    app(TrackingOrderShipmentSyncService::class)->unlink($record, $shipments, self::user());
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Pasangan belum diubah')
                        ->body(collect($exception->errors())->flatten()->first())
                        ->warning()
                        ->send();
                    $action->halt();
                }

                self::notifyStatus($record);
            });
    }

    /**
     * Buka kunci admin: tautan admin dilepas dan surat jalan dicocokkan ulang dengan aturan otomatis.
     */
    public static function unlockPair(): Action
    {
        return Action::make('unlockPair')
            ->label('Kembalikan ke otomatis')
            ->icon(Heroicon::OutlinedArrowPath)
            ->visible(fn (TrackingOrder $record): bool => $record->pair_locked_at !== null && self::canManagePair($record))
            ->requiresConfirmation()
            ->modalDescription('Semua tautan surat jalan ini dilepas, lalu ditautkan ulang hanya bila No SJ, badan usaha, dealer, dan harganya cocok.')
            ->action(function (TrackingOrder $record, Action $action): void {
                try {
                    app(TrackingOrderShipmentSyncService::class)->unlock($record, self::user());
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Pasangan belum diubah')
                        ->body(collect($exception->errors())->flatten()->first())
                        ->warning()
                        ->send();
                    $action->halt();
                }

                self::notifyStatus($record);
            });
    }

    /**
     * Baris Data Pengiriman dengan No SJ yang sama (badan usaha apa pun) yang belum tertaut ke surat jalan ini.
     *
     * @return Collection<int, CsaShipment>
     */
    private static function linkCandidates(TrackingOrder $order): Collection
    {
        if (blank($order->no_sj) || self::user() === null) {
            return collect();
        }

        $user = self::user();

        return CsaShipment::query()
            ->ledger()
            ->visibleTo($user)
            ->where(fn ($query) => $query->whereNull('tracking_order_id')
                ->orWhereHas('trackingOrder', fn ($orders) => $orders->visibleTo($user)))
            ->with(['trackingOrder:id,no_sj,nama_dealer,badan_usaha_id', 'trackingOrder.badanUsaha:id,kode,nama'])
            ->where('no_sj', $order->no_sj)
            ->where(fn ($query) => $query->whereNull('tracking_order_id')->orWhere('tracking_order_id', '!=', $order->id))
            ->orderBy('badan_usaha_id')
            ->orderBy('tanggal_kirim')
            ->get();
    }

    private static function shipmentLabel(CsaShipment $shipment, TrackingOrder $order): string
    {
        $linkedElsewhere = $shipment->tracking_order_id !== null && $shipment->tracking_order_id !== $order->id
            ? 'sekarang tertaut ke SJ #'.$shipment->tracking_order_id.' ('.collect([$shipment->trackingOrder?->badanUsaha?->nama, $shipment->trackingOrder?->nama_dealer])->filter()->implode(' · ').')'
            : null;

        return collect([
            $shipment->badan_usaha,
            $shipment->tujuan_dealer,
            'Rp '.number_format((float) $shipment->total_nominal_sj, 0, ',', '.'),
            $shipment->tanggal_kirim ? 'kirim '.$shipment->tanggal_kirim->format('d/m/Y') : null,
            $shipment->target_sheet,
            CsaShipment::SOURCE_LABELS[$shipment->source] ?? $shipment->source,
            $linkedElsewhere,
        ])->filter()->implode(' · ');
    }

    private static function candidateDescription(CsaShipment $shipment, TrackingOrder $order): ?string
    {
        if ($shipment->tracking_order_id === null || $shipment->tracking_order_id === $order->id) {
            return null;
        }

        $columns = $shipment->sjFilledColumnLabels();
        $clearNote = $columns === []
            ? 'Data asli pada baris ini tetap dipertahankan.'
            : 'Kolom dari SJ lama yang akan diganti: '.implode(', ', $columns).'. Data asli tetap dipertahankan.';

        return "Sedang tertaut ke SJ #{$shipment->tracking_order_id} ({$shipment->trackingOrder?->nama_dealer}). {$clearNote}";
    }

    private static function unlinkLabel(CsaShipment $shipment, TrackingOrder $order): string
    {
        $owned = $shipment->sjFilledColumnLabels();
        $changes = $owned === [] ? 'Hanya tautan yang dilepas (data asli tetap)' : 'Akan dikosongkan: '.implode(', ', $owned);

        return self::shipmentLabel($shipment, $order).' · '.$changes;
    }

    /**
     * No SJ salah ketik (tidak ditemukan atau menempel ke dealer lain): admin membetulkannya dari foto nota.
     */
    public static function fixNoSj(): Action
    {
        return Action::make('fixNoSj')
            ->label('Perbaiki No SJ')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (TrackingOrder $record): bool => self::hasStatus($record, ...TrackingOrder::MATCH_NEEDS_ACTION) && self::canUpdate($record))
            ->modalHeading('Perbaiki No SJ')
            ->modalDescription(fn (TrackingOrder $record): HtmlString => self::courierSummary($record))
            ->fillForm(fn (TrackingOrder $record): array => [
                'no_sj' => $record->no_sj,
                'badan_usaha_id' => $record->badan_usaha_id,
            ])
            ->schema([
                TextInput::make('no_sj')
                    ->label('No SJ')
                    ->helperText('Sesuai foto nota. Awalan "SJ" dan tanda baca dirapikan otomatis.')
                    ->required()
                    ->maxLength(100),
                Select::make('badan_usaha_id')
                    ->label('Badan usaha')
                    ->helperText('Kosongkan untuk ditebak dari Data Pengiriman.')
                    ->options(fn (): array => BadanUsaha::query()->where('is_active', true)->orderBy('nama')->pluck('nama', 'id')->all())
                    ->searchable(),
                Textarea::make('reason')
                    ->label('Alasan perbaikan')
                    ->required()
                    ->minLength(CorrectionService::REASON_MIN)
                    ->maxLength(CorrectionService::REASON_MAX)
                    ->rows(2)
                    ->placeholder('Contoh: Salah ketik, sesuai foto nota')
                    ->helperText('Tercatat di tab Riwayat Perubahan. Bila perlu persetujuan, No SJ baru berubah setelah disetujui.'),
            ])
            ->modalSubmitActionLabel('Simpan')
            ->action(function (TrackingOrder $record, array $data): void {
                try {
                    $correction = app(CorrectionService::class)->submit($record, self::user() ?? abort(403), Correction::CHANNEL_PANEL, $data['reason'] ?? null, [
                        'no_sj' => $data['no_sj'] ?? null,
                        'badan_usaha_id' => $data['badan_usaha_id'] ?? null,
                    ]);
                } catch (CorrectionRefused $refused) {
                    Notification::make()->title('No SJ belum diperbaiki')->body($refused->getMessage())->danger()->persistent()->send();

                    return;
                }

                if ($correction->isPending()) {
                    Notification::make()
                        ->title('Perbaikan dikirim. Menunggu persetujuan.')
                        ->body('Menunggu '.$correction->currentStep()?->label.'. No SJ belum berubah sampai disetujui.')
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                }

                self::notifyStatus($record->refresh());
            });
    }

    /**
     * Nota memang di luar laporan CSA (nota manual, dll.): keluar dari antrean tanpa membuat data palsu.
     */
    public static function markNonCsa(): Action
    {
        return Action::make('markNonCsa')
            ->label('Tandai Bukan CSA')
            ->icon(Heroicon::OutlinedArchiveBoxXMark)
            ->visible(fn (TrackingOrder $record): bool => self::hasStatus($record, ...TrackingOrder::MATCH_NEEDS_ACTION) && self::canUpdate($record))
            ->requiresConfirmation()
            ->modalHeading(fn (TrackingOrder $record): string => "Tandai SJ {$record->no_sj} Bukan CSA?")
            ->modalDescription('Surat jalan ini keluar dari antrean "Perlu ditindak" karena memang tidak ada di laporan CSA. Bila pengirimannya perlu tercatat, buatkan Data Pengiriman manual setelah ini.')
            ->action(function (TrackingOrder $record): void {
                $record->markNonCsa(true, self::user());

                Notification::make()->title("SJ {$record->no_sj} ditandai Bukan CSA")->success()->send();
            });
    }

    public static function unmarkNonCsa(): Action
    {
        return Action::make('unmarkNonCsa')
            ->label('Batalkan Bukan CSA')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->visible(fn (TrackingOrder $record): bool => self::hasStatus($record, TrackingOrder::MATCH_NON_CSA) && self::canUpdate($record))
            ->requiresConfirmation()
            ->action(function (TrackingOrder $record): void {
                $record->markNonCsa(false);

                self::notifyStatus($record);
            });
    }

    /**
     * Data Pengiriman manual dari surat jalan yang memang tidak ada di laporan CSA. Admin memeriksa isiannya dulu.
     */
    public static function createShipment(): Action
    {
        return Action::make('createShipment')
            ->label('Buat Data Pengiriman')
            ->icon(Heroicon::OutlinedDocumentPlus)
            ->visible(fn (TrackingOrder $record): bool => self::hasStatus($record, TrackingOrder::MATCH_NOT_FOUND, TrackingOrder::MATCH_NON_CSA)
                && (self::user()?->can('create', CsaShipment::class) ?? false))
            ->modalHeading(fn (TrackingOrder $record): string => "Data Pengiriman manual untuk SJ {$record->no_sj}")
            ->modalDescription('Diisi dari surat jalan, periksa dulu sebelum disimpan. Status diterima dan tanggal diterima dilengkapi otomatis dari surat jalan.')
            ->modalWidth('3xl')
            ->fillForm(fn (TrackingOrder $record): array => [
                'tanggal_order' => $record->tanggal_nota?->toDateString(),
                'tanggal_kirim' => ($record->tanggal_pengiriman ?? $record->tanggal_nota)?->toDateString(),
                'badan_usaha' => $record->badanUsaha?->nama,
                'target_sheet' => self::user()?->cabangScope() ?? self::cabangOfDepo($record),
                'tujuan_dealer' => $record->nama_dealer,
                'total_nominal_sj' => (float) $record->jumlah_value_nota,
                'alamat_kirim' => $record->alamat_dealer,
            ])
            ->schema([
                DatePicker::make('tanggal_order')->label('Tanggal Order'),
                DatePicker::make('tanggal_kirim')->label('Tanggal Kirim')->required(),
                TextInput::make('badan_usaha')->label('Badan Usaha')->maxLength(255),
                Select::make('target_sheet')
                    ->label('Depo [Warehouse]')
                    ->options(fn (): array => ShipmentOptions::cabang())
                    ->disabled(fn (): bool => filled(self::user()?->cabangScope()))
                    ->searchable()
                    ->required(),
                TextInput::make('tujuan_dealer')->label('Tujuan Dealer')->required()->maxLength(255),
                TextInput::make('nama_kota')->label('Kota')->maxLength(255),
                TextInput::make('total_nominal_sj')->label('Total Nominal SJ')->numeric()->minValue(0),
                Textarea::make('alamat_kirim')->label('Alamat Kirim')->rows(2)->columnSpanFull(),
            ])
            ->modalSubmitActionLabel('Simpan Data Pengiriman')
            ->action(function (TrackingOrder $record, array $data): void {
                $record->loadMissing('depo');

                CsaShipment::bulkWrite(fn () => DB::transaction(function () use ($data, $record): void {
                    $shipment = CsaShipment::create([
                        ...$data,
                        'source' => CsaShipment::SOURCE_MANUAL,
                        'no_sj' => $record->no_sj,
                        'kode_gudang' => filled($record->depo?->kode) ? strtoupper(trim((string) $record->depo->kode)) : 'MANUAL',
                        // Admin cabang selalu menambah data untuk cabangnya sendiri
                        'target_sheet' => self::user()?->cabangScope() ?? $data['target_sheet'],
                        'total_nominal_sj' => (float) ($data['total_nominal_sj'] ?? 0),
                        'is_synced' => false,
                    ]);

                    // Dibuat dari surat jalan ini oleh admin: langsung tertaut, termasuk bila dealer/harganya diubah
                    app(TrackingOrderShipmentSyncService::class)->link($record, collect([$shipment->refresh()]), self::user());
                }, 3));

                self::notifyStatus($record);
            });
    }

    /**
     * Ringkasan kurir + alasan mengapa surat jalan perlu dicek + informasi pasangan saat ini bila sudah tertaut.
     */
    private static function linkModalDescription(TrackingOrder $order): HtmlString
    {
        $user = self::user();
        $order->loadMissing('badanUsaha');
        $sameNoSjShipments = $order->sameNoSjShipments()
            ->with('badanUsaha:id,kode,nama')
            ->get(['id', 'no_sj', 'source', 'badan_usaha', 'badan_usaha_id', 'target_sheet', 'tujuan_dealer', 'total_nominal_sj', 'tracking_order_id', 'link_source']);

        $lines = [];
        $status = $order->match_status ?? $order->currentMatchStatus();
        if ($status === TrackingOrder::MATCH_NEEDS_CHECK) {
            $sameNoSjOrdersCount = max(1, $order->sameNoSjOrders()->whereNull('bukan_csa_at')->count());
            $lines[] = e(app(TrackingOrderPairComparison::class)->needsCheckDetails($order, $sameNoSjShipments, $sameNoSjOrdersCount, $user)['text']);
        } elseif (($shared = TrackingOrderPairComparison::sharedIssuerExplanation($order->no_sj, $user, $sameNoSjShipments)) !== null) {
            $lines[] = e($shared);
        }

        $linkedRows = $order->linkedShipments()->get();
        if ($linkedRows->isNotEmpty()) {
            $branch = $user?->cabangScope();
            $hasOutsideBranch = $branch !== null && $linkedRows->contains(fn (CsaShipment $row): bool => $row->target_sheet !== $branch);
            if ($hasOutsideBranch) {
                $lines[] = e('Saat ini tertaut ke Data Pengiriman di cabang lain. Pemindahan badan usaha lintas cabang perlu ditangani admin pusat.');
            } else {
                $linkedText = $linkedRows->map(fn (CsaShipment $row): string => collect([$row->badan_usaha, $row->tujuan_dealer, $row->target_sheet])->filter()->implode(' · '))->implode(', ');
                $cleared = $linkedRows->flatMap(fn (CsaShipment $row): array => $row->sjFilledColumnLabels())->unique()->values()->all();
                $clearNote = $cleared === [] ? 'Data asli baris lama tetap aman.' : 'Kolom dari SJ yang dikosongkan pada baris lama: '.implode(', ', $cleared).'; data asli tetap aman.';
                $lines[] = e("Saat ini tertaut ke {$linkedText}. Memilih baris dari badan usaha lain akan mengganti tautan lama. {$clearNote}");
            }
        }

        $lines[] = (string) self::courierSummary($order);

        return new HtmlString(implode('<br>', $lines));
    }

    /**
     * Isian kurir untuk dibandingkan, plus tautan foto nota.
     */
    private static function courierSummary(TrackingOrder $order): HtmlString
    {
        $order->loadMissing('badanUsaha');

        $parts = collect([
            'Isian kurir: '.e((string) $order->nama_dealer),
            $order->badanUsaha ? e($order->badanUsaha->nama) : null,
            'Rp '.number_format((float) $order->jumlah_value_nota, 0, ',', '.'),
            $order->tanggal_nota ? 'nota '.$order->tanggal_nota->format('d/m/Y') : null,
            filled($order->no_sj_input) && $order->no_sj_input !== $order->no_sj ? 'diketik "'.e((string) $order->no_sj_input).'"' : null,
        ])->filter()->implode(' · ');

        $photoUrl = MediaUrl::for($order->foto_nota_sj);
        $photoLink = $photoUrl !== null
            ? ' · <a href="'.e($photoUrl).'" target="_blank" rel="noopener" class="text-primary-600 underline">Buka foto nota</a>'
            : '';

        return new HtmlString($parts.$photoLink);
    }

    /**
     * Cabang Data Pengiriman dari depo kurir, bila ada di daftar cabang.
     */
    private static function cabangOfDepo(TrackingOrder $order): ?string
    {
        $depo = $order->depo;
        if ($depo === null) {
            return null;
        }

        $cabang = WarehouseMapping::query()->where('csa_code', strtoupper(trim((string) $depo->kode)))->value('target_sheet')
            ?: strtoupper(trim((string) $depo->nama));

        return array_key_exists($cabang, ShipmentOptions::cabang()) ? $cabang : null;
    }

    private static function notifyStatus(TrackingOrder $order): void
    {
        $status = $order->currentMatchStatus();

        Notification::make()
            ->title("SJ {$order->no_sj}: ".(TrackingOrder::MATCH_LABELS[$status] ?? $status))
            ->body(TrackingOrder::MATCH_DESCRIPTIONS[$status] ?? null)
            ->{$status === TrackingOrder::MATCH_MATCHED ? 'success' : 'warning'}()
            ->send();
    }

    private static function hasStatus(TrackingOrder $order, string ...$statuses): bool
    {
        return in_array($order->match_status ?? $order->currentMatchStatus(), $statuses, true);
    }

    private static function canUpdate(TrackingOrder $order): bool
    {
        return self::user()?->can('update', $order) ?? false;
    }

    private static function canManagePair(TrackingOrder $order): bool
    {
        return self::canUpdate($order) && (self::user()?->can('update', new CsaShipment) ?? false);
    }

    private static function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
