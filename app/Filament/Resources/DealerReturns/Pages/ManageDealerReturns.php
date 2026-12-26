<?php

namespace App\Filament\Resources\DealerReturns\Pages;

use App\Filament\Resources\DealerReturns\DealerReturnResource;
use App\Services\DealerReturnExporter;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ManageDealerReturns extends ManageRecords
{
    protected static string $resource = DealerReturnResource::class;

    /** @var array{id: int, choice: string, note: ?string, center?: ?array, photo?: ?string, final_form?: string, imei_match?: string, findings?: string}|null */
    #[Locked]
    public ?array $pendingDecision = null;

    public function cancelDecisionConfirmation(): void
    {
        $this->pendingDecision = null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('Export Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->tooltip('Unduh semua pengajuan sesuai filter dan pencarian aktif')
                ->authorize(fn (): bool => DealerReturnResource::canViewAny() && auth()->user()->can('View:DealerReturn'))
                ->action(fn (DealerReturnExporter $exporter): StreamedResponse => $exporter->download($this->getTableQueryForExport())),
            Action::make('openForm')
                ->label('Buka form retur')
                ->url(route('returns.create'))
                ->openUrlInNewTab(),
        ];
    }
}
