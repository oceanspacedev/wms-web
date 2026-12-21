<?php

namespace App\Filament\Resources\DealerReturns\Pages;

use App\Filament\Resources\DealerReturns\DealerReturnResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Livewire\Attributes\Locked;

class ManageDealerReturns extends ManageRecords
{
    protected static string $resource = DealerReturnResource::class;

    /** @var array{id: int, choice: string, note: ?string, center?: ?array, photo?: ?string}|null */
    #[Locked]
    public ?array $pendingDecision = null;

    public function cancelDecisionConfirmation(): void
    {
        $this->pendingDecision = null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openForm')
                ->label('Buka form retur')
                ->url(route('returns.create'))
                ->openUrlInNewTab(),
        ];
    }
}
