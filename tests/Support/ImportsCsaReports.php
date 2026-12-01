<?php

namespace Tests\Support;

use App\Jobs\ProcessCsaImportJob;
use App\Models\CsaImport;
use App\Services\CsaExcelParserService;
use Mockery\MockInterface;

/**
 * Menjalankan upload laporan CSA di tes tanpa file Excel: pembaca Excel dipalsukan dan mengembalikan
 * baris yang diberikan, sedangkan job upload dan semua yang dipanggilnya tetap asli.
 */
trait ImportsCsaReports
{
    /**
     * @param  list<array<string, mixed>>  $rows  kolom yang ditentukan tes per baris; sisanya memakai nilai bawaan
     */
    protected function importCsaReport(array $rows): void
    {
        $shipments = array_map(fn (array $row): array => [...$this->csaReportRowDefaults(), ...$row], $rows);

        $this->mock(CsaExcelParserService::class, function (MockInterface $mock) use ($shipments): void {
            $mock->shouldReceive('parseAndAggregate')->once()->andReturn([
                'report_type' => CsaImport::REPORT_SALES,
                'period' => ['2026-11-20', '2026-11-20'],
                'total_raw_rows' => count($shipments),
                'total_shipments' => count($shipments),
                'by_sheet' => [],
                'items' => [],
                'shipments' => $shipments,
            ]);
        });

        $import = CsaImport::create([
            'file_name' => 'csa.xlsx',
            'file_path' => 'csa-imports/csa.xlsx',
            'status' => 'pending',
        ]);

        (new ProcessCsaImportJob($import))->handle(app(CsaExcelParserService::class));
    }

    /**
     * @return array<string, mixed>
     */
    private function csaReportRowDefaults(): array
    {
        return [
            'no_sj' => null,
            'no_trans' => null,
            'no_so' => null,
            'tanggal_order' => '2026-11-20',
            'tanggal_kirim' => '2026-11-20',
            'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA',
            'kode_gudang' => 'GMBDG',
            'nama_gudang' => 'GUDANG MSIS BANDUNG',
            'target_sheet' => 'BANDUNG',
            'tujuan_dealer' => null,
            'alamat_kirim' => null,
            'nama_kota' => null,
            'brand' => null,
            'reff_note' => null,
            'total_nominal_sj' => 0,
            'qty_unit' => 0,
            'qty_koli' => 0,
            'berat' => 0,
            'ketentuan_biaya_kirim' => null,
            'nama_ekspedisi' => null,
            'no_resi_awb' => null,
            'biaya_kirim' => null,
            'status_pembayaran' => null,
            'status_pengiriman' => null,
            'tanggal_diterima' => null,
            'ket_isi_unit' => null,
        ];
    }
}
