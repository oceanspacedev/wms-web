<?php

use App\Jobs\ProcessCsaImportJob;
use App\Models\CsaImport;
use App\Services\BadanUsahaResolver;
use App\Services\CsaExcelParserService;
use App\Services\TransferOrderReportParser;
use App\Services\XlsxReader;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $resolver = app(BadanUsahaResolver::class);
        $reader = app(XlsxReader::class);
        $parser = app(CsaExcelParserService::class);

        $imports = CsaImport::query()
            ->where('report_type', CsaImport::REPORT_TRANSFER)
            ->where('status', 'completed')
            ->where('total_shipments', 0)
            ->orderBy('id')
            ->get();

        foreach ($imports as $import) {
            if (! $this->isCompleteSelularUpload((string) $import->file_path, $reader, $resolver)) {
                continue;
            }

            try {
                (new ProcessCsaImportJob($import, false))->handle($parser);
            } catch (Throwable) {
                // Jangan gagalkan deploy bila file tertentu bermasalah; admin tetap bisa upload ulang.
            }
        }
    }

    public function down(): void
    {
        // Data TO hasil pemrosesan ulang tidak perlu dihapus saat rollback.
    }

    private function isCompleteSelularUpload(string $rawPath, XlsxReader $reader, BadanUsahaResolver $resolver): bool
    {
        if ($rawPath === '') {
            return false;
        }

        $candidates = [
            $rawPath,
            storage_path('app/'.$rawPath),
            storage_path('app/private/'.$rawPath),
        ];

        $filePath = null;

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $filePath = $candidate;

                break;
            }
        }

        if ($filePath === null) {
            return false;
        }

        try {
            $sharedStrings = $reader->sharedStrings($filePath);
            $sheets = $reader->sheets($filePath);

            foreach ($sheets as $sheetPath) {
                foreach ($reader->iterateRows($filePath, $sheetPath, $sharedStrings) as $cells) {
                    $rowNumber = (int) ($cells['_row'] ?? 0);

                    if ($rowNumber >= 8) {
                        break;
                    }

                    $title = trim((string) ($cells['A'] ?? ''));

                    if ($title === '') {
                        continue;
                    }

                    $resolved = $resolver->resolve($title);

                    if ($resolved !== null) {
                        return $resolved->nama === TransferOrderReportParser::COMPLETE_SELULAR_BADAN_USAHA;
                    }
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }
};
