<?php

namespace App\Jobs;

use App\Models\CsaImport;
use App\Models\CsaShipment;
use App\Services\BadanUsahaResolver;
use App\Services\CsaExcelParserService;
use App\Services\NotaOcr\NotaOcrSettings;
use App\Services\TrackingOrderNotaVerificationService;
use App\Services\TrackingOrderShipmentSyncService;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessCsaImportJob implements ShouldQueue
{
    use Queueable;

    /**
     * Timeout for parsing large Excel files (10 minutes).
     */
    public int $timeout = 600;

    /**
     * Tidak diulang otomatis; kegagalan ditandai di status import. Memproses ulang tetap aman karena
     * SJ yang sudah ada diperbarui, bukan disisipkan lagi.
     */
    public int $tries = 1;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public CsaImport $csaImport,
        public bool $autoSyncToSheet = false
    ) {}

    /**
     * Execute the job.
     */
    public function handle(CsaExcelParserService $parser): void
    {
        $this->ensureMemoryLimit();

        $this->csaImport->update([
            'status' => 'processing',
            'error_message' => null,
        ]);

        try {
            $filePath = $this->csaImport->file_path;
            if (! file_exists($filePath)) {
                $filePath = storage_path('app/'.$this->csaImport->file_path);
            }

            $result = $parser->parseAndAggregate($filePath);
            $reportType = $result['report_type'] ?? CsaImport::REPORT_SALES;

            $this->csaImport->update([
                'report_type' => $reportType,
                'period_start' => $result['period'][0] ?? null,
                'period_end' => $result['period'][1] ?? null,
                'total_raw_rows' => $result['total_raw_rows'],
                'total_shipments' => $result['total_shipments'],
                'summary_by_sheet' => $result['by_sheet'],
            ]);

            [$totalNew, $totalUpdated, $totalSkipped] = CsaShipment::bulkWrite(
                fn (): array => $reportType === CsaImport::REPORT_TRANSFER
                    ? $this->saveTransferOrders($result['shipments'])
                    : $this->saveShipments($result['shipments'])
            );

            $this->saveItems($result['items'] ?? []);

            $this->csaImport->update([
                'status' => 'completed',
                'total_new' => $totalNew,
                'total_updated' => $totalUpdated,
                'total_skipped' => $totalSkipped,
                'total_synced' => $this->csaImport->shipments()->where('is_synced', true)->count(),
            ]);

            // Sinkron ke Google Sheet selalu berjalan di antrean (bisa lebih dari 1 jam untuk laporan sebulan)
            if ($this->autoSyncToSheet) {
                SyncToGoogleSheetJob::dispatch($this->csaImport);
            }
        } catch (Exception $e) {
            Log::error('Error processing CSA import: '.$e->getMessage(), [
                'import_id' => $this->csaImport->id,
                'trace' => $e->getTraceAsString(),
            ]);

            $this->csaImport->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Simpan SJ hasil ekstraksi ke Data Pengiriman. SJ yang sudah ada dari upload sebelumnya diperbarui
     * data CSA-nya tanpa menimpa isian admin, sehingga upload ulang tidak membuat data dobel.
     * Baris laporan tetap disimpan saat pengirimannya sudah ada di spreadsheet. Penanda sinkron hanya
     * mencegah pengiriman ulang ke Google Sheet.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{0: int, 1: int, 2: int} [SJ baru, SJ upload lama yang diperbarui, SJ dilewati]
     */
    protected function saveShipments(array $items): array
    {
        $totalNew = 0;
        $totalUpdated = 0;
        $syncService = app(TrackingOrderShipmentSyncService::class);

        foreach (array_chunk($items, 500) as $chunk) {
            $sjNumbers = array_column($chunk, 'no_sj');

            $existing = collect();
            $suratJalanRows = collect();

            CsaShipment::query()
                ->whereIn('source', [CsaShipment::SOURCE_CSA, CsaShipment::SOURCE_SURAT_JALAN])
                ->whereIn('no_sj', $sjNumbers)
                ->get()
                ->each(function (CsaShipment $shipment) use ($existing, $suratJalanRows): void {
                    if ($shipment->source === CsaShipment::SOURCE_CSA) {
                        $existing->put($this->matchKey($shipment->no_sj, $shipment->badan_usaha), $shipment);
                    } else {
                        $suratJalanRows->put(trim((string) $shipment->no_sj), $shipment);
                    }
                });

            $spreadsheetRows = CsaShipment::query()
                ->where('source', CsaShipment::SOURCE_SPREADSHEET)
                ->whereIn('no_sj', $sjNumbers)
                ->get(['source', 'no_sj', 'target_sheet', 'badan_usaha_id', 'tujuan_dealer', 'tanggal_kirim', 'total_nominal_sj'])
                ->groupBy('no_sj');

            $records = [];
            $now = now();

            foreach ($chunk as $item) {
                $sale = new CsaShipment([...$item, 'source' => CsaShipment::SOURCE_CSA]);
                $sale->badan_usaha_id = app(BadanUsahaResolver::class)->resolveId($item['badan_usaha']);
                $alreadyInSheet = $spreadsheetRows->get($item['no_sj'], collect())
                    ->contains(fn (CsaShipment $sheet): bool => TrackingOrderShipmentSyncService::isSpreadsheetCopy($sale, $sheet));
                $shipment = $existing->get($this->matchKey($item['no_sj'], $item['badan_usaha']));

                if ($shipment) {
                    $this->refreshFromCsa($shipment, $item, $alreadyInSheet);
                    $totalUpdated++;

                    continue;
                }

                // Legacy: baris source surat_jalan tidak dibuat lagi, tapi yang lama dipromosikan ke CSA tanpa dobel
                // baris, kecuali badan usahanya jelas berbeda dengan baris laporan ini
                $fromSuratJalan = $suratJalanRows->get(trim((string) $item['no_sj']));

                if ($fromSuratJalan instanceof CsaShipment
                    && ($fromSuratJalan->badan_usaha_id === null || $fromSuratJalan->badan_usaha_id === $sale->badan_usaha_id)
                    && ! collect(['nama_ekspedisi', 'alamat_kirim', 'nama_kota', 'tanggal_diterima', 'status_pengiriman'])
                        ->contains(fn (string $field): bool => filled($fromSuratJalan->{$field}))) {
                    $suratJalanRows->forget(trim((string) $item['no_sj']));
                    $fromSuratJalan->source = CsaShipment::SOURCE_CSA;
                    $fromSuratJalan->badan_usaha = $item['badan_usaha'];
                    $this->refreshFromCsa($fromSuratJalan, $item, $alreadyInSheet);
                    $totalUpdated++;

                    continue;
                }

                $totalNew++;
                $records[] = [
                    ...$this->newRecord($item, CsaShipment::SOURCE_CSA, $now),
                    'already_in_sheet' => $alreadyInSheet,
                    'is_synced' => $alreadyInSheet,
                    'synced_at' => $alreadyInSheet ? $now : null,
                ];
            }

            if ($records !== []) {
                DB::table('csa_shipments')->insert($records);
            }

            $syncService->syncNoSj($sjNumbers);
        }

        $this->reevaluateFlaggedTrackingOrders();

        return [$totalNew, $totalUpdated, 0];
    }

    /**
     * Simpan TO dari laporan realisasi TO. Nomor ISSUE unik per badan usaha, jadi TO yang sudah ada di Data Pengiriman
     * untuk badan usaha yang sama (hasil import spreadsheet, input manual, atau upload TO sebelumnya) tidak ditambah
     * lagi. TO dari upload sebelumnya diperbarui seperti SJ CSA; di baris lain hanya tanggal diterima yang diisi dari
     * laporan, itu pun kalau masih kosong.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{0: int, 1: int, 2: int} [TO baru, TO yang diperbarui, TO yang sudah ada]
     */
    protected function saveTransferOrders(array $items): array
    {
        $totalNew = 0;
        $totalUpdated = 0;
        $totalSkipped = 0;

        foreach (array_chunk($items, 500) as $chunk) {
            $existing = CsaShipment::query()
                ->whereIn('no_sj', array_column($chunk, 'no_sj'))
                ->get()
                ->groupBy(fn (CsaShipment $shipment): string => $this->matchKey($shipment->no_sj, $shipment->badan_usaha));

            $records = [];
            $now = now();

            foreach ($chunk as $item) {
                $rows = $existing->get($this->matchKey($item['no_sj'], $item['badan_usaha']));

                if ($rows === null) {
                    $totalNew++;
                    $records[] = $this->newRecord($item, CsaShipment::SOURCE_TO, $now);

                    continue;
                }

                $ownRow = $rows->firstWhere('source', CsaShipment::SOURCE_TO);

                if ($ownRow) {
                    $this->refreshFromCsa($ownRow, $item);
                    $totalUpdated++;

                    continue;
                }

                $receivedFilled = $item['tanggal_diterima'] !== null
                    ? $rows->whereNull('tanggal_diterima')
                        ->each(function (CsaShipment $shipment) use ($item): void {
                            $shipment->update(['tanggal_diterima' => $item['tanggal_diterima']]);
                        })
                        ->count()
                    : 0;

                $receivedFilled > 0 ? $totalUpdated++ : $totalSkipped++;
            }

            if ($records !== []) {
                DB::table('csa_shipments')->insert($records);
            }
        }

        return [$totalNew, $totalUpdated, $totalSkipped];
    }

    /**
     * Ringkasan penjualan per gudang per barang milik upload ini; proses ulang menggantinya, bukan menambah.
     *
     * @param  list<array<string, mixed>>  $items
     */
    protected function saveItems(array $items): void
    {
        $this->csaImport->items()->delete();

        foreach (array_chunk($items, 500) as $chunk) {
            DB::table('csa_import_items')->insert(array_map(
                fn (array $item): array => ['csa_import_id' => $this->csaImport->id] + $item,
                $chunk,
            ));
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function newRecord(array $item, string $source, mixed $now): array
    {
        return [
            'csa_import_id' => $this->csaImport->id,
            'source' => $source,
            'no_sj' => $item['no_sj'],
            'no_trans' => $item['no_trans'],
            'no_so' => $item['no_so'],
            'tanggal_order' => $item['tanggal_order'],
            'tanggal_kirim' => $item['tanggal_kirim'],
            'tanggal_diterima' => $item['tanggal_diterima'] ?? null,
            'badan_usaha' => $item['badan_usaha'],
            'badan_usaha_id' => app(BadanUsahaResolver::class)->resolveId($item['badan_usaha']),
            'kode_gudang' => $item['kode_gudang'],
            'nama_gudang' => $item['nama_gudang'],
            'target_sheet' => $item['target_sheet'],
            'tujuan_dealer' => $item['tujuan_dealer'],
            'alamat_kirim' => $item['alamat_kirim'],
            'nama_kota' => $item['nama_kota'],
            'brand' => $item['brand'],
            'reff_note' => $item['reff_note'],
            'total_nominal_sj' => $item['total_nominal_sj'],
            'qty_unit' => $item['qty_unit'],
            'qty_koli' => $item['qty_koli'],
            'berat' => $item['berat'],
            'ketentuan_biaya_kirim' => $item['ketentuan_biaya_kirim'],
            'nama_ekspedisi' => $item['nama_ekspedisi'],
            'no_resi_awb' => $item['no_resi_awb'],
            'biaya_kirim' => $item['biaya_kirim'],
            'status_pembayaran' => $item['status_pembayaran'],
            'status_pengiriman' => $item['status_pengiriman'],
            'ket_isi_unit' => $item['ket_isi_unit'],
            'is_synced' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Perbarui SJ yang sudah ada dengan data laporan CSA terbaru. Isian admin (ekspedisi, resi, status,
     * tanggal diterima, dll.) tidak pernah ditimpa; hanya diisi dari laporan kalau masih kosong.
     *
     * @param  array<string, mixed>  $item
     */
    protected function refreshFromCsa(CsaShipment $shipment, array $item, ?bool $alreadyInSheet = null): void
    {
        $shipment->csa_import_id = $this->csaImport->id;
        $reportFields = [];

        foreach (CsaShipment::CSA_FIELDS as $field) {
            $value = $item[$field] ?? null;
            if (blank($value) && $shipment->hasSjFilledValue($field)) {
                continue;
            }

            // Khusus Realisasi TO CS ONLINE: nominal yang diisi manual tidak ditimpa balik jadi 0 saat upload ulang tanpa kolom Jumlah
            if ($field === 'total_nominal_sj'
                && $shipment->canEditReportNominal()
                && (float) $value === 0.0
                && (float) $shipment->total_nominal_sj > 0.0) {
                continue;
            }

            $shipment->{$field} = $value;
            $reportFields[] = $field;
        }

        foreach (CsaShipment::FILL_IF_EMPTY_FIELDS as $field) {
            $current = $shipment->{$field};
            $isEmpty = blank($current) || (in_array($field, ['qty_koli', 'berat'], true) && (float) $current === 0.0);

            if (filled($item[$field] ?? null) && ($isEmpty || $shipment->hasSjFilledValue($field))) {
                $shipment->{$field} = $item[$field];
                $reportFields[] = $field;
            }
        }

        $shipment->releaseSjFilledValues($reportFields);

        if ($alreadyInSheet && ! $shipment->is_synced) {
            $shipment->fill(['already_in_sheet' => true, 'is_synced' => true, 'synced_at' => now(), 'sync_error' => null]);
        } elseif ($alreadyInSheet === false && $shipment->already_in_sheet && $shipment->isDirty(['target_sheet', 'total_nominal_sj'])) {
            $shipment->fill(['already_in_sheet' => false, 'is_synced' => false, 'synced_at' => null, 'sync_error' => null]);
        }

        $shipment->save();
    }

    /**
     * Data pengiriman baru masuk: surat jalan yang ditandai AI "Perlu dicek" dinilai ulang dari bacaan foto yang
     * sudah tersimpan (tanpa memanggil AI). Gagal di sini tidak boleh menggagalkan import.
     */
    protected function reevaluateFlaggedTrackingOrders(): void
    {
        if (! app(NotaOcrSettings::class)->isEnabled()) {
            return;
        }

        try {
            app(TrackingOrderNotaVerificationService::class)->reevaluatePending();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Kunci baris CSA: No SJ + badan usaha master, supaya "CV. TOP SELULAR" dan "CV TOP SELLULAR" untuk SJ yang
     * sama tidak jadi dua baris. Ejaan yang belum dikenal master tetap dibandingkan sebagai teks.
     */
    protected function matchKey(?string $noSj, ?string $badanUsaha): string
    {
        $resolver = app(BadanUsahaResolver::class);
        $bu = $resolver->resolveId($badanUsaha);

        return trim((string) $noSj).'|'.($bu !== null ? '#'.$bu : BadanUsahaResolver::compact($badanUsaha));
    }

    /**
     * Dipanggil worker jika job mati di luar try/catch (timeout, kehabisan memori),
     * supaya status import tidak tertahan di "Sedang Diproses".
     */
    public function failed(?Throwable $exception): void
    {
        $this->csaImport->update([
            'status' => 'failed',
            'error_message' => 'Proses ekstraksi terhenti: '.($exception?->getMessage() ?: 'job antrean gagal'),
        ]);
    }

    /**
     * Laporan sebulan (±17 MB) butuh ±250 MB saat diekstrak, sedangkan memory_limit
     * PHP CLI di server sering hanya 128 MB.
     */
    protected function ensureMemoryLimit(): void
    {
        $limit = (string) ini_get('memory_limit');

        if ($limit === '-1') {
            return;
        }

        $bytes = (int) $limit * match (strtoupper(substr($limit, -1))) {
            'G' => 1024 ** 3,
            'M' => 1024 ** 2,
            'K' => 1024,
            default => 1,
        };

        if ($bytes < 1024 ** 3) {
            ini_set('memory_limit', '1024M');
        }
    }
}
