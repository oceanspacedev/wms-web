<?php

use App\Models\BadanUsaha;
use App\Models\CsaImport;
use App\Models\CsaShipment;
use App\Services\BadanUsahaResolver;
use App\Services\TrackingOrderShipmentSyncService;
use App\Services\XlsxReader;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Kode gudang/toko khusus CV. COMPLETE SELULAR (dipakai sebagai fallback bila file .xlsx upload sudah tidak ada di disk).
     *
     * @var list<string>
     */
    private const COMPLETE_SELULAR_WAREHOUSE_CODES = [
        'GCACC',
        'GHM',
        'GNRCR',
        'GNRPW',
        'GOLCR',
        'GS',
        'TBBK',
        'TCA01',
        'TCLP',
        'TGBG',
        'TGSJT',
        'THM02',
        'TINTP',
        'TJW',
        'TJW2',
        'TKRO',
        'TMCLD',
        'TMEGU',
        'TMJTW',
        'TMSDG',
        'TOKO',
        'TPAT',
        'TPBR2',
        'TPLAZ',
        'TPRM',
        'TSJTB',
        'TTGL',
        'TTVP',
    ];

    private const DEFAULT_MSI_FALLBACK = 'PT. MEDIA SELULAR INDONESIA';

    public function up(): void
    {
        $completeSelular = BadanUsaha::query()
            ->where('kode', 'CPL')
            ->orWhere('nama', 'CV. COMPLETE SELULAR')
            ->first();

        if ($completeSelular === null) {
            return;
        }

        $resolver = app(BadanUsahaResolver::class);
        $reader = app(XlsxReader::class);
        $now = now();
        $affectedNoSjs = [];
        $handledImportIds = [];

        // 1. Cek langsung file Excel asli dari setiap upload Penjualan CSA yang sudah selesai
        $salesImports = DB::table('csa_imports')
            ->where('report_type', CsaImport::REPORT_SALES)
            ->where('status', 'completed')
            ->get(['id', 'file_path', 'period_start', 'period_end']);

        foreach ($salesImports as $import) {
            $resolved = $this->detectCompanyFromUploadedFile((string) $import->file_path, $reader, $resolver);

            if ($resolved === null || $resolved->nama === self::DEFAULT_MSI_FALLBACK) {
                continue;
            }

            $handledImportIds[] = (int) $import->id;

            $matchingNoSjs = DB::table('csa_shipments')
                ->where('csa_import_id', $import->id)
                ->where('source', CsaShipment::SOURCE_CSA)
                ->where('badan_usaha', self::DEFAULT_MSI_FALLBACK)
                ->pluck('no_sj')
                ->all();

            if ($matchingNoSjs === []) {
                continue;
            }

            DB::table('csa_shipments')
                ->where('csa_import_id', $import->id)
                ->where('source', CsaShipment::SOURCE_CSA)
                ->where('badan_usaha', self::DEFAULT_MSI_FALLBACK)
                ->update([
                    'badan_usaha' => $resolved->nama,
                    'badan_usaha_id' => $resolved->id,
                    'updated_at' => $now,
                ]);

            array_push($affectedNoSjs, ...$matchingNoSjs);
        }

        // 2. Fallback bila file Excel asli sudah terhapus di disk: identifikasi lewat kode gudang/toko khusus CV. COMPLETE SELULAR
        $fallbackRows = DB::table('csa_shipments')
            ->where('source', CsaShipment::SOURCE_CSA)
            ->where('badan_usaha', self::DEFAULT_MSI_FALLBACK)
            ->whereIn('kode_gudang', self::COMPLETE_SELULAR_WAREHOUSE_CODES)
            ->get(['id', 'csa_import_id', 'no_sj']);

        if ($fallbackRows->isNotEmpty()) {
            $fallbackIds = $fallbackRows->pluck('id')->all();
            $fallbackImportIds = $fallbackRows->pluck('csa_import_id')
                ->filter()
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->diff($handledImportIds)
                ->values()
                ->all();

            DB::table('csa_shipments')
                ->whereIn('id', $fallbackIds)
                ->update([
                    'badan_usaha' => $completeSelular->nama,
                    'badan_usaha_id' => $completeSelular->id,
                    'updated_at' => $now,
                ]);

            array_push($affectedNoSjs, ...$fallbackRows->pluck('no_sj')->all());

            // Perbaiki juga baris pendamping (mis. RF/REFUND) yang berasal dari upload CVCS yang sama
            if ($fallbackImportIds !== []) {
                $siblingNoSjs = DB::table('csa_shipments')
                    ->whereIn('csa_import_id', $fallbackImportIds)
                    ->where('source', CsaShipment::SOURCE_CSA)
                    ->where('badan_usaha', self::DEFAULT_MSI_FALLBACK)
                    ->pluck('no_sj')
                    ->all();

                if ($siblingNoSjs !== []) {
                    DB::table('csa_shipments')
                        ->whereIn('csa_import_id', $fallbackImportIds)
                        ->where('source', CsaShipment::SOURCE_CSA)
                        ->where('badan_usaha', self::DEFAULT_MSI_FALLBACK)
                        ->update([
                            'badan_usaha' => $completeSelular->nama,
                            'badan_usaha_id' => $completeSelular->id,
                            'updated_at' => $now,
                        ]);

                    array_push($affectedNoSjs, ...$siblingNoSjs);
                }
            }
        }

        $uniqueNoSjs = array_values(array_unique(array_filter(array_map(
            fn (mixed $noSj): string => trim((string) $noSj),
            $affectedNoSjs,
        ))));

        if ($uniqueNoSjs !== []) {
            app(TrackingOrderShipmentSyncService::class)->syncNoSj($uniqueNoSjs);
        }

        CsaShipment::flushLookupCache();
    }

    public function down(): void
    {
        // Perbaikan data tidak perlu dikembalikan ke badan usaha yang salah.
    }

    private function detectCompanyFromUploadedFile(string $rawPath, XlsxReader $reader, BadanUsahaResolver $resolver): ?BadanUsaha
    {
        if ($rawPath === '') {
            return null;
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
            return null;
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
                        return $resolved;
                    }
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
};
