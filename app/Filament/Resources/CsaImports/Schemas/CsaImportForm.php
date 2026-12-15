<?php

namespace App\Filament\Resources\CsaImports\Schemas;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Schema;

class CsaImportForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                FileUpload::make('excel_file')
                    ->label('File Excel')
                    ->disk('local')
                    ->directory('csa_imports')
                    ->multiple()
                    ->appendFiles()
                    ->storeFileNamesIn('original_file_names')
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/octet-stream',
                        'application/zip',
                    ])
                    ->required()
                    ->maxSize(102400)
                    ->helperText('Bisa pilih satu atau beberapa file sekaligus (laporan penjualan CSA / realisasi TO). Semua file diproses di belakang layar ke menu Data Pengiriman.'),

                Hidden::make('original_file_names'),
            ]);
    }
}
