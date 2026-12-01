<?php

namespace App\Filament\Resources\DealerAliases\Pages;

use App\Filament\Resources\DealerAliases\DealerAliasResource;
use App\Models\DealerAlias;
use App\Models\User;
use App\Services\DealerAliasSuggester;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

class ManageDealerAliases extends ManageRecords
{
    protected static string $resource = DealerAliasResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->suggestAction(),
            CreateAction::make()
                ->modalWidth(Width::Large)
                ->mutateDataUsing(fn (array $data): array => [...$data, 'source' => DealerAlias::SOURCE_MANUAL, 'created_by' => auth()->id()]),
        ];
    }

    /**
     * Pasangan nama dari surat jalan yang No SJ, badan usaha, dan harganya cocok dengan baris laporan, tapi nama
     * dealernya lain. Admin mencentang yang memang dealer yang sama; surat jalannya langsung tertaut.
     */
    private function suggestAction(): Action
    {
        return Action::make('suggestAliases')
            ->label('Saran dari data')
            ->icon(Heroicon::OutlinedLightBulb)
            ->color('gray')
            ->authorize(fn (): bool => auth()->user()?->can('create', DealerAlias::class) ?? false)
            ->modalHeading('Saran alias dealer')
            ->modalDescription('Surat jalan yang No SJ, badan usaha, dan harganya cocok dengan Data Pengiriman, tapi nama dealernya lain. Centang hanya pasangan yang memang dealer yang sama (cek foto nota bila ragu).')
            ->modalWidth(Width::FourExtraLarge)
            ->schema(fn (): array => [
                CheckboxList::make('pairs')
                    ->hiddenLabel()
                    ->options($this->suggestions()->mapWithKeys(fn (array $pair): array => [
                        $pair['key'] => "{$pair['courier']}  ⇄  {$pair['report']}",
                    ])->all())
                    ->descriptions($this->suggestions()->mapWithKeys(fn (array $pair): array => [
                        $pair['key'] => count($pair['sj_numbers']).' surat jalan: '.implode(', ', array_slice($pair['sj_numbers'], 0, 5))
                            .(count($pair['sj_numbers']) > 5 ? ', …' : ''),
                    ])->all())
                    ->bulkToggleable()
                    ->searchable()
                    ->noSearchResultsMessage('Tidak ada saran yang cocok.')
                    ->required(),
            ])
            ->modalSubmitActionLabel('Simpan alias')
            ->action(function (array $data): void {
                $user = auth()->user();
                $chosen = $this->suggestions()->whereIn('key', $data['pairs'] ?? []);
                $created = 0;

                foreach ($chosen as $pair) {
                    $created += DealerAlias::remember($pair['courier'], $pair['report'], DealerAlias::SOURCE_SUGGESTION, $user instanceof User ? $user : null) !== null ? 1 : 0;
                }

                Notification::make()
                    ->title("{$created} alias dealer disimpan")
                    ->body('Surat jalan dengan pasangan nama ini sudah dicocokkan ulang.')
                    ->success()
                    ->send();
            });
    }

    /**
     * @return Collection<int, array{key: string, courier: string, report: string, sj_numbers: list<string>}>
     */
    private function suggestions(): Collection
    {
        return once(fn (): Collection => app(DealerAliasSuggester::class)->suggest());
    }
}
