<?php

namespace App\Filament\Resources\DealerReturns;

use App\Filament\Resources\DealerReturns\Pages\ManageDealerReturns;
use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use App\Models\ServiceCenter;
use App\Services\DealerReturnService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DealerReturnResource extends Resource
{
    protected static ?string $model = DealerReturn::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static \UnitEnum|string|null $navigationGroup = 'Retur';

    protected static ?string $modelLabel = 'Pengajuan Retur';

    protected static ?string $pluralModelLabel = 'Pengajuan Retur';

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()->when($user?->depo_id && ! $user->hasRole('super_admin'),
            fn (Builder $query): Builder => $query->where('depo_id', $user->depo_id));
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label('No. retur')->formatStateUsing(fn (DealerReturn $record): string => $record->number())
                    ->description(fn (DealerReturn $record): string => $record->created_at->format('d M Y H:i'))->sortable(),
                TextColumn::make('dealer')->label('Dealer')->wrap()
                    ->searchable(['dealer', 'dealer_code', 'additional_data.reported_dealer_code', 'additional_data.city'])
                    ->description(fn (DealerReturn $record): string => implode(' · ', array_filter([
                        $record->dealer_code ?? $record->additional_data['reported_dealer_code'] ?? null,
                        $record->additional_data['city'] ?? $record->depo_name,
                    ])) ?: 'Form umum'),
                TextColumn::make('pic')->label('Nama PIC')->wrap()
                    ->description(fn (DealerReturn $record): string => $record->localPhone())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->where('pic', 'like', "%{$search}%")
                        ->orWhere(fn (Builder $query): Builder => $query->forPhone($search))),
                TextColumn::make('product')->label('Produk')->state(fn (DealerReturn $record): string => $record->unitName())
                    ->searchable(['brand', 'product', 'imei', 'additional_data.imei_2', 'additional_data.serial_number', 'invoice', 'inbound_tracking_number', 'outbound_tracking_number'])
                    ->description(fn (DealerReturn $record): ?string => $record->imei),
                TextColumn::make('complaint')->label('Kerusakan')->wrap()->limit(65)
                    ->state(fn (DealerReturn $record): ?string => $record->damageSummary() ?: $record->complaint)
                    ->description(fn (DealerReturn $record): ?string => isset($record->additional_data['requested_resolution'])
                        ? 'Usulan · '.$record->additional_data['requested_resolution']
                        : ($record->category ? $record->categoryLabel() : null))
                    ->searchable(['complaint', 'additional_data.damage_types', 'additional_data.other_damage', 'additional_data.requested_resolution']),
                TextColumn::make('purchased_at')->label('Dibeli')->date('d M Y')->sortable()
                    ->description(fn (DealerReturn $record): ?string => $record->purchased_at ? $record->purchased_at->diffInDays($record->created_at->startOfDay()).' hari saat diajukan' : null),
                TextColumn::make('status')->label('Riwayat proses')->badge()
                    ->description(fn (DealerReturn $record): ?string => DealerReturn::RESOLUTIONS[$record->resolution] ?? null)
                    ->formatStateUsing(fn (DealerReturn $record): string => $record->adminStatusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        'completed' => 'success',
                        'approved', 'service' => 'info',
                        'rejected' => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('eligibility')->label('Status kelayakan')->badge()->placeholder('Belum dinilai')
                    ->state(fn (DealerReturn $record): ?string => $record->eligibility())
                    ->formatStateUsing(fn (string $state): string => DealerReturn::ELIGIBILITY_LABELS[$state])
                    ->color(fn (string $state): string => $state === 'eligible' ? 'success' : 'danger'),
            ])
            ->filters([
                SelectFilter::make('status')->label('Riwayat proses')->options(collect(DealerReturn::REVIEW_LABELS)->except('awaiting_handover')->all()),
                SelectFilter::make('eligibility')->label('Status kelayakan')->options(DealerReturn::ELIGIBILITY_LABELS)
                    ->query(fn (Builder $query, array $data): Builder => $query->forEligibility($data['value'] ?? null)),
                SelectFilter::make('resolution')->label('Hasil retur')->multiple()
                    ->options(DealerReturn::INSPECTION_RESULTS + DealerReturn::RESOLUTIONS),
                SelectFilter::make('category')->label('Kategori lama')
                    ->options(fn (): array => DealerReturnCategory::whereNull('parent_id')->pluck('name', 'code')->all())
                    ->visible(fn (): bool => static::getEloquentQuery()->where('category', '!=', '')->exists()),
                SelectFilter::make('subcategory')->label('Subkategori')
                    ->options(fn (): array => DealerReturnCategory::whereNotNull('parent_id')->pluck('name', 'code')->all())
                    ->visible(fn (): bool => static::getEloquentQuery()->whereNotNull('subcategory')->exists()),
            ])
            ->recordActions([
                self::returnAction('detail', 'Detail')->authorize('view')
                    ->visible(fn (DealerReturn $record): bool => ! auth()->user()->canAny(['update', 'receive', 'inspect'], $record))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),
                self::decisionAction(),
                self::returnAction('receive', 'Terima barang')->authorize('receive')
                    ->modalDescription('Konfirmasi setelah unit tiba di gudang. Dealer akan menerima WhatsApp bahwa barang sudah diterima dan sedang diperiksa.')
                    ->modalSubmitActionLabel('Ya, barang sudah diterima')
                    ->action(fn (DealerReturn $record, DealerReturnService $service) => $service->receive($record, auth()->user()))
                    ->successNotificationTitle('Barang diterima. Silakan periksa kondisi unit.'),
                self::inspectionAction(),
            ]);
    }

    private static function decisionAction(): Action
    {
        return self::withConfirmation(self::returnAction('review', 'Verifikasi')->authorize('update'))
            ->schema([
                ToggleButtons::make('status')
                    ->label('Keputusan verifikasi')
                    ->options(fn (DealerReturn $record): array => [
                        'approved' => 'Setujui pengiriman ke depo',
                        ...($record->allowsService() ? ['service' => 'Arahkan ke Service Center'] : []),
                        'rejected' => 'Tidak layak retur · Jangan kirim',
                    ])
                    ->colors(['approved' => 'success', 'service' => 'info', 'rejected' => 'danger'])
                    ->inline()
                    ->disabled(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->dehydrated()
                    ->required()
                    ->live(),
                Select::make('service_center_id')
                    ->label('Service Center tujuan')->placeholder('Pilih Service Center')
                    ->visible(fn (Get $get): bool => $get('status') === 'service')
                    ->options(fn (): array => ServiceCenter::active()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()->live()->required()->rule('integer')
                    ->validationMessages(['required' => 'Pilih Service Center tujuan.', 'in' => 'Pilih Service Center yang aktif.'])
                    ->disabled(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->dehydrated()
                    ->helperText(function (Get $get): string {
                        $id = $get('service_center_id');
                        if (filled($id) && is_numeric($id)) {
                            $center = ServiceCenter::active()->find($id);

                            return $center ? "{$center->address} · WhatsApp +{$center->whatsapp}" : 'Tujuan tidak aktif. Pilih Service Center lain.';
                        }

                        return ServiceCenter::active()->exists()
                            ? 'Dealer akan menerima alamat dan nomor WhatsApp tujuan. Unit tidak dikirim ke depo.'
                            : 'Belum ada tujuan aktif. Tambahkan atau aktifkan Service Center di Master Data → Master Service Center.';
                    }),
                Textarea::make('note')
                    ->label(fn (Get $get): string => $get('status') === 'rejected' ? 'Alasan penolakan' : 'Catatan untuk dealer')
                    ->placeholder(fn (Get $get): string => match ($get('status')) {
                        'rejected' => 'Jelaskan alasan unit tidak layak diretur',
                        'service' => 'Contoh: Bawa nota pembelian dan kartu garansi saat datang ke Service Center.',
                        default => 'Tuliskan alamat tujuan atau petunjuk pengiriman',
                    })
                    ->visible(fn (Get $get): bool => filled($get('status')))
                    ->required()
                    ->validationMessages(['required' => ':attribute wajib diisi.'])
                    ->readOnly(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Simpan keputusan')
            ->modalCancelActionLabel('Batal')
            ->action(function (Action $action, ManageDealerReturns $livewire, DealerReturn $record, array $data, array $arguments, DealerReturnService $service): void {
                $center = $data['status'] === 'service' ? ServiceCenter::active()->find($data['service_center_id']) : null;
                if ($data['status'] === 'service' && ! $center) {
                    throw ValidationException::withMessages(['service_center_id' => 'Pilih Service Center yang aktif.']);
                }

                $decision = ['id' => $record->id, 'choice' => $data['status'], 'note' => $data['note'], 'center' => $center?->contact()];
                self::confirmDecision($action, $livewire, $arguments, $decision);

                $service->review($record, $data['status'], $data['note'], auth()->user(), $center);
                $livewire->pendingDecision = null;
            });
    }

    private static function inspectionAction(): Action
    {
        return self::withConfirmation(self::returnAction('inspect', 'Hasil pemeriksaan')->authorize('inspect'))
            ->modalDescription('Isi dan paraf bagian H pada formulir asli. Pastikan hasil di bawah sama dengan yang tertulis di formulir.')
            ->schema([
                ToggleButtons::make('imei_match')->label('Apakah IMEI unit sesuai dengan faktur?')
                    ->options(['yes' => 'Sesuai', 'no' => 'Tidak sesuai'])->inline()->required()
                    ->disabled(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->dehydrated(),
                Textarea::make('findings')->label('Hasil pengecekan')
                    ->placeholder('Tuliskan kondisi unit dan hasil pengujian untuk dealer.')
                    ->readOnly(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->rows(2)->maxLength(1000)->required(),
                ToggleButtons::make('resolution')->label('Hasil pemeriksaan fisik')
                    ->options(fn (DealerReturn $record): array => $record->inspectionResults())
                    ->colors(['replacement' => 'success', 'invoice_adjustment' => 'success', 'credit' => 'info', 'exchange' => 'warning', 'unchanged' => 'danger'])
                    ->inline()->live()->required()
                    ->disabled(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->dehydrated(),
                Textarea::make('reason')
                    ->label(fn (Get $get): string => $get('resolution') === 'unchanged' ? 'Alasan pengembalian untuk dealer' : 'Keterangan untuk dealer')
                    ->placeholder(fn (Get $get): string => match ($get('resolution')) {
                        'invoice_adjustment' => 'Cantumkan nomor faktur dan rincian pengurangan tagihan.',
                        'credit' => 'Jelaskan nilai dan cara penggunaan nota kredit.',
                        'exchange' => 'Sebutkan barang pengganti dan cara penukarannya.',
                        'replacement' => 'Tambahkan catatan untuk dealer jika diperlukan.',
                        default => 'Jelaskan kondisi unit yang tidak memenuhi syarat retur.',
                    })
                    ->required(fn (DealerReturn $record, Get $get): bool => $record->requiresInspectionNote($get('resolution')))
                    ->validationMessages(['required' => ':attribute wajib diisi.'])
                    ->readOnly(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->rows(2)->maxLength(1000),
                FileUpload::make('photo')->label('Foto hasil pemeriksaan')
                    ->helperText('JPG atau PNG, maksimal 5 MB. Dealer bisa melihat foto ini di halaman status.')
                    ->visible(fn (Get $get): bool => $get('resolution') === 'unchanged')
                    ->disk('local')->visibility('private')->storeFiles(false)
                    ->image()->acceptedFileTypes(['image/jpeg', 'image/png'])->maxSize(5120)->required()
                    ->disabled(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->dehydrated(),
                FileUpload::make('final_form')->label('Formulir final gudang')
                    ->helperText('Unggah hasil pindai PDF atau foto JPG/PNG, maksimal 5 MB. File ini akan dikirim ke WhatsApp dealer.')
                    ->disk('local')->visibility('private')->storeFiles(false)
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(5120)->required()
                    ->disabled(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->dehydrated(),
                Checkbox::make('final_confirmed')
                    ->label('Saya sudah memeriksa nomor retur, kelengkapan bagian H, dan paraf pemeriksa pada formulir final.')
                    ->accepted()->validationMessages(['accepted' => 'Konfirmasi bahwa formulir sudah diisi dan diparaf.'])
                    ->disabled(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->dehydrated(),
            ])
            ->modalSubmitActionLabel('Simpan hasil')
            ->action(function (Action $action, ManageDealerReturns $livewire, DealerReturn $record, array $data, array $arguments, DealerReturnService $service): void {
                $photo = $data['resolution'] === 'unchanged' ? ($data['photo'] ?? null) : null;
                if (! (($data['final_form'] ?? null) instanceof UploadedFile)) {
                    throw ValidationException::withMessages(['final_form' => 'Unggah formulir yang sudah diisi dan diparaf.']);
                }
                if ($data['resolution'] === 'unchanged' && ! ($photo instanceof UploadedFile)) {
                    throw ValidationException::withMessages(['photo' => 'Unggah foto hasil pemeriksaan.']);
                }

                self::confirmDecision($action, $livewire, $arguments, [
                    'id' => $record->id, 'choice' => $data['resolution'], 'note' => $data['reason'] ?? null,
                    'photo' => $photo?->getFilename(),
                    'final_form' => $data['final_form']->getFilename(),
                    'imei_match' => $data['imei_match'], 'findings' => $data['findings'],
                ]);

                $service->inspect($record, auth()->user(), $data['resolution'], $data['reason'] ?? null, $photo, [
                    'final_form' => $data['final_form'], 'final_confirmed' => $data['final_confirmed'],
                    'imei_match' => $data['imei_match'], 'findings' => $data['findings'],
                ]);
                $livewire->pendingDecision = null;
            })
            ->successNotificationTitle('Hasil pemeriksaan disimpan. Retur selesai.');
    }

    private static function confirmDecision(Action $action, ManageDealerReturns $livewire, array $arguments, array $decision): void
    {
        if (($arguments['confirmed'] ?? false) !== true || $livewire->pendingDecision !== $decision) {
            $livewire->pendingDecision = $decision;
            $action->halt();
        }
    }

    private static function withConfirmation(Action $action): Action
    {
        return $action->beforeFormFilled(fn (ManageDealerReturns $livewire) => $livewire->cancelDecisionConfirmation())
            ->modalFooterActions(function (Action $action, ManageDealerReturns $livewire, DealerReturn $record): array {
                if (! $livewire->pendingDecision) {
                    return [$action->getModalSubmitAction(), $action->getModalCancelAction()];
                }

                return [
                    Action::make('confirmation')->view('dealer-returns.confirm-decision', [
                        'claim' => $record,
                        'choice' => $livewire->pendingDecision['choice'],
                        'center' => $livewire->pendingDecision['center'] ?? null,
                    ]),
                ];
            });
    }

    private static function returnAction(string $name, string $label): Action
    {
        return Action::make($name)
            ->label($label)
            ->modalCancelActionLabel('Batal')
            ->modalHeading(fn (DealerReturn $record): string => ($name === 'review' || $name === 'detail' ? $label.' retur' : $label).' · '.$record->number())
            ->modalWidth(Width::FiveExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalFooterActionsAlignment(Alignment::End)
            ->modalContent(fn (DealerReturn $record): View => view('dealer-returns.detail', ['claim' => $record]));
    }

    public static function getPages(): array
    {
        return ['index' => ManageDealerReturns::route('/')];
    }
}
