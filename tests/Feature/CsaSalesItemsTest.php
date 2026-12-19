<?php

namespace Tests\Feature;

use App\Filament\Resources\CsaImports\Pages\ViewCsaImport;
use App\Filament\Resources\CsaImports\RelationManagers\ItemsRelationManager;
use App\Jobs\ProcessCsaImportJob;
use App\Models\BadanUsaha;
use App\Models\CsaImport;
use App\Models\CsaImportItem;
use App\Models\CsaShipment;
use App\Models\User;
use App\Models\WarehouseMapping;
use App\Services\CsaExcelParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class CsaSalesItemsTest extends TestCase
{
    use RefreshDatabase;

    private const CAMON_GREEN = 'TECNO - HP 4G - CAMON 50 - CN5 8/128 - N - NEBULA TITANIUM';

    public function test_sales_report_is_summarised_per_warehouse_per_item_and_colour(): void
    {
        $import = $this->runImport($this->salesReport([
            // Laporan berisi satu baris per unit/IMEI; retur (qty minus) mengurangi
            ['SJ-1', 'GMSMG', 'GUDANG MSIS SEMARANG', 'FG2-01', self::CAMON_GREEN, 'ANDROID', 'TECNO', 1, 3000000],
            ['SJ-1', 'GMSMG', 'GUDANG MSIS SEMARANG', 'FG2-01', self::CAMON_GREEN, 'ANDROID', 'TECNO', 1, 3000000],
            ['SJ-2', 'GMSMG', 'GUDANG MSIS SEMARANG', 'FG2-01', self::CAMON_GREEN, 'ANDROID', 'TECNO', 1, 3000000],
            ['SJ-2', 'GMSMG', 'GUDANG MSIS SEMARANG', 'FG2-01', self::CAMON_GREEN, 'ANDROID', 'TECNO', -1, -3000000],
            ['SJ-2', 'GMSMG', 'GUDANG MSIS SEMARANG', 'AC-01', 'TECNO - DATA CABLE - TCD-CC02 1M - N - WHITE', 'ACCESSORIES', 'ACC', 2, 50000],
            ['SJ-3', 'GMBDG', 'GUDANG MSIS BANDUNG', 'FG2-02', 'TECNO - HP 4G - CAMON 50 - CN5 8/128 - N - MOONSHADOW BLACK', 'ANDROID', 'TECNO', 1, 3000000],
            ['SJ-3', 'GMBDG', 'GUDANG MSIS BANDUNG', 'FG2-01', self::CAMON_GREEN, 'ANDROID', 'TECNO', 1, 3000000],
        ]));

        $this->assertSame('completed', $import->status, (string) $import->error_message);
        $this->assertSame(4, $import->items()->count());
        // Periode dari baris "Tanggal : 01/10/2026 sd 27/10/2026", dipakai Alokasi Stok untuk laku per hari
        $this->assertSame('2026-10-01', $import->period_start->format('Y-m-d'));
        $this->assertSame(27, $import->periodDays());

        $semarangGreen = $import->items()->where('kode_gudang', 'GMSMG')->where('kode_barang', 'FG2-01')->sole();
        $this->assertSame('GUDANG MSIS SEMARANG', $semarangGreen->nama_gudang);
        $this->assertSame('TECNO - HP 4G - CAMON 50 - CN5 8/128 - N', $semarangGreen->model);
        $this->assertSame('NEBULA TITANIUM', $semarangGreen->warna);
        // Yang tampil di tabel: nama pendek tanpa brand/jenis, gudang tanpa "GUDANG MSIS"
        $this->assertSame('CAMON 50 CN5 8/128', $semarangGreen->shortModel());
        $this->assertSame('SEMARANG', $semarangGreen->warehouseLabel());
        $this->assertSame('TECNO', $semarangGreen->brand);
        $this->assertTrue($semarangGreen->is_unit);
        $this->assertSame(2, $semarangGreen->qty);
        $this->assertEquals(6000000, (float) $semarangGreen->nominal);

        // Warna lain = barang lain; gudang lain = baris lain
        $this->assertSame('MOONSHADOW BLACK', $import->items()->where('kode_barang', 'FG2-02')->sole()->warna);
        $this->assertSame(1, $import->items()->where('kode_gudang', 'GMBDG')->where('kode_barang', 'FG2-01')->sole()->qty);

        // Nama aksesoris tidak selalu diakhiri warna, jadi tidak dipisah
        $cable = $import->items()->where('kode_barang', 'AC-01')->sole();
        $this->assertFalse($cable->is_unit);
        $this->assertNull($cable->warna);
        $this->assertSame('TECNO - DATA CABLE - TCD-CC02 1M - N - WHITE', $cable->model);
    }

    public function test_scheduled_export_without_gudang_and_family_columns_is_imported_by_warehouse_code(): void
    {
        WarehouseMapping::create(['csa_code' => 'WMONL', 'csa_name' => 'GUDANG ONLINE PIK', 'target_sheet' => 'JAKARTA PIK', 'is_active' => true]);

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('buku_penjualan_xschrun_').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);

        foreach (['[XSCHRUN] BACKUP', 'LAPORAN BUKU PENJUALAN LANGSUNG', 'PT Media Selular Indonesia', 'Jl. Tuparev', 'Tanggal : 01/11/2026 sd 30/11/2026', 'Gudang  : (semua)', 'KodeItem: (semua)'] as $line) {
            $writer->addRow(Row::fromValues([$line]));
        }

        // Tanpa "Gudang" dan "Family": kode gudang ada di "Kode" sebelum "Bank"
        $writer->addRow(Row::fromValues([
            'No', 'Tanggal', 'No Trans.', 'Nomor SJ', 'Faktur Pajak', 'Kode', 'Bank', 'NPPKP', 'Kode', 'Alias', 'Customer',
            'Nomor Resi', 'Ref.Note', 'Kode', 'Sales Person', 'Kode Barang', 'Nama Barang', 'Sort Code', 'Qty', 'Jumlah',
        ]));

        foreach ([['SJ-1', 'WMONL'], ['SJ-1', 'WMONL'], ['SJ-2', 'GXX']] as $index => [$sj, $kodeGudang]) {
            $writer->addRow(Row::fromValues([
                $index + 1, 46328, 'TR-'.$sj, $sj, '', $kodeGudang, '', 'NON PKP', '001.366', 'TOKO --', 'TOKO '.$sj,
                '', 'T-ONLINE', 'OL-1', 'SALES', 'FG2-01', self::CAMON_GREEN, 'ANDROID', 1, 3000000,
            ]));
        }

        $writer->close();

        $import = $this->runImport($path);

        $this->assertSame('completed', $import->status, (string) $import->error_message);
        $this->assertSame('2026-11-01', $import->period_start->format('Y-m-d'));

        $online = $import->shipments()->where('no_sj', 'SJ-1')->sole();
        $this->assertSame('WMONL', $online->kode_gudang);
        $this->assertSame('GUDANG ONLINE PIK', $online->nama_gudang);
        $this->assertSame('JAKARTA PIK', $online->target_sheet);
        $this->assertSame('TOKO SJ-1', $online->tujuan_dealer);
        $this->assertSame('TECNO', $online->brand);
        $this->assertSame(2, $online->qty_unit);

        // Kode gudang yang belum dikenal master tetap masuk, ke tab bernama kodenya
        $this->assertSame('GXX', $import->shipments()->where('no_sj', 'SJ-2')->sole()->target_sheet);

        $item = $import->items()->where('kode_gudang', 'WMONL')->sole();
        $this->assertSame('GUDANG ONLINE PIK', $item->nama_gudang);
        $this->assertSame('TECNO', $item->brand);
        $this->assertSame(2, $item->qty);
    }

    public function test_sales_report_with_tanggal_transaksi_kode_gudang_nama_customer_and_memo_header_is_imported(): void
    {
        $smi = BadanUsaha::firstOrCreate(['nama' => 'PT. SATU MEDIA INDONESIA'], ['is_active' => true]);
        $top = BadanUsaha::firstOrCreate(['nama' => 'CV. TOP SELULAR'], ['is_active' => true]);

        // G01 dipakai lintas badan usaha dengan nama berbeda; parser harus memprioritaskan histori badan usaha yang sama
        CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => 'OLD-SMI-G01',
            'badan_usaha' => 'PT SATU MEDIA INDONESIA',
            'badan_usaha_id' => $smi->id,
            'kode_gudang' => 'G01',
            'nama_gudang' => 'GD ORAIMO JAKARTA PIK',
            'target_sheet' => 'JAKARTA PIK',
            'qty_unit' => 1,
            'total_nominal_sj' => 100000,
        ]);
        CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => 'OLD-SMI-GTO',
            'badan_usaha' => 'PT SATU MEDIA INDONESIA',
            'badan_usaha_id' => $smi->id,
            'kode_gudang' => 'GTO',
            'nama_gudang' => 'GUDANG TECHNO ONLINE',
            'target_sheet' => 'JAKARTA PC',
            'qty_unit' => 1,
            'total_nominal_sj' => 100000,
        ]);
        CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => 'OLD-TOP-G01',
            'badan_usaha' => 'CV. TOP SELULAR',
            'badan_usaha_id' => $top->id,
            'kode_gudang' => 'G01',
            'nama_gudang' => 'GD UTAMA',
            'target_sheet' => 'G01',
            'qty_unit' => 1,
            'total_nominal_sj' => 100000,
        ]);

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('buku_penjualan_smi_').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Lap, Buku Penjualan');

        foreach ([
            '[XRJUAL03] JAKA',
            'LAPORAN BUKU PENJUALAN LANGSUNG, PENJUALAN (SJ)',
            'PT SATU MEDIA INDONESIA',
            'Jl. Petratean No. 11 Crb -',
            'Tanggal : 01/12/2026 sd 18/12/2026 (Tanggal Transaksi)',
            'Gudang  : (semua)',
            'KodeItem: 12010090 sd ZR06',
        ] as $line) {
            $writer->addRow(Row::fromValues([$line]));
        }

        $writer->addRow(Row::fromValues([
            'No', 'Tanggal Transaksi', 'Jt.Tempo', 'No Trans.', 'Nomor SJ', 'Kode Gudang', 'Kode Customer', 'Alias',
            'Nama Customer', 'PrceCode', 'Ref.Note', 'Kode Sales', 'Sales Person', 'Memo Header', 'Kode Barang',
            'Nama Barang', 'Kode SKU', 'Family Code', 'Qty', 'IMEI', 'Harga Satuan', 'Hrg Satuan (+PPN)',
            'OMZET DPP+PPN', 'Jumlah',
        ]));

        $writer->addRow(Row::fromValues([
            1, 46357, 46371, '2612009110', '2612000001', 'GTO', 'OT102', 'TIKTOK ORAIMO',
            'TIKTOK ORAIMO', 'O1', 'ORAIMO - DP PRIMA CENTER', 'ONLINE', 'ONLINE',
            'Forstok Order: 165178380;Shipping :;shipping_provider : J&T Express;tracking_number   : JY2445942853;',
            '52100043', 'SMART WATCH ORAIMO OSW-804', 'OSW-804', 'ORAIMO', 1, '-', 178288.29, 197900, 197900, 178288.29,
        ]));
        $writer->addRow(Row::fromValues([
            2, 46358, 46372, '2612009111', '2612000002', 'G01', 'C001', 'DEALER A',
            'TOKO DEALER A', 'O1', 'ORAIMO - DP JAKARTA PIK', 'S01', 'SALES A',
            '21 EXPRESS;RESI 100239850084;',
            '52100044', 'CHARGER ORAIMO', 'OCW-1', 'ORAIMO', 2, '-', 50000, 55500, 111000, 100000,
        ]));
        $writer->close();

        $import = $this->runImport($path);

        $this->assertSame('completed', $import->status, (string) $import->error_message);
        $this->assertSame('2026-12-01', $import->period_start->format('Y-m-d'));
        $this->assertSame('2026-12-18', $import->period_end->format('Y-m-d'));

        $online = $import->shipments()->where('no_sj', '2612000001')->sole();
        $this->assertSame('PT. SATU MEDIA INDONESIA', $online->badan_usaha);
        $this->assertSame('2026-12-01', $online->tanggal_kirim->format('Y-m-d'));
        $this->assertSame('GTO', $online->kode_gudang);
        $this->assertSame('GUDANG TECHNO ONLINE', $online->nama_gudang);
        $this->assertSame('JAKARTA PC', $online->target_sheet);
        $this->assertSame('TIKTOK ORAIMO', $online->tujuan_dealer);
        $this->assertSame('ORAIMO', $online->brand);
        $this->assertSame('J&T Express', $online->nama_ekspedisi);
        $this->assertSame('JY2445942853', $online->no_resi_awb);

        $pik = $import->shipments()->where('no_sj', '2612000002')->sole();
        $this->assertSame('G01', $pik->kode_gudang);
        $this->assertSame('GD ORAIMO JAKARTA PIK', $pik->nama_gudang);
        $this->assertSame('JAKARTA PIK', $pik->target_sheet);
        $this->assertSame('TOKO DEALER A', $pik->tujuan_dealer);
        $this->assertSame('21 EXPRES', $pik->nama_ekspedisi);
        $this->assertSame('100239850084', $pik->no_resi_awb);
    }

    public function test_processing_the_same_upload_again_replaces_its_item_summary(): void
    {
        $import = $this->runImport($this->salesReport([
            ['SJ-1', 'GMSMG', 'GUDANG MSIS SEMARANG', 'FG2-01', self::CAMON_GREEN, 'ANDROID', 'TECNO', 1, 3000000],
        ]));

        (new ProcessCsaImportJob($import))->handle(app(CsaExcelParserService::class));

        $this->assertSame(1, $import->items()->count());
        $this->assertSame(1, $import->items()->sole()->qty);
    }

    public function test_upload_page_shows_all_items_by_default_and_filters_by_jenis(): void
    {
        $import = $this->runImport($this->salesReport([
            ['SJ-1', 'GMSMG', 'GUDANG MSIS SEMARANG', 'FG2-01', self::CAMON_GREEN, 'ANDROID', 'TECNO', 1, 3000000],
            ['SJ-1', 'GMSMG', 'GUDANG MSIS SEMARANG', 'AC-01', 'TECNO - DATA CABLE - TCD-CC02 1M - N - WHITE', 'ACCESSORIES', 'ACC', 2, 50000],
            ['SJ-2', 'GMBDG', 'GUDANG MSIS BANDUNG', 'FG2-01', self::CAMON_GREEN, 'ANDROID', 'TECNO', 5, 15000000],
        ]));
        $bandungUnit = CsaImportItem::where('kode_gudang', 'GMBDG')->where('kode_barang', 'FG2-01')->sole();
        $unit = CsaImportItem::where('kode_gudang', 'GMSMG')->where('kode_barang', 'FG2-01')->sole();
        $cable = CsaImportItem::where('kode_barang', 'AC-01')->sole();

        $this->actingAs(User::factory()->create());

        $component = Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $import, 'pageClass' => ViewCsaImport::class])
            ->assertCanSeeTableRecords([$bandungUnit, $unit, $cable])
            ->assertSee(['SEMARANG', 'TECNO CAMON 50 CN5 8/128', 'NEBULA TITANIUM'])
            // Total tiap gudang di judul grupnya mencakup semua barang saat belum difilter
            ->assertSee(['GMBDG · 5 unit · Rp 15 jt', 'GMSMG · 3 unit · Rp 3 jt']);

        // Gudang yang paling banyak terjual tampil paling atas
        $this->assertSame(['GMBDG', 'GMSMG'], $component->instance()->getTableRecords()->pluck('kode_gudang')->unique()->values()->all());

        $component->filterTable('is_unit', true)
            ->assertCanSeeTableRecords([$bandungUnit, $unit])
            ->assertCanNotSeeTableRecords([$cable])
            ->assertSee('GMSMG · 1 unit · Rp 3 jt');

        $component->filterTable('is_unit', false)
            ->assertCanSeeTableRecords([$cable])
            ->assertCanNotSeeTableRecords([$bandungUnit, $unit]);
    }

    public function test_item_tab_is_hidden_for_transfer_order_uploads(): void
    {
        $transfer = CsaImport::create(['file_name' => 'to.xlsx', 'file_path' => '/tmp/to.xlsx', 'report_type' => CsaImport::REPORT_TRANSFER, 'status' => 'completed']);
        $sales = CsaImport::create(['file_name' => 'jual.xlsx', 'file_path' => '/tmp/jual.xlsx', 'report_type' => CsaImport::REPORT_SALES, 'status' => 'completed']);

        $this->assertFalse(ItemsRelationManager::canViewForRecord($transfer, ViewCsaImport::class));
        $this->assertTrue(ItemsRelationManager::canViewForRecord($sales, ViewCsaImport::class));
    }

    private function runImport(string $file): CsaImport
    {
        $import = CsaImport::create([
            'file_name' => 'laporan buku penjualan.xlsx',
            'file_path' => $file,
            'status' => 'pending',
            'total_raw_rows' => 0,
            'total_shipments' => 0,
            'total_synced' => 0,
        ]);

        (new ProcessCsaImportJob($import))->handle(app(CsaExcelParserService::class));

        return $import->refresh();
    }

    /**
     * File .xlsx berformat laporan [XRJUAL03] (header di baris 8) dengan kolom yang dibaca aplikasi.
     * Tiap baris: [No SJ, kode gudang, gudang, kode barang, nama barang, sort code, family, qty, jumlah].
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: int, 8: int}>  $rows
     */
    private function salesReport(array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('buku_penjualan_').'.xlsx';

        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Lap, Buku Penjualan');

        foreach (['[XRJUAL03] BAGUS3', 'LAPORAN BUKU PENJUALAN LENGKAP', 'PT Media Selular Indonesia', 'Jl. Tuparev Kertawinangun', 'Tanggal : 01/10/2026 sd 27/10/2026', 'Gudang  : (semua)', 'KodeItem: (semua)'] as $line) {
            $writer->addRow(Row::fromValues([$line]));
        }

        $writer->addRow(Row::fromValues([
            'No', 'Tanggal', 'No Trans.', 'Nomor SO', 'No Faktur', 'Nomor SJ', 'Kode', 'Gudang', 'Customer', 'Nomor Resi',
            'Ref.Note', 'Kode Barang', 'Nama Barang', 'Sort Code', 'Family', 'Qty', 'Jumlah',
        ]));

        foreach ($rows as $index => [$sj, $kodeGudang, $gudang, $kodeBarang, $namaBarang, $sortCode, $family, $qty, $amount]) {
            $writer->addRow(Row::fromValues([
                $index + 1, 46311, 'TR-'.$sj, '', '', $sj, $kodeGudang, $gudang, 'TOKO '.$sj, '',
                'T-SEMARANG', $kodeBarang, $namaBarang, $sortCode, $family, $qty, $amount,
            ]));
        }

        $writer->close();

        return $path;
    }
}
