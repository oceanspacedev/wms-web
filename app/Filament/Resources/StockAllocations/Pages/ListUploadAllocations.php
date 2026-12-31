<?php

namespace App\Filament\Resources\StockAllocations\Pages;

use App\Filament\Resources\StockAllocations\StockAllocationResource;
use App\Models\StockAllocation;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

class ListUploadAllocations extends ListRecords
{
    protected static string $resource = StockAllocationResource::class;

    protected static ?string $title = 'Alokasi per Badan Usaha';

    protected static ?string $breadcrumb = 'Detail upload';

    #[Locked]
    public string $uploadId;

    #[Locked]
    public string $fileName;

    public function mount(?string $uploadId = null): void
    {
        abort_unless(filled($uploadId), 404);
        $this->uploadId = $uploadId;
        parent::mount();
    }

    protected function authorizeAccess(): void
    {
        Gate::authorize('viewAny', StockAllocation::class);
        $allocation = StockAllocationResource::getEloquentQuery()->where('upload_id', $this->uploadId)->firstOrFail();
        Gate::authorize('view', $allocation);
        $this->fileName = $allocation->file_name ?? $allocation->name;
    }

    public function getSubheading(): Htmlable
    {
        $allocations = StockAllocationResource::getEloquentQuery()
            ->where('upload_id', $this->uploadId)
            ->get(['import_issue', 'transfer_qty', 'transfer_count', 'po_qty_before', 'po_qty_after']);
        $ready = $allocations->whereNull('import_issue');

        return view('filament.stock-allocations.upload-overview', [
            'fileName' => $this->fileName,
            'companies' => $allocations->count(),
            'completed' => $ready->count(),
            'suggestions' => $ready->sum('transfer_count'),
            'transfer' => $ready->sum('transfer_qty'),
            'before' => $ready->sum('po_qty_before'),
            'after' => $ready->sum('po_qty_after'),
        ]);
    }
}
