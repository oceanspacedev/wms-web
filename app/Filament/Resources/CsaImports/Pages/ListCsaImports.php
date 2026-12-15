<?php

namespace App\Filament\Resources\CsaImports\Pages;

use App\Filament\Resources\CsaImports\CsaImportResource;
use App\Jobs\ProcessCsaImportJob;
use App\Models\CsaImport;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

class ListCsaImports extends ListRecords
{
    protected static string $resource = CsaImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Upload Laporan')
                ->modalHeading('Upload Laporan')
                ->modalSubmitActionLabel('Upload')
                ->modalWidth(Width::Medium)
                ->createAnother(false)
                ->using(function (array $data): CsaImport {
                    $relativePaths = array_values(array_filter(
                        Arr::wrap($data['excel_file'] ?? []),
                        static fn (mixed $path): bool => is_string($path) && $path !== '',
                    ));
                    $originalNames = is_array($data['original_file_names'] ?? null)
                        ? $data['original_file_names']
                        : [];

                    /** @var CsaImport|null $lastRecord */
                    $lastRecord = null;

                    foreach ($relativePaths as $relativePath) {
                        $fullPath = Storage::disk('local')->path($relativePath);
                        $originalName = $originalNames[$relativePath] ?? null;
                        $fileName = is_string($originalName) && trim($originalName) !== ''
                            ? basename($originalName)
                            : basename($relativePath);

                        /** @var CsaImport $record */
                        $record = CsaImport::create([
                            'user_id' => auth()->id(),
                            'file_name' => $fileName,
                            'file_path' => $fullPath,
                            'status' => 'pending',
                            'total_raw_rows' => 0,
                            'total_shipments' => 0,
                            'total_synced' => 0,
                        ]);

                        // Upload hanya menyimpan file; ekstraksi berjalan di antrean agar request tidak timeout
                        ProcessCsaImportJob::dispatch($record);

                        $lastRecord = $record;
                    }

                    return $lastRecord ?? new CsaImport;
                })
                ->successNotification(function (array $data): Notification {
                    $count = count(array_filter(
                        Arr::wrap($data['excel_file'] ?? []),
                        static fn (mixed $path): bool => is_string($path) && $path !== '',
                    ));

                    $body = $count > 1
                        ? "{$count} file sedang diproses di belakang layar. Status di tabel akan diperbarui otomatis."
                        : 'Data sedang diproses di belakang layar. Status di tabel akan diperbarui otomatis.';

                    return Notification::make()
                        ->title('File berhasil diunggah')
                        ->body($body)
                        ->success();
                }),
        ];
    }
}
