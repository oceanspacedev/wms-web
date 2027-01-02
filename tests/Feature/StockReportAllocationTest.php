<?php

namespace Tests\Feature;

use App\Filament\Resources\StockAllocations\Pages\ViewStockAllocation;
use App\Filament\Resources\StockAllocations\RelationManagers\TransfersRelationManager;
use App\Models\BadanUsaha;
use App\Models\CsaImport;
use App\Models\CsaImportItem;
use App\Models\CsaShipment;
use App\Models\StockAllocation;
use App\Models\StockAllocationTransfer;
use App\Models\User;
use App\Models\WarehouseMapping;
use App\Services\StockAllocationService;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StockReportAllocationTest extends TestCase
{
    use RefreshDatabase;

    private const CAMON = 'TECNO - HP 4G - CAMON 50 - CN5 8/128 - N - NEBULA TITANIUM';

    private const SPARK = 'TECNO - HP 4G - SPARK 50 KN4n 6/128 - INK BLACK';

    private const POVA = 'TECNO - HP 4G - POVA 7 LH7n 8/256 - GEEK BLACK';

    private const MEGAPAD = 'TECNO - HP 4G - MEGAPAD SE - T1102 4/128 - N - MOONDUST GREY';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['GMJKT' => 'PUSAT', 'GMBDG' => 'JAWA BARAT', 'GMCRB' => 'JAWA BARAT', 'GMSMG' => 'JAWA TENGAH', 'GBO' => null] as $code => $region) {
            WarehouseMapping::create(['csa_code' => $code, 'csa_name' => 'GUDANG '.$code, 'target_sheet' => $code, 'region' => $region, 'is_active' => true]);
        }
    }

    public function test_stock_report_and_uploaded_sales_become_transfers_within_region_and_from_the_hub(): void
    {
        $sales = $this->salesUpload([
            // Penjualan 30 hari (1–30 Oktober)
            ['GMBDG', 'FG-1', self::CAMON, 300],
            ['GMCRB', 'FG-1', self::CAMON, 30],
            ['GMJKT', 'FG-1', self::CAMON, 300],
            ['GMSMG', 'FG-1', self::CAMON, 60],
            ['GMCRB', 'FG-2', self::SPARK, 30],
            ['GMJKT', 'FG-3', self::POVA, 30],
            ['GMCRB', 'FG-4', self::MEGAPAD, 90],
            ['GMBDG', 'FG-4', self::MEGAPAD, 300],
            ['GBO', 'FG-1', self::CAMON, 500],
        ]);

        $allocation = $this->allocate([
            ['GMBDG', 'FG-1', self::CAMON, 'ANDROID', 10],
            ['#HPMBDG', 'FG-1', self::CAMON, 'ANDROID', 50],
            ['GMCRB', 'FG-1', self::CAMON, 'ANDROID', 100],
            ['GMJKT', 'FG-1', self::CAMON, 'ANDROID', 1000],
            ['GMCRB', 'FG-3', self::POVA, 'ANDROID', 100],
            ['GMCRB', 'FG-4', self::MEGAPAD, 'ANDROID', 100],
            ['#HPMCRB', 'FG-4', self::MEGAPAD, 'ANDROID', 600],
            // Tidak ikut: aksesoris, gudang tanpa region, saldo minus
            ['GMBDG', 'AC-1', 'TECNO - DATA CABLE - TCD-CC02 1M - N - WHITE', 'ACCESSORIES', 40],
            ['AKTIVA', 'FG-1', self::CAMON, 'ANDROID', 5],
            ['GBO', 'FG-1', self::CAMON, 'ANDROID', 3],
            ['GMSMG', 'FG-2', self::SPARK, 'ANDROID', -2],
        ]);

        $this->assertSame('2026-10-27', $allocation->stock_date->format('Y-m-d'));
        $this->assertSame($sales->id, $allocation->sales_import_id);
        $this->assertSame('2026-10-01', $allocation->sales_start->format('Y-m-d'));
        $this->assertTrue($allocation->usesStockReport());

        $bandung = $allocation->lines()->where('warehouse', 'GMBDG')->where('sku', 'FG-1')->sole();
        $this->assertSame('JAWA BARAT', $bandung->region);
        $this->assertSame('TECNO CAMON 50 CN5 8/128 · NEBULA TITANIUM', $bandung->product_name);
        $this->assertSame(10, $bandung->stock);
        // Gudang transit #HPMBDG = barang di jalan ke GMBDG
        $this->assertSame(50, $bandung->incoming);
        $this->assertSame(30, $bandung->sales_days);
        $this->assertSame(240, $bandung->need_qty);
        $this->assertFalse($allocation->lines()->whereIn('warehouse', ['AKTIVA', 'GBO', '#HPMBDG'])->exists());
        $this->assertFalse($allocation->lines()->where('sku', 'AC-1')->exists());

        // Semarang hanya bisa dari pusat; Bandung dari Cirebon (satu region) dulu, sisanya dari pusat
        $this->assertSame(60, $this->transfer($allocation, 'GMJKT', 'GMSMG', 'FG-1')->qty);
        $this->assertSame(70, $this->transfer($allocation, 'GMCRB', 'GMBDG', 'FG-1')->qty);
        $this->assertSame(170, $this->transfer($allocation, 'GMJKT', 'GMBDG', 'FG-1')->qty);

        // Laku tapi stok habis di mana-mana: kritis, jadi PO
        $soldOut = $allocation->lines()->where('warehouse', 'GMCRB')->where('sku', 'FG-2')->sole();
        $this->assertSame('critical', $soldOut->status);
        $this->assertSame(30, $soldOut->po_qty);

        // Pusat yang kekurangan menerima dari depo region mana pun (Cirebon tidak laku POVA 7)
        $this->assertSame(30, $this->transfer($allocation, 'GMCRB', 'GMJKT', 'FG-3')->qty);
        $this->assertSame(0, $allocation->lines()->where('warehouse', 'GMJKT')->where('sku', 'FG-3')->sole()->po_qty);

        // Gudang pengirim menyisakan stok fisik 30 hari; incoming-nya tidak dipakai untuk mengirim lebih banyak
        $this->assertSame(10, $this->transfer($allocation, 'GMCRB', 'GMBDG', 'FG-4')->qty);
    }

    public function test_detail_page_explains_the_sources_and_each_transfer(): void
    {
        $this->salesUpload([['GMBDG', 'FG-1', self::CAMON, 300], ['GMCRB', 'FG-1', self::CAMON, 30]]);
        $allocation = $this->allocate([
            ['GMBDG', 'FG-1', self::CAMON, 'ANDROID', 10],
            ['GMCRB', 'FG-1', self::CAMON, 'ANDROID', 100],
        ]);
        $transfer = $this->transfer($allocation, 'GMCRB', 'GMBDG', 'FG-1');
        $this->actingAsAdmin();

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertSee(['stok 27/10/2026', 'laku 01/10–30/10/2026 (30 hari)'])
            ->mountAction('howItWorks')
            ->assertMountedActionModalSee(['Laku per hari', 'gudang transit', 'PUSAT']);

        $component = Livewire::test(TransfersRelationManager::class, ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class]);

        $component
            ->mountAction(TestAction::make('explain')->table($transfer))
            ->assertMountedActionModalSee(['Penjualan CSA (30 hari)', '300 unit', '10 / hari', 'Stok per 27/10/2026']);

        $this->assertSame(
            'GMBDG: stok 10 ÷ laku 10/hari = cukup 1 hari. Target buffer 30 hari butuh 300 unit → kurang 290 unit. GMCRB: stok 100 ÷ laku 1/hari = cukup 100 hari. Target buffer 30 hari butuh 30 unit → lebih 70 unit aman dikirim.',
            $component->instance()->reason($transfer),
        );
    }

    public function test_stock_report_needs_an_uploaded_sales_report_and_warehouse_regions(): void
    {
        try {
            $this->allocate([['GMBDG', 'FG-1', self::CAMON, 'ANDROID', 10]]);
            $this->fail('Tanpa laporan penjualan seharusnya ditolak');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Laporan Penjualan CSA', $exception->getMessage());
        }

        $this->salesUpload([['GMBDG', 'FG-1', self::CAMON, 300]]);
        WarehouseMapping::query()->update(['region' => null]);

        $this->expectExceptionMessage('Pemetaan Gudang');
        $this->allocate([['GMBDG', 'FG-1', self::CAMON, 'ANDROID', 10]]);
    }

    public function test_stock_report_prefers_sales_import_for_the_selected_badan_usaha(): void
    {
        $msi = BadanUsaha::firstOrCreate(['nama' => 'PT. MEDIA SELULAR INDONESIA'], ['is_active' => true]);
        $top = BadanUsaha::firstOrCreate(['nama' => 'CV. TOP SELULAR'], ['is_active' => true]);

        $msiSales = $this->salesUpload([['GMBDG', 'FG-1', self::CAMON, 300]]);
        CsaShipment::create([
            'csa_import_id' => $msiSales->id,
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => 'SJ-MSI-1',
            'badan_usaha' => $msi->nama,
            'badan_usaha_id' => $msi->id,
            'kode_gudang' => 'GMBDG',
            'target_sheet' => 'BANDUNG',
            'qty_unit' => 300,
            'total_nominal_sj' => 300000000,
        ]);

        // Laporan CV. TOP SELULAR diupload belakangan (id lebih baru)
        $topSales = $this->salesUpload([['GMBDG', 'FG-1', self::CAMON, 60]]);
        CsaShipment::create([
            'csa_import_id' => $topSales->id,
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => 'SJ-TOP-1',
            'badan_usaha' => $top->nama,
            'badan_usaha_id' => $top->id,
            'kode_gudang' => 'GMBDG',
            'target_sheet' => 'BANDUNG',
            'qty_unit' => 60,
            'total_nominal_sj' => 60000000,
        ]);

        $path = $this->stockReport([['GMBDG', 'FG-1', self::CAMON, 'ANDROID', 10]]);

        try {
            $allocation = app(StockAllocationService::class)->import(
                $path,
                'Stok MSI',
                'stok_msi.xlsx',
                30,
                2,
                null,
                true,
                $msi->id,
            );
        } finally {
            @unlink($path);
        }

        $this->assertSame($msi->id, $allocation->badan_usaha_id);
        $this->assertSame($msiSales->id, $allocation->sales_import_id);
        $this->assertSame(300, $allocation->lines()->where('warehouse', 'GMBDG')->sole()->sales_qty);
    }

    public function test_mast_items_per_gudang_stock_report_is_imported_and_skips_fixed_assets_and_accessories(): void
    {
        $camonPro = 'TECNO - CAMON 50 PRO 5G CN7C 8/256 - N - NEBULA TITANIUM';
        $megapad = 'TECNO - MEGAPAD SE 2 - T1002 4/128 - N - IRIS PURPLE';
        $samsung = 'HP SAMSUNG (WJ) GALAXY A07 A075 4GB 64GB CP BLACK';

        $sales = $this->salesUpload([
            ['GMBDG', 'FG2-02676', $camonPro, 300],
            ['GMCRB', 'FG2-02676', $camonPro, 30],
            ['GMBDG', 'FG2-02853', $megapad, 60],
            ['GMBDG', '23792126', $samsung, 90],
        ]);

        // Pastikan laporan penjualan yang hanya berisi aksesoris (tanpa unit) tidak dipilih
        $accessoriesOnly = CsaImport::create([
            'file_name' => 'penjualan_acc.xlsx',
            'file_path' => '/tmp/penjualan_acc.xlsx',
            'report_type' => CsaImport::REPORT_SALES,
            'period_start' => '2026-11-01',
            'period_end' => '2026-12-10',
            'status' => 'completed',
        ]);
        CsaImportItem::create([
            'csa_import_id' => $accessoriesOnly->id,
            'kode_gudang' => 'GMBDG',
            'nama_gudang' => 'GUDANG GMBDG',
            'kode_barang' => 'ACC-1',
            'nama_barang' => 'FREEGIFT - GIFT - CABLE',
            'model' => 'FREEGIFT - GIFT - CABLE',
            'brand' => 'ACC',
            'is_unit' => false,
            'qty' => 50,
            'nominal' => 500000,
        ]);

        $path = $this->mastItemsPerGudangReport([
            ['S', 'GMBDG', 'FG2-02676', $camonPro, 'TECNO', 10],
            ['S', '#HPMBDG', 'FG2-02676', $camonPro, 'TECNO', 20],
            ['S', 'GMCRB', 'FG2-02676', $camonPro, 'TECNO', 100],
            ['S', 'GMBDG', 'FG2-02853', $megapad, 'TECNO', 15],
            ['S', 'GMBDG', '23792126', $samsung, 'SAMSUNG', 12],
            // Harus dilewati: aktiva tetap (F), inventaris, laptop, keyboard, dan freegift
            ['F', 'GMBDG', 'AT-0001', self::CAMON, 'TECNO', 5],
            ['S', 'GMBDG', 'AT-0002', 'HP INVENTARIS TECNO SPARK GO 2 4/128 INKY BLACK', '-', 2],
            ['S', 'GMBDG', 'FG2-01059', 'TECNO - LAPTOP - MEGABOOK K15SDA 8/512 (R5-7430U) - SILVER', 'TECNO', 4],
            ['S', 'GMBDG', 'FG3-00097', 'MOTOPAD - KEYBOARD - ZG38C07097 IDEA TAB - NEO', 'MOTOPAD', 8],
            ['S', 'GMBDG', 'ACC-20387', 'FREEGIFT - GIFT - TWS CN5 CAMON 50', 'GIFT', 50],
        ]);

        try {
            $allocation = app(StockAllocationService::class)->import(
                $path,
                'STOCK_MSI_18122026',
                'STOCK_MSI_18122026.xlsx',
                30,
                2,
                null,
            );
        } finally {
            @unlink($path);
        }

        $this->assertSame('2026-12-18', $allocation->stock_date->format('Y-m-d'));
        $this->assertTrue($allocation->usesStockReport());
        $this->assertSame($sales->id, $allocation->sales_import_id);

        $bandungCamon = $allocation->lines()->where('warehouse', 'GMBDG')->where('sku', 'FG2-02676')->sole();
        $this->assertSame(10, $bandungCamon->stock);
        $this->assertSame(20, $bandungCamon->incoming);
        $this->assertSame(300, $bandungCamon->sales_qty);

        $this->assertSame(15, $allocation->lines()->where('warehouse', 'GMBDG')->where('sku', 'FG2-02853')->sole()->stock);
        $this->assertSame(12, $allocation->lines()->where('warehouse', 'GMBDG')->where('sku', '23792126')->sole()->stock);
        $this->assertSame(70, $this->transfer($allocation, 'GMCRB', 'GMBDG', 'FG2-02676')->qty);

        $this->assertFalse($allocation->lines()->whereIn('sku', ['AT-0001', 'AT-0002', 'FG2-01059', 'FG3-00097', 'ACC-20387'])->exists());
    }

    public function test_stock_only_upload_uses_only_unambiguous_csa_sales_for_the_company_in_the_header(): void
    {
        $msi = BadanUsaha::where('kode', 'MSI')->sole();
        $top = BadanUsaha::where('kode', 'TOP')->sole();
        $sales = $this->salesUpload([['GMBDG', 'FG-1', self::CAMON, 60]]);
        $shipment = fn (BadanUsaha $company): CsaShipment => CsaShipment::create([
            'csa_import_id' => $sales->id,
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => 'SJ-'.$company->kode,
            'badan_usaha' => $company->nama,
            'kode_gudang' => 'GMBDG',
            'target_sheet' => 'BANDUNG',
        ]);
        $other = $shipment($top);
        $path = $this->stockReport([['GMBDG', 'FG-1', self::CAMON, 'ANDROID', 10]]);
        $upload = fn (): StockAllocation => app(StockAllocationService::class)->importWorkbook($path, 'stok.xlsx', 30, 2, null)['allocations'][0];

        try {
            $wrongCompany = $upload();
            $shipment($msi);
            $mixed = $upload();
            $other->delete();
            $matched = $upload();
        } finally {
            unlink($path);
        }

        foreach ([$wrongCompany, $mixed] as $pending) {
            $this->assertSame($msi->id, $pending->badan_usaha_id);
            $this->assertStringContainsString('Laporan Penjualan CSA', $pending->import_issue);
            $this->assertNull($pending->sales_import_id);
        }
        $this->assertSame($sales->id, $matched->sales_import_id);
        $this->assertSame(60, $matched->lines()->sole()->sales_qty);
    }

    public function test_stock_report_cannot_be_reassigned_to_another_company_by_manual_selection(): void
    {
        $top = BadanUsaha::where('kode', 'TOP')->sole();
        $path = $this->stockReport([['GMBDG', 'FG-1', self::CAMON, 'ANDROID', 10]]);

        try {
            $this->expectExceptionMessage('Badan usaha yang dipilih tidak cocok');
            app(StockAllocationService::class)->importWorkbook($path, 'stok.xlsx', 30, 2, null, true, $top->id);
        } finally {
            unlink($path);
        }
    }

    public function test_transfers_can_be_filtered_by_brand(): void
    {
        $tecnoName = 'TECNO - HP 4G - CAMON 50 - CN5 8/128 - N - NEBULA TITANIUM';
        $itelName = 'ITEL - HP 4G - A100C 3/64 - BLACK';

        $this->salesUpload([
            ['GMBDG', 'FG-TECNO', $tecnoName, 300],
            ['GMBDG', 'FG-ITEL', $itelName, 300],
        ]);

        $path = $this->mastItemsPerGudangReport([
            ['S', 'GMBDG', 'FG-TECNO', $tecnoName, 'TECNO', 10],
            ['S', 'GMCRB', 'FG-TECNO', $tecnoName, 'TECNO', 100],
            ['S', 'GMBDG', 'FG-ITEL', $itelName, 'ITEL', 10],
            ['S', 'GMCRB', 'FG-ITEL', $itelName, 'ITEL', 100],
        ]);

        try {
            $allocation = app(StockAllocationService::class)->import($path, 'Stok Brand', 'stok_brand.xlsx', 30, 2, null);
        } finally {
            @unlink($path);
        }

        $tecnoTransfer = $this->transfer($allocation, 'GMCRB', 'GMBDG', 'FG-TECNO');
        $itelTransfer = $this->transfer($allocation, 'GMCRB', 'GMBDG', 'FG-ITEL');

        $this->actingAsAdmin();

        Livewire::test(TransfersRelationManager::class, ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class])
            ->assertCanSeeTableRecords([$tecnoTransfer, $itelTransfer])
            ->filterTable('brand', 'TECNO')
            ->assertCanSeeTableRecords([$tecnoTransfer])
            ->assertCanNotSeeTableRecords([$itelTransfer])
            ->filterTable('brand', 'ITEL')
            ->assertCanSeeTableRecords([$itelTransfer])
            ->assertCanNotSeeTableRecords([$tecnoTransfer]);
    }

    /**
     * Upload penjualan 1–30 Oktober yang sudah diproses: [kode gudang, kode barang, nama barang, qty].
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: int}>  $items
     */
    private function salesUpload(array $items): CsaImport
    {
        $import = CsaImport::create([
            'file_name' => 'penjualan.xlsx',
            'file_path' => '/tmp/penjualan.xlsx',
            'report_type' => CsaImport::REPORT_SALES,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-30',
            'status' => 'completed',
        ]);

        foreach ($items as [$warehouse, $sku, $name, $qty]) {
            CsaImportItem::create([
                'csa_import_id' => $import->id,
                'kode_gudang' => $warehouse,
                'nama_gudang' => 'GUDANG '.$warehouse,
                'kode_barang' => $sku,
                'nama_barang' => $name,
                'model' => $name,
                'brand' => 'TECNO',
                'is_unit' => true,
                'qty' => $qty,
                'nominal' => $qty * 1000000,
            ]);
        }

        return $import;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: int}>  $rows  [kode gudang, kode item, nama barang, sort code, saldo]
     */
    private function allocate(array $rows): StockAllocation
    {
        $path = $this->stockReport($rows);

        try {
            return app(StockAllocationService::class)->import($path, 'Stok 27 Okt', 'stok opname.xlsx', 30, 2, null);
        } finally {
            @unlink($path);
        }
    }

    private function transfer(StockAllocation $allocation, string $from, string $to, string $sku): StockAllocationTransfer
    {
        return $allocation->transfers()->where('from_warehouse', $from)->where('to_warehouse', $to)->where('sku', $sku)->sole();
    }

    /**
     * File .xlsx berformat [XRSTOK02] Laporan Stock Opname Worksheet: baris saldo bernomor diikuti baris IMEI,
     * dan judul kolom yang diulang di tengah file.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: int}>  $rows
     */
    private function stockReport(array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('stok_opname_').'.xlsx';
        $header = ['No', 'Kode', 'Nama Gudang', 'Kode Item', 'Nama Barang', 'Family', 'Sort Code', 'IMEI', 'Harga Pokok', 'Akumulasi Refund', 'Tgl Create', 'Sat', 'Saldo Akhir'];

        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Lap, Stock Opname Worksheet');

        foreach (['[XRSTOK02] BAGUS3', 'LAPORAN STOCK OPNAME WORKSHEET', 'PT Media Selular Indonesia', 'Jl. Tuparev Kertawinangun', '-', 'Kode Item  :  AT-010047 s/d ZT04', 'Kelompok : - s/d ZT02', 'Fam.Code : * s/d ZTE', 'SortCode : -,ACCESSORIES,ANDROID', 'Per Tanggal: 27/10/2026', 'Gudang/ Site : (semua)'] as $line) {
            $writer->addRow(Row::fromValues([$line]));
        }

        $writer->addRow(Row::fromValues($header));

        foreach ($rows as $index => [$warehouse, $sku, $name, $sortCode, $qty]) {
            if ($index === 2) {
                // Judul kolom terulang (halaman cetak berikutnya)
                $writer->addRow(Row::fromValues($header));
            }

            $writer->addRow(Row::fromValues([$index + 1, $warehouse, 'GUDANG '.$warehouse, $sku, $name, 'TECNO', $sortCode, null, 1000000, null, null, 'UNT', $qty]));
            $writer->addRow(Row::fromValues([null, $warehouse, 'GUDANG '.$warehouse, $sku, $name, null, null, '35874651052747'.$index, 1000000, 0, 46321, null, 1]));
        }

        $writer->close();

        return $path;
    }

    /**
     * File .xlsx berformat "Mast, Items per Gudang": tanpa kolom No & Sort Code, dengan kolom Jenis Item (S/F)
     * dan tanggal cetak "Printed: DD/MM/YYYY HH:MM:SS" di akhir sheet.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: int}>  $rows
     */
    private function mastItemsPerGudangReport(array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('mast_items_gudang_').'.xlsx';
        $header = ['Jenis Item', 'Kode Gudang', 'Kode Stock', 'Nama Barang', 'Family', 'Disc', 'Qty Akhir', 'Note'];

        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Sheet1');

        foreach ([
            'PT Media Selular Indonesia',
            'Jl. Tuparev Kertawinangun',
            '-',
            '',
            'Mast, Items per Gudang',
            'User Filter : uf_doStr("NQAKHIR", ">", "0")',
        ] as $line) {
            $writer->addRow(Row::fromValues([$line]));
        }

        $writer->addRow(Row::fromValues($header));

        $total = 0;
        foreach ($rows as [$itemType, $warehouse, $sku, $name, $family, $qty]) {
            $writer->addRow(Row::fromValues([$itemType, $warehouse, $sku, $name, $family, 0, $qty, '']));
            $total += $qty;
        }

        $writer->addRow(Row::fromValues(['', '', '', '', '', '', $total, '']));
        $writer->addRow(Row::fromValues(['(Satu atau beberapa record telah di-filter)']));
        $writer->addRow(Row::fromValues(['Printed: 18/12/2026 07:22:28']));

        $writer->close();

        return $path;
    }

    private function actingAsAdmin(): User
    {
        $permissions = ['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation'];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        $role->givePermissionTo($permissions);

        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }
}
