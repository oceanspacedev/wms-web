<?php

namespace App\Filament\Resources\DealerReturns;

use App\Filament\Resources\DealerReturns\Pages\ManageDealerReturns;
use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use App\Services\DealerReturnService;
use BackedEnum;
use Filament\Actions\Action;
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
                TextColumn::make('dealer')->label('Dealer')->searchable(['dealer', 'dealer_code'])->description(fn (DealerReturn $record): string => $record->depo_name ?? 'Form umum'),
                TextColumn::make('product')->label('Produk')->state(fn (DealerReturn $record): string => $record->unitName())->searchable(['brand', 'product', 'imei', 'invoice', 'inbound_tracking_number', 'outbound_tracking_number'])
                    ->description(fn (DealerReturn $record): ?string => $record->imei),
                TextColumn::make('category')->label('Kategori')->badge()->color('gray')
                    ->description(fn (DealerReturn $record): ?string => $record->subcategory),
                TextColumn::make('purchased_at')->label('Dibeli')->date('d M Y')->sortable()
                    ->description(fn (DealerReturn $record): ?string => $record->purchased_at ? $record->purchased_at->diffInDays($record->created_at->startOfDay()).' hari saat diajukan' : null),
                TextColumn::make('status')->label('Keputusan')->badge()
                    ->state(fn (DealerReturn $record): string => $record->reviewStatus())
                    ->formatStateUsing(fn (string $state): string => DealerReturn::REVIEW_LABELS[$state])
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success',
                        'rejected' => 'danger',
                        default => 'warning',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')->label('Keputusan')->options(DealerReturn::REVIEW_LABELS)
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->forReviewStatus($data['value'] ?? '');
                    }),
                SelectFilter::make('category')->label('Kategori')->options(fn (): array => DealerReturnCategory::whereNull('parent_id')->pluck('name', 'code')->all()),
                SelectFilter::make('subcategory')->label('Subkategori')
                    ->options(fn (): array => DealerReturnCategory::whereNotNull('parent_id')->pluck('name', 'code')->all())
                    ->visible(fn (): bool => DealerReturnCategory::whereNotNull('parent_id')->exists()),
            ])
            ->recordActions([
                self::returnAction('detail', 'Detail')->authorize('view')
                    ->visible(fn (DealerReturn $record): bool => ! auth()->user()->can('update', $record))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),
                self::decisionAction(),
            ]);
    }

    private static function decisionAction(): Action
    {
        return self::returnAction('review', 'Verifikasi')->authorize('update')
            ->beforeFormFilled(fn (ManageDealerReturns $livewire) => $livewire->cancelDecisionConfirmation())
            ->schema([
                ToggleButtons::make('status')
                    ->label('Apakah unit layak diretur?')
                    ->options(['approved' => 'Layak retur · Kirim unit', 'rejected' => 'Tidak layak retur · Jangan kirim'])
                    ->colors(['approved' => 'success', 'rejected' => 'danger'])
                    ->inline()
                    ->disabled(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->dehydrated()
                    ->required()
                    ->live(),
                Textarea::make('note')
                    ->label(fn (Get $get): string => $get('status') === 'rejected' ? 'Alasan penolakan' : 'Catatan untuk dealer')
                    ->placeholder(fn (Get $get): string => $get('status') === 'rejected'
                        ? 'Jelaskan alasan unit tidak layak diretur'
                        : 'Tuliskan alamat tujuan atau petunjuk pengiriman')
                    ->visible(fn (Get $get): bool => filled($get('status')))
                    ->required()
                    ->validationMessages(['required' => ':attribute wajib diisi.'])
                    ->readOnly(fn (ManageDealerReturns $livewire): bool => $livewire->pendingDecision !== null)
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Simpan keputusan')
            ->modalCancelActionLabel('Batal')
            ->modalFooterActions(function (Action $action, ManageDealerReturns $livewire, DealerReturn $record): array {
                if (! $livewire->pendingDecision) {
                    return [$action->getModalSubmitAction(), $action->getModalCancelAction()];
                }

                return [
                    Action::make('confirmation')->view('dealer-returns.confirm-decision', [
                        'claim' => $record,
                        'choice' => $livewire->pendingDecision['choice'],
                    ]),
                ];
            })
            ->action(function (Action $action, ManageDealerReturns $livewire, DealerReturn $record, array $data, array $arguments, DealerReturnService $service): void {
                $decision = ['id' => $record->id, 'choice' => $data['status'], 'note' => $data['note']];
                if (($arguments['confirmed'] ?? false) !== true || $livewire->pendingDecision !== $decision) {
                    $livewire->pendingDecision = $decision;
                    $action->halt();
                }

                $service->review($record, $data['status'], $data['note'], auth()->user());
                $livewire->pendingDecision = null;
            });
    }

    private static function returnAction(string $name, string $label): Action
    {
        return Action::make($name)
            ->label($label)
            ->modalHeading(fn (DealerReturn $record): string => "{$label} retur · {$record->number()}")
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
