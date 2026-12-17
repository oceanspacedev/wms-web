<?php

namespace Tests\Feature;

use App\Filament\Resources\CsaShipments\Pages\ListCsaShipments;
use App\Filament\Resources\CsaShipments\Tables\DataPengirimanTable;
use App\Jobs\ImportShipmentSpreadsheetJob;
use App\Jobs\ProcessCsaImportJob;
use App\Models\AppSetting;
use App\Models\CsaImport;
use App\Models\CsaShipment;
use App\Models\Expedition;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Models\WarehouseMapping;
use App\Services\CsaExcelParserService;
use App\Services\DataPengirimanExporter;
use App\Services\ShipmentSpreadsheetImporter;
use App\Services\TrackingOrderShipmentSyncService;
use App\Support\ShipmentOptions;
use BezhanSalleh\FilamentShield\Support\Utils;
use DateTimeImmutable;
use Exception;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DataPengirimanTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSIONS = [
        'ViewAny:CsaShipment', 'View:CsaShipment', 'Create:CsaShipment', 'Update:CsaShipment',
        'Delete:CsaShipment', 'DeleteAny:CsaShipment', 'ResetDataPengiriman',
    ];

    public function test_reupload_updates_csa_data_without_overwriting_admin_fields(): void
    {
        $oldImport = $this->import();
        $shipment = $this->shipment('SJ-001', 'CIREBON', [
            'csa_import_id' => $oldImport->id,
            'tujuan_dealer' => 'TOKO LAMA',
            'total_nominal_sj' => 100000,
            'nama_ekspedisi' => 'RAX',
            'no_resi_awb' => 'RESI-ADMIN',
            'tanggal_diterima' => '2026-09-05',
            'status_pengiriman' => 'SELESAI',
        ]);

        $newImport = $this->import();
        $this->fakeParser([
            $this->parsedItem('SJ-001', ['tujuan_dealer' => 'TOKO BARU', 'total_nominal_sj' => 250000, 'nama_ekspedisi' => 'J&T Express', 'no_resi_awb' => 'RESI-CSA']),
            $this->parsedItem('SJ-002'),
        ]);

        (new ProcessCsaImportJob($newImport))->handle(app(CsaExcelParserService::class));

        $this->assertSame(1, CsaShipment::where('no_sj', 'SJ-001')->count());
        $shipment->refresh();
        $this->assertSame('TOKO BARU', $shipment->tujuan_dealer);
        $this->assertEquals(250000, (float) $shipment->total_nominal_sj);
        $this->assertSame($newImport->id, $shipment->csa_import_id);
        // Isian admin tetap
        $this->assertSame('RAX', $shipment->nama_ekspedisi);
        $this->assertSame('RESI-ADMIN', $shipment->no_resi_awb);
        $this->assertSame('SELESAI', $shipment->status_pengiriman);
        $this->assertSame('2026-09-05', $shipment->tanggal_diterima->toDateString());

        $this->assertDatabaseHas('csa_shipments', ['no_sj' => 'SJ-002', 'source' => CsaShipment::SOURCE_CSA, 'csa_import_id' => $newImport->id]);
        $newImport->refresh();
        $this->assertSame(1, $newImport->total_new);
        $this->assertSame(1, $newImport->total_updated);
    }

    public function test_reupload_fills_admin_fields_that_are_still_empty(): void
    {
        $shipment = $this->shipment('SJ-001', 'CIREBON', ['nama_ekspedisi' => null, 'no_resi_awb' => null]);

        $import = $this->import();
        $this->fakeParser([$this->parsedItem('SJ-001', ['nama_ekspedisi' => 'J&T Express', 'no_resi_awb' => 'RESI-CSA'])]);
        (new ProcessCsaImportJob($import))->handle(app(CsaExcelParserService::class));

        $shipment->refresh();
        $this->assertSame('J&T Express', $shipment->nama_ekspedisi);
        $this->assertSame('RESI-CSA', $shipment->no_resi_awb);
    }

    public function test_unlink_keeps_receipt_values_confirmed_later_by_the_sales_report(): void
    {
        $sale = $this->shipment('SJ-KONFIRMASI', 'CIREBON');
        $order = TrackingOrder::create([
            'no_sj' => $sale->no_sj, 'jumlah_value_nota' => 1000000,
            'nama_dealer' => $sale->tujuan_dealer, 'nama_penerima' => 'Rina', 'tanggal_pengiriman' => '2026-09-03',
        ]);
        $this->assertTrue($sale->refresh()->hasSjFilledValue('tanggal_diterima'));
        $report = $this->import();
        $this->fakeParser([$this->parsedItem($sale->no_sj, ['tanggal_diterima' => '2026-09-03', 'status_pengiriman' => 'RECEIVED'])]);
        (new ProcessCsaImportJob($report))->handle(app(CsaExcelParserService::class));

        app(TrackingOrderShipmentSyncService::class)->unlink($order, collect([$sale]));

        $sale->refresh();
        $this->assertSame('2026-09-03', $sale->tanggal_diterima->toDateString());
        $this->assertSame('RECEIVED', $sale->status_pengiriman);
        $this->assertNull($sale->nama_ekspedisi);
    }

    public function test_upload_records_each_sale_and_only_skips_sending_matching_rows_back_to_the_sheet(): void
    {
        $spreadsheet = ['source' => CsaShipment::SOURCE_SPREADSHEET, 'total_nominal_sj' => 1000000, 'nama_ekspedisi' => 'RAX'];
        $sama = $this->shipment('SJ-SAMA', 'CIREBON', $spreadsheet);
        // Admin cabang mengetik nominal termasuk PPN 11%, atau mengosongkan total
        $this->shipment('SJ-PPN', 'CIREBON', [...$spreadsheet, 'total_nominal_sj' => 5420000]);
        $this->shipment('SJ-TOTAL-KOSONG', 'CIREBON', [...$spreadsheet, 'total_nominal_sj' => 0]);
        $this->shipment('SJ-TOTAL-BEDA', 'CIREBON', $spreadsheet);
        $this->shipment('SJ-CABANG-LAIN', 'BANDUNG', $spreadsheet);
        $this->shipment('SJ-BU-LAIN', 'CIREBON', [...$spreadsheet, 'badan_usaha' => 'CV. TOP SELULAR']);

        $import = $this->import();
        $this->fakeParser([
            $this->parsedItem('SJ-SAMA', ['total_nominal_sj' => 1000000.4, 'nama_ekspedisi' => 'J&T Express']),
            $this->parsedItem('SJ-PPN', ['total_nominal_sj' => 4882882.88]),
            $this->parsedItem('SJ-TOTAL-KOSONG'),
            $this->parsedItem('SJ-TOTAL-BEDA', ['total_nominal_sj' => 1500000]),
            $this->parsedItem('SJ-CABANG-LAIN'),
            $this->parsedItem('SJ-BU-LAIN'),
            $this->parsedItem('SJ-BARU'),
        ]);
        (new ProcessCsaImportJob($import))->handle(app(CsaExcelParserService::class));

        $this->assertSame('RAX', $sama->fresh()->nama_ekspedisi);
        $this->assertSame(CsaShipment::SOURCE_SPREADSHEET, $sama->fresh()->source);
        $this->assertSame('1000000.40', $import->shipments()->where('no_sj', 'SJ-SAMA')->sole()->total_nominal_sj);
        $this->assertEqualsCanonicalizing(
            ['SJ-SAMA', 'SJ-PPN', 'SJ-TOTAL-KOSONG'],
            $import->shipments()->where('already_in_sheet', true)->pluck('no_sj')->all(),
        );
        $this->assertEqualsCanonicalizing(
            ['SJ-TOTAL-BEDA', 'SJ-CABANG-LAIN', 'SJ-BU-LAIN', 'SJ-BARU'],
            $import->shipments()->where('is_synced', false)->pluck('no_sj')->all(),
        );

        $import->refresh();
        $this->assertSame(7, $import->total_new);
        $this->assertSame(0, $import->total_updated);
        $this->assertSame(0, $import->total_skipped);
        $this->assertSame(3, $import->total_synced);
    }

    #[DataProvider('spreadsheetArrivalOrders')]
    public function test_csa_amount_and_proof_survive_both_import_orders_and_spreadsheet_replacement(bool $sheetFirst, ?int $sheetAmount): void
    {
        Storage::fake('local');
        $number = '2610000175';
        $dealer = 'SURYA PETALING';
        $order = TrackingOrder::create([
            'no_sj' => $number, 'nama_dealer' => $dealer, 'jumlah_value_nota' => 1110000,
            'nama_penerima' => 'Rina', 'tanggal_pengiriman' => '2026-09-03',
        ]);
        $importSheet = function (array $rows): void {
            $file = $this->spreadsheet(['CIREBON' => [DataPengirimanExporter::HEADERS, ...$rows]]);
            Storage::disk('local')->put('update.xlsx', (string) file_get_contents($file));
            unlink($file);
            (new ImportShipmentSpreadsheetJob('update.xlsx', 'Update.xlsx', true, null))->handle(app(ShipmentSpreadsheetImporter::class));
        };
        $sheetRows = [$this->sheetRow(['B' => '02/09/2026', 'C' => 'PT. MEDIA SELULLER INDONESIA', 'E' => $dealer, 'I' => $number, 'J' => $sheetAmount])];
        if ($sheetFirst) {
            $importSheet($sheetRows);
        }

        $report = $this->import();
        $this->fakeParser([$this->parsedItem($number, ['tujuan_dealer' => $dealer])]);
        (new ProcessCsaImportJob($report))->handle(app(CsaExcelParserService::class));

        if (! $sheetFirst) {
            $importSheet($sheetRows);
        }

        $sale = $report->shipments()->sole();
        $this->assertSame('1000000.00', $sale->total_nominal_sj);
        $this->assertSame($order->id, $sale->tracking_order_id);
        $this->assertSame(2, $order->linkedShipments()->count());

        $importSheet([]);

        $this->assertSame($sale->id, $order->linkedShipments()->sole()->id);
        $this->assertSame(CsaShipment::STATUS_RECEIVED, $sale->refresh()->status_pengiriman);
        $this->assertSame(TrackingOrder::MATCH_MATCHED, $order->currentMatchStatus());
    }

    /** @return array<string, array{bool, ?int}> */
    public static function spreadsheetArrivalOrders(): array
    {
        return [
            'empty amount before CSA' => [true, null],
            'empty amount after CSA' => [false, null],
            'tax-inclusive amount before CSA' => [true, 1110000],
            'tax-inclusive amount after CSA' => [false, 1110000],
        ];
    }

    public function test_rows_added_by_the_latest_upload_are_marked_as_newest(): void
    {
        $this->travelTo(now()->subDays(10));
        $oldImport = $this->import();
        $old = $this->shipment('SJ-LAMA', 'CIREBON', ['csa_import_id' => $oldImport->id]);
        $this->travelBack();

        $newImport = $this->import();
        $this->travel(1)->minutes();
        $this->fakeParser([$this->parsedItem('SJ-LAMA'), $this->parsedItem('SJ-BARU')]);
        (new ProcessCsaImportJob($newImport))->handle(app(CsaExcelParserService::class));

        $baru = CsaShipment::where('no_sj', 'SJ-BARU')->firstOrFail();
        $old->refresh();

        // SJ lama ikut diperbarui oleh upload baru, tapi bukan data baru
        $this->assertSame($newImport->id, $old->csa_import_id);
        $this->assertFalse(DataPengirimanTable::isNewest($old));
        $this->assertTrue(DataPengirimanTable::isNewest($baru));

        $this->actingAs($this->centralAdmin());

        Livewire::test(ListCsaShipments::class)
            ->filterTable('terbaru', true)
            ->assertCanSeeTableRecords([$baru])
            ->assertCanNotSeeTableRecords([$old]);
    }

    public function test_first_upload_after_a_spreadsheet_import_is_marked_as_newest(): void
    {
        $this->travelTo(now()->subDay());
        $imported = $this->shipment('SJ-SHEET', 'CIREBON', ['source' => CsaShipment::SOURCE_SPREADSHEET, 'total_nominal_sj' => 1000000]);
        $this->travelBack();

        $import = $this->import();
        $this->travel(1)->minutes();
        $this->fakeParser([$this->parsedItem('SJ-SHEET'), $this->parsedItem('SJ-BARU')]);
        (new ProcessCsaImportJob($import))->handle(app(CsaExcelParserService::class));

        // Data hasil import spreadsheet jadi pembanding, jadi SJ dari upload CSA berikutnya langsung merah
        $this->assertTrue(DataPengirimanTable::isNewest(CsaShipment::where('no_sj', 'SJ-BARU')->firstOrFail()));
        $this->assertFalse(DataPengirimanTable::isNewest($imported->fresh()));
        $this->assertTrue($import->shipments()->where('no_sj', 'SJ-SHEET')->sole()->already_in_sheet);
    }

    public function test_first_upload_into_an_empty_table_is_not_marked_as_newest(): void
    {
        $import = $this->import();
        $this->travel(1)->minutes();
        $this->fakeParser([$this->parsedItem('SJ-001'), $this->parsedItem('SJ-002')]);
        (new ProcessCsaImportJob($import))->handle(app(CsaExcelParserService::class));

        // Belum ada data lama sebagai pembanding: semua dianggap data awal, tidak ada yang merah
        foreach (CsaShipment::all() as $shipment) {
            $this->assertFalse(DataPengirimanTable::isNewest($shipment));
        }
    }

    public function test_deleting_an_upload_keeps_its_shipments(): void
    {
        $import = $this->import();
        $shipment = $this->shipment('SJ-001', 'CIREBON', ['csa_import_id' => $import->id]);

        $import->delete();

        $this->assertDatabaseHas('csa_shipments', ['id' => $shipment->id, 'csa_import_id' => null]);
    }

    public function test_lead_times_are_calculated_from_the_dates(): void
    {
        $shipment = $this->shipment('SJ-001', 'CIREBON', [
            'tanggal_order' => '2026-09-01',
            'tanggal_kirim' => '2026-09-02',
            'tanggal_diterima' => '2026-09-05',
        ]);

        $this->assertSame(1, $shipment->lead_time_proses);
        $this->assertSame(3, $shipment->lead_time_kirim);
        $this->assertSame(4, $shipment->lead_time_keseluruhan);

        $shipment->update(['tanggal_diterima' => null]);
        $this->assertNull($shipment->fresh()->lead_time_kirim);
    }

    public function test_dropdown_options_follow_each_spreadsheet_tab(): void
    {
        // SURABAYA punya dropdown ekspedisi sendiri di spreadsheet; judul kolom yang ikut masuk daftar dibuang
        $surabaya = ShipmentOptions::ekspedisi('SURABAYA');
        $this->assertArrayHasKey('DELIVEREE+RIZKI', $surabaya);
        $this->assertArrayHasKey('GINTA CARGO', $surabaya);
        $this->assertArrayNotHasKey('NAMA EKSPEDISI', $surabaya);
        $this->assertArrayNotHasKey('PO PATABA', $surabaya);

        // PURWOKERTO punya dropdown status pembayaran & ketentuan biaya sendiri
        $this->assertArrayHasKey('BAYAR DI TOKO', ShipmentOptions::statusPembayaran('PURWOKERTO'));
        $this->assertArrayHasKey('KLAIM BENSIN', ShipmentOptions::ketentuanBiayaKirim('PURWOKERTO'));

        // MEDAN tidak punya dropdown ekspedisi: pakai gabungan + master Ekspedisi + yang sudah dipakai cabang
        Expedition::create(['name' => 'LIONEL EXPRESS', 'code' => 'LIONEL', 'is_active' => true]);
        $this->shipment('SJ-MDN', 'MEDAN', ['nama_ekspedisi' => 'EKSPEDISI LOKAL MEDAN']);
        $medan = ShipmentOptions::ekspedisi('MEDAN');
        $this->assertArrayHasKey('LIONEL EXPRESS', $medan);
        $this->assertArrayHasKey('EKSPEDISI LOKAL MEDAN', $medan);
        $this->assertArrayHasKey('21 EXPRESS', $medan);

        // Nilai lama di luar daftar tetap muncul agar tidak hilang saat diedit
        $this->assertArrayHasKey('JNT', ShipmentOptions::ekspedisi('SURABAYA', 'JNT'));

        // Ekspedisi aktif dari Master Ekspedisi (termasuk TEBA EXPRESS) juga selalu muncul di dropdown cabang mana pun
        $this->assertArrayHasKey('TEBA EXPRESS', ShipmentOptions::ekspedisi('SURABAYA'));
        $this->assertArrayHasKey('LIONEL EXPRESS', ShipmentOptions::ekspedisi('SURABAYA'));
        $this->assertArrayHasKey('TEBA EXPRESS', ShipmentOptions::ekspedisi('CIREBON'));
    }

    public function test_edit_form_selects_teba_express_and_can_register_new_master_expedition(): void
    {
        $shipment = $this->shipment('SJ-TEBA-01', 'CIREBON');

        $this->actingAs($this->centralAdmin());

        Livewire::test(ListCsaShipments::class)
            ->callAction(TestAction::make('edit')->table($shipment), data: [
                'nama_ekspedisi' => 'TEBA EXPRESS',
                'no_resi_awb' => 'TX000000218410',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame('TEBA EXPRESS', $shipment->refresh()->nama_ekspedisi);
        $this->assertSame('TX000000218410', $shipment->no_resi_awb);

        $created = ShipmentOptions::registerExpedition('  Bintang   Express  ');
        $this->assertSame('BINTANG EXPRESS', $created);
        $this->assertDatabaseHas('expeditions', [
            'name' => 'BINTANG EXPRESS',
            'is_active' => true,
        ]);
        $this->assertArrayHasKey('BINTANG EXPRESS', ShipmentOptions::ekspedisi('SURABAYA'));
    }

    public function test_migration_swaps_jakarta_pik_and_jakarta_pc_mappings_and_shipments_safely(): void
    {
        WarehouseMapping::create(['csa_code' => 'GMJKT', 'csa_name' => 'GUDANG MSIS JAKARTA', 'target_sheet' => 'JAKARTA PC', 'is_active' => true]);
        WarehouseMapping::create(['csa_code' => 'WMONL', 'csa_name' => 'GUDANG ONLINE PIK', 'target_sheet' => 'JAKARTA PIK', 'is_active' => true]);
        WarehouseMapping::create(['csa_code' => 'GBO', 'csa_name' => 'GUDANG BANDAR ONLINE', 'target_sheet' => 'JAKARTA PIK', 'is_active' => true]);

        $gmjktCsa = $this->shipment('SJ-GMJKT', 'JAKARTA PC', ['source' => CsaShipment::SOURCE_CSA, 'kode_gudang' => 'GMJKT', 'nama_gudang' => 'GUDANG MSIS JAKARTA', 'no_resi_awb' => 'RESI-MSI']);
        $gjktCsa = $this->shipment('SJ-GJKT', 'JAKARTA PC', ['source' => CsaShipment::SOURCE_CSA, 'kode_gudang' => 'GJKT', 'nama_gudang' => 'GUDANG JAKARTA']);
        $gmjktTo = $this->shipment('2610000001-01', 'JAKARTA PIK', ['source' => CsaShipment::SOURCE_TO, 'kode_gudang' => 'GMJKT', 'nama_gudang' => 'GUDANG MSIS JAKARTA']);
        $gboOnline = $this->shipment('SJ-GBO', 'JAKARTA PIK', ['source' => CsaShipment::SOURCE_CSA, 'kode_gudang' => 'GBO', 'nama_gudang' => 'GUDANG BANDAR ONLINE', 'tujuan_dealer' => 'BANDAR HP NUSANTARA - TIKTOK']);
        $gtoOnline = $this->shipment('SJ-GTO', 'JAKARTA PIK', ['source' => CsaShipment::SOURCE_CSA, 'kode_gudang' => 'GTO', 'nama_gudang' => 'GUDANG TECHNO ONLINE']);
        $wmonlOnline = $this->shipment('SJ-WMONL', 'JAKARTA PIK', ['source' => CsaShipment::SOURCE_CSA, 'kode_gudang' => 'WMONL', 'nama_gudang' => 'GUDANG ONLINE PIK']);
        $onStore = $this->shipment('SJ-ON', 'JAKARTA PIK', ['source' => CsaShipment::SOURCE_CSA, 'kode_gudang' => 'ON-TTVP', 'nama_gudang' => 'GUDANG TOKO TUPAREV ONLINE']);
        $oraimoPik = $this->shipment('SJ-G01', 'JAKARTA PIK', ['source' => CsaShipment::SOURCE_CSA, 'kode_gudang' => 'G01', 'nama_gudang' => 'GD ORAIMO JAKARTA PIK']);

        $migration = require database_path('migrations/2026_12_17_133638_swap_jakarta_pik_and_jakarta_pc_mappings_and_shipments.php');
        $migration->up();
        // Idempotent: dijalankan kedua kali hasilnya tetap sama
        $migration->up();

        $this->assertSame('JAKARTA PIK', WarehouseMapping::where('csa_code', 'GMJKT')->value('target_sheet'));
        $this->assertSame('JAKARTA PC', WarehouseMapping::where('csa_code', 'WMONL')->value('target_sheet'));
        $this->assertSame('JAKARTA PC', WarehouseMapping::where('csa_code', 'GBO')->value('target_sheet'));

        $this->assertSame('JAKARTA PIK', $gmjktCsa->refresh()->target_sheet);
        $this->assertSame('RESI-MSI', $gmjktCsa->no_resi_awb);
        $this->assertSame('JAKARTA PIK', $gjktCsa->refresh()->target_sheet);
        $this->assertSame('JAKARTA PIK', $gmjktTo->refresh()->target_sheet);
        $this->assertSame('JAKARTA PIK', $oraimoPik->refresh()->target_sheet);

        $this->assertSame('JAKARTA PC', $gboOnline->refresh()->target_sheet);
        $this->assertSame('JAKARTA PC', $gtoOnline->refresh()->target_sheet);
        $this->assertSame('JAKARTA PC', $wmonlOnline->refresh()->target_sheet);
        $this->assertSame('JAKARTA PC', $onStore->refresh()->target_sheet);
    }

    public function test_branch_admin_only_sees_own_branch_without_cabang_dropdown(): void
    {
        $bandung = $this->shipment('SJ-BDG', 'BANDUNG');
        $cirebon = $this->shipment('SJ-CRB', 'CIREBON');

        $this->actingAs($this->branchAdmin('BANDUNG'));

        Livewire::test(ListCsaShipments::class)
            ->assertCanSeeTableRecords([$bandung])
            ->assertCanNotSeeTableRecords([$cirebon])
            ->assertTableFilterHidden('target_sheet');
    }

    public function test_central_admin_picks_a_branch_from_the_cabang_dropdown(): void
    {
        $bandung = $this->shipment('SJ-BDG', 'BANDUNG');
        $cirebon = $this->shipment('SJ-CRB', 'CIREBON');

        $this->actingAs($this->centralAdmin());

        $page = Livewire::test(ListCsaShipments::class)
            ->assertTableFilterVisible('target_sheet')
            ->assertCanSeeTableRecords([$bandung, $cirebon]);

        // Urutan pilihan sama dengan tab spreadsheet (cabang kosong tetap ada), lengkap dengan jumlah SJ
        $options = $page->instance()->getTable()->getFilter('target_sheet')->getOptions();
        $this->assertSame(['CIREBON', 'JAKARTA PIK', 'RETUR', 'ACC CIREBON TP', 'JAKARTA PC', 'BANDUNG'], array_slice(array_keys($options), 0, 6));
        $this->assertSame('CIREBON (1)', $options['CIREBON']);
        $this->assertSame('RETUR (0)', $options['RETUR']);

        $page->filterTable('target_sheet', 'CIREBON')
            ->assertCanSeeTableRecords([$cirebon])
            ->assertCanNotSeeTableRecords([$bandung]);
    }

    public function test_bulk_fill_only_changes_the_filled_fields(): void
    {
        $first = $this->shipment('SJ-001', 'CIREBON', ['nama_ekspedisi' => 'RAX']);
        $second = $this->shipment('SJ-002', 'CIREBON', ['nama_ekspedisi' => 'J&T']);

        $this->actingAs($this->centralAdmin());

        Livewire::test(ListCsaShipments::class)
            ->selectTableRecords([$first->id, $second->id])
            ->callAction(TestAction::make('isiDataPengiriman')->table()->bulk(), data: [
                'status_pengiriman' => 'ON DELIVERY',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame('ON DELIVERY', $first->fresh()->status_pengiriman);
        $this->assertSame('ON DELIVERY', $second->fresh()->status_pengiriman);
        $this->assertSame('RAX', $first->fresh()->nama_ekspedisi);
        $this->assertSame('J&T', $second->fresh()->nama_ekspedisi);
    }

    public function test_admin_fields_can_be_filled_directly_in_the_table(): void
    {
        $shipment = $this->shipment('SJ-001', 'CIREBON');
        Expedition::create(['name' => 'RAX', 'code' => 'RAX', 'is_active' => true]);

        $this->actingAs($this->centralAdmin());

        Livewire::test(ListCsaShipments::class)
            ->call('updateTableColumnState', 'tanggal_diterima', (string) $shipment->getKey(), '2026-09-05')
            ->call('updateTableColumnState', 'qty_koli', (string) $shipment->getKey(), '3')
            ->call('updateTableColumnState', 'nama_ekspedisi', (string) $shipment->getKey(), 'RAX')
            ->call('updateTableColumnState', 'status_pengiriman', (string) $shipment->getKey(), 'SELESAI');

        $shipment->refresh();
        $this->assertSame('2026-09-05', $shipment->tanggal_diterima->toDateString());
        $this->assertSame('SELESAI', $shipment->status_pengiriman);
        $this->assertSame(3, $shipment->qty_koli);
        $this->assertSame('RAX', $shipment->nama_ekspedisi);
    }

    public function test_editing_a_csa_row_keeps_csa_data_locked(): void
    {
        $shipment = $this->shipment('SJ-001', 'CIREBON', ['tujuan_dealer' => 'TOKO ASLI']);
        Expedition::create(['name' => 'RAX', 'code' => 'RAX', 'is_active' => true]);

        $this->actingAs($this->centralAdmin());

        Livewire::test(ListCsaShipments::class)
            ->callAction(TestAction::make('edit')->table($shipment), data: [
                'tujuan_dealer' => 'DIUBAH',
                'nama_ekspedisi' => 'RAX',
                'no_resi_awb' => 'RESI-123',
            ])
            ->assertHasNoFormErrors();

        $shipment->refresh();
        $this->assertSame('TOKO ASLI', $shipment->tujuan_dealer);
        $this->assertSame('RAX', $shipment->nama_ekspedisi);
        $this->assertSame('RESI-123', $shipment->no_resi_awb);
    }

    public function test_branch_admin_adds_a_manual_row_for_own_branch(): void
    {
        $this->shipment('SJ-BDG', 'BANDUNG');
        $this->actingAs($this->branchAdmin('BANDUNG'));

        Livewire::test(ListCsaShipments::class)
            ->callAction('create', data: [
                'no_sj' => 'RET-001',
                'tanggal_kirim' => '2026-10-01',
                'tujuan_dealer' => 'CV. TOP SEMARANG',
            ])
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('csa_shipments', [
            'no_sj' => 'RET-001',
            'target_sheet' => 'BANDUNG',
            'source' => CsaShipment::SOURCE_MANUAL,
            'csa_import_id' => null,
        ]);

        // Cabang lain tidak bisa dipilih meski nilainya dipaksa dari browser
        Livewire::test(ListCsaShipments::class)
            ->callAction('create', data: [
                'no_sj' => 'RET-002',
                'tanggal_kirim' => '2026-10-01',
                'tujuan_dealer' => 'CV. TOP SEMARANG',
                'target_sheet' => 'CIREBON',
            ]);

        $this->assertDatabaseMissing('csa_shipments', ['target_sheet' => 'CIREBON']);
    }

    public function test_export_writes_the_spreadsheet_columns(): void
    {
        $this->shipment('SJ-001', 'CIREBON', [
            'tanggal_order' => '2026-09-01',
            'tanggal_kirim' => '2026-09-02',
            'tanggal_diterima' => '2026-09-04',
            'nama_ekspedisi' => 'RAX',
        ]);

        $path = tempnam(sys_get_temp_dir(), 'export').'.xlsx';
        app(DataPengirimanExporter::class)->write(CsaShipment::query()->orderBy('id'), $path);

        $rows = [];
        $reader = new Reader;
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        @unlink($path);

        $this->assertSame(DataPengirimanExporter::HEADERS, $rows[0]);
        $this->assertSame('SJ-001', $rows[1][8]);
        $this->assertSame('RAX', $rows[1][15]);
        $this->assertEquals(3, $rows[1][23]); // lead time keseluruhan
    }

    public function test_export_action_downloads_an_excel_file(): void
    {
        $this->shipment('SJ-001', 'CIREBON');
        $this->actingAs($this->centralAdmin());

        Livewire::test(ListCsaShipments::class)
            ->callAction('export')
            ->assertFileDownloaded();
    }

    public function test_export_action_filters_by_jenis_badan_usaha_and_month(): void
    {
        $sjMsi = $this->shipment('2610000001', 'CIREBON', [
            'badan_usaha' => 'PT. MEDIA SELULLER INDONESIA',
            'tanggal_kirim' => '2026-10-15',
        ]);
        $this->shipment('2610000002', 'CIREBON', [
            'badan_usaha' => 'CV. TOP SELULAR',
            'tanggal_kirim' => '2026-10-15',
        ]);
        $this->shipment('2610000003-01', 'CIREBON', [
            'source' => CsaShipment::SOURCE_TO,
            'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA',
            'tanggal_kirim' => '2026-10-15',
        ]);
        $this->shipment('2609000001', 'CIREBON', [
            'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA',
            'tanggal_kirim' => '2026-09-10',
        ]);

        $this->actingAs($this->centralAdmin());

        Livewire::test(ListCsaShipments::class)
            ->callAction('export', data: [
                'jenis' => 'sj',
                'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA',
                'bulan' => '2026-10',
            ])
            ->assertFileDownloaded('Data Pengiriman Semua Cabang SJ PT. MEDIA SELULAR INDONESIA 2026-10.xlsx');

        $filtered = ListCsaShipments::filterByBadanUsaha(
            CsaShipment::query()->transferOrders(false)->whereBetween('tanggal_kirim', ['2026-10-01', '2026-10-31']),
            'PT. MEDIA SELULAR INDONESIA',
        )->pluck('id')->all();

        $this->assertSame([$sjMsi->id], $filtered);
        $this->assertSame('PT. RETAIL INDONESIA SELALU MAJU', ListCsaShipments::canonicalBadanUsaha('PT. RETAIL INDONESIA SELLAU MAJU'));
        $this->assertSame('PT. SATU MEDIA INDONESIA', ListCsaShipments::canonicalBadanUsaha('PT. SATU MEDIA INODNESIA'));
        $this->assertSame('CV. MAJU TEKNOLOGI', ListCsaShipments::canonicalBadanUsaha('CV. MAJU TECNOLOGI'));
        $this->assertSame('', ListCsaShipments::canonicalBadanUsaha('BADAN USAHA'));

        // Semua master Badan Usaha aktif muncul di pilihan filter & export meski belum ada di csa_shipments
        $options = ListCsaShipments::badanUsahaOptions();
        $this->assertArrayHasKey('PT. DATA SELULAR TEKNOLOGI', $options);
        $this->assertArrayHasKey('PT. SATU BISNIS INDONESIA', $options);
        $this->assertArrayHasKey('CV. COMPLETE SELULAR', $options);
    }

    public function test_spreadsheet_import_copies_each_tab_into_its_branch(): void
    {
        $path = $this->spreadsheet([
            'CIREBON' => [
                DataPengirimanExporter::HEADERS,
                $this->sheetRow([
                    'A' => new DateTimeImmutable('2026-01-02'), 'B' => new DateTimeImmutable('2026-01-02'),
                    'C' => 'CV. TOP SELULAR', 'D' => 'CIREBON', 'E' => 'LOTUS CELL', 'F' => 'JL RAYA ANJATAN',
                    'G' => 'INDRAMAYU', 'H' => 'REALME', 'I' => 2601000271, 'J' => 15880000, 'K' => 'REALME - DP CIREBON',
                    'L' => '3', 'M' => 1, 'N' => '3,20 KG', 'O' => 'INVOICE', 'P' => 'J&T', 'Q' => 1349678322, 'R' => 9000,
                    'S' => 'TAGIHAN BULANAN', 'T' => 'DITERIMA', 'U' => new DateTimeImmutable('2026-01-05'), 'Y' => '3x REALME',
                ]),
                // Tanggal diketik sebagai teks format Amerika; jenis barang ditulis di QTY UNIT
                $this->sheetRow(['B' => '05/30/2026', 'E' => 'GUDANG TOP', 'I' => 'MANUAL', 'L' => 'DOKUMEN', 'U' => 'BELUM TAU']),
                // Baris template yang hanya berisi pilihan bawaan
                $this->sheetRow(['D' => 'CIREBON', 'S' => 'TAGIHAN BULANAN']),
            ],
            'JAKARTA PC ' => [
                DataPengirimanExporter::HEADERS,
                $this->sheetRow(['B' => '04 DECEMBER 2025', 'E' => 'SHOPEE/RAHMAT', 'R' => 24326]),
                $this->sheetRow(['B' => new DateTimeImmutable('2026-03-27'), 'E' => 'SHOPEE/ANI']),
                // Tanpa tahun: ikut tahun baris sebelumnya
                $this->sheetRow(['B' => '30 MARC', 'E' => 'SHOPEE/BUDI']),
            ],
            'CATATAN' => [['Rekap bulanan, bukan tabel pengiriman']],
        ]);

        $result = app(ShipmentSpreadsheetImporter::class)->import($path);
        @unlink($path);

        $this->assertSame([
            'CIREBON' => ['imported' => 2, 'replaced' => 0],
            'JAKARTA PC' => ['imported' => 3, 'replaced' => 0],
        ], $result['tabs']);
        $this->assertSame(['CATATAN'], $result['skipped']);
        $this->assertSame(1, $result['unreadable']); // "BELUM TAU" di TANGGAL DITERIMA

        $shipment = CsaShipment::where('no_sj', '2601000271')->firstOrFail();
        $this->assertSame(CsaShipment::SOURCE_SPREADSHEET, $shipment->source);
        $this->assertSame('CIREBON', $shipment->target_sheet);
        $this->assertSame('2026-01-02', $shipment->tanggal_order->toDateString());
        $this->assertSame('2026-01-05', $shipment->tanggal_diterima->toDateString());
        $this->assertSame('LOTUS CELL', $shipment->tujuan_dealer);
        $this->assertEquals(15880000, (float) $shipment->total_nominal_sj);
        $this->assertSame(3, $shipment->qty_unit);
        $this->assertEquals(3.2, (float) $shipment->berat);
        $this->assertSame('J&T', $shipment->nama_ekspedisi);
        $this->assertSame('1349678322', $shipment->no_resi_awb);
        $this->assertEquals(9000, (float) $shipment->biaya_kirim);
        $this->assertSame('3x REALME', $shipment->ket_isi_unit);
        $this->assertTrue($shipment->is_synced);

        $dokumen = CsaShipment::where('no_sj', 'MANUAL')->firstOrFail();
        $this->assertSame('2026-05-30', $dokumen->tanggal_kirim->toDateString());
        $this->assertSame('DOKUMEN', $dokumen->ket_isi_unit);
        $this->assertSame(0, $dokumen->qty_unit);
        $this->assertNull($dokumen->tanggal_diterima);

        // Nama tab "JAKARTA PC " (ada spasi) disamakan dengan cabang di menu
        $this->assertSame(
            ['2025-12-04', '2026-03-27', '2026-03-30'],
            CsaShipment::where('target_sheet', 'JAKARTA PC')->orderBy('id')->get()
                ->map(fn (CsaShipment $row): string => $row->tanggal_kirim->toDateString())->all(),
        );
        $this->assertSame(5, CsaShipment::count());
    }

    public function test_reimporting_replaces_only_earlier_spreadsheet_rows_of_the_same_branch(): void
    {
        $csa = $this->shipment('SJ-CSA', 'CIREBON');
        $manual = $this->shipment('RET-001', 'CIREBON', ['source' => CsaShipment::SOURCE_MANUAL]);
        $earlier = $this->shipment('SJ-LAMA', 'CIREBON', ['source' => CsaShipment::SOURCE_SPREADSHEET]);
        $otherBranch = $this->shipment('SJ-BDG', 'BANDUNG', ['source' => CsaShipment::SOURCE_SPREADSHEET]);

        $path = $this->spreadsheet(['CIREBON' => [DataPengirimanExporter::HEADERS, $this->sheetRow(['E' => 'TOKO BARU', 'I' => 'SJ-BARU'])]]);

        $result = app(ShipmentSpreadsheetImporter::class)->import($path);

        $this->assertSame(['imported' => 1, 'replaced' => 1], $result['tabs']['CIREBON']);
        $this->assertModelMissing($earlier);
        $this->assertModelExists($csa);
        $this->assertModelExists($manual);
        $this->assertModelExists($otherBranch);

        // Tanpa opsi ganti, import ulang menambah baris
        app(ShipmentSpreadsheetImporter::class)->import($path, replaceExisting: false);
        @unlink($path);

        $this->assertSame(2, CsaShipment::where('no_sj', 'SJ-BARU')->count());
    }

    public function test_reimporting_keeps_rows_linked_by_an_admin_when_their_content_is_unchanged(): void
    {
        $path = $this->spreadsheet(['CIREBON' => [
            DataPengirimanExporter::HEADERS,
            $this->sheetRow(['E' => 'TOKO TETAP', 'I' => 'SJ-TETAP']),
            $this->sheetRow(['E' => 'TOKO UBAH', 'I' => 'SJ-UBAH']),
        ]]);
        app(ShipmentSpreadsheetImporter::class)->import($path);

        $order = TrackingOrder::withoutEvents(fn (): TrackingOrder => TrackingOrder::create(['no_sj' => 'SJ-TETAP', 'nama_dealer' => 'Toko Tetap']));
        $changedOrder = TrackingOrder::withoutEvents(fn (): TrackingOrder => TrackingOrder::create(['no_sj' => 'SJ-UBAH', 'nama_dealer' => 'Toko Ubah']));
        $sync = app(TrackingOrderShipmentSyncService::class);
        $sync->link($order, CsaShipment::where('no_sj', 'SJ-TETAP')->get());
        $sync->link($changedOrder, CsaShipment::where('no_sj', 'SJ-UBAH')->get());

        // Upload berikutnya: baris SJ-TETAP sama persis, dealer baris SJ-UBAH diganti
        $next = $this->spreadsheet(['CIREBON' => [
            DataPengirimanExporter::HEADERS,
            $this->sheetRow(['E' => 'TOKO TETAP', 'I' => 'SJ-TETAP']),
            $this->sheetRow(['E' => 'TOKO LAIN', 'I' => 'SJ-UBAH']),
        ]]);
        app(ShipmentSpreadsheetImporter::class)->import($next);
        @unlink($path);
        @unlink($next);

        $kept = CsaShipment::where('no_sj', 'SJ-TETAP')->sole();
        $this->assertSame($order->id, $kept->tracking_order_id);
        $this->assertSame(CsaShipment::LINK_ADMIN, $kept->link_source);
        $this->assertNull(CsaShipment::where('no_sj', 'SJ-UBAH')->sole()->tracking_order_id);
    }

    public function test_import_spreadsheet_action_runs_in_the_background_for_central_admins(): void
    {
        Queue::fake();
        Storage::fake('local');
        $admin = $this->centralAdmin();
        $this->actingAs($admin);

        Livewire::test(ListCsaShipments::class)
            ->callAction('importSpreadsheet', data: [
                'file' => UploadedFile::fake()->create('Update Pengiriman 2026.xlsx', 100, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('Import spreadsheet sedang diproses');

        Queue::assertPushed(ImportShipmentSpreadsheetJob::class, fn (ImportShipmentSpreadsheetJob $job): bool => $job->fileName === 'Update Pengiriman 2026.xlsx'
            && $job->replaceExisting
            && $job->userId === $admin->id
            && Storage::disk('local')->exists($job->path));

        // File berisi semua cabang, jadi admin cabang tidak bisa mengimpor
        $this->actingAs($this->branchAdmin('BANDUNG'));
        Livewire::test(ListCsaShipments::class)->assertActionHidden('importSpreadsheet');
    }

    public function test_import_job_notifies_the_uploader(): void
    {
        Storage::fake('local');
        $admin = $this->centralAdmin();
        $source = $this->spreadsheet(['BANDUNG' => [
            DataPengirimanExporter::HEADERS,
            $this->sheetRow(['E' => 'TOKO A', 'I' => 'SJ-1']),
            $this->sheetRow(['E' => 'TOKO B', 'I' => 'SJ-2']),
        ]]);
        Storage::disk('local')->put('pengiriman-imports/update.xlsx', (string) file_get_contents($source));
        @unlink($source);

        $job = new ImportShipmentSpreadsheetJob('pengiriman-imports/update.xlsx', 'Update Pengiriman.xlsx', true, $admin->id);
        $job->handle(app(ShipmentSpreadsheetImporter::class));

        $this->assertSame(2, CsaShipment::where('target_sheet', 'BANDUNG')->count());
        Storage::disk('local')->assertMissing('pengiriman-imports/update.xlsx');

        $notification = $admin->notifications()->sole();
        $this->assertSame('Import spreadsheet selesai: 2 baris', $notification->data['title']);
        $this->assertStringContainsString('BANDUNG 2', $notification->data['body']);

        $job->failed(new Exception('File rusak'));
        $this->assertContains('Import spreadsheet gagal', $admin->notifications()->get()->pluck('data.title')->all());
    }

    public function test_lookup_cache_refreshes_when_new_shipment_or_expedition_is_added(): void
    {
        $this->shipment('SJ-1', 'MEDAN', ['brand' => 'TECNO', 'nama_ekspedisi' => 'RAX']);
        $this->actingAs($this->centralAdmin());

        $page = Livewire::test(ListCsaShipments::class);
        $cabangBefore = $page->instance()->getTable()->getFilter('target_sheet')->getOptions();
        $brandBefore = $page->instance()->getTable()->getFilter('brand')->getOptions();

        $this->assertSame('MEDAN (1)', $cabangBefore['MEDAN']);
        $this->assertSame(['TECNO' => 'TECNO'], $brandBefore);

        $this->shipment('SJ-2', 'MEDAN', ['brand' => 'ITEL', 'nama_ekspedisi' => 'EKSPEDISI BARU MEDAN']);
        Expedition::create(['name' => 'KILAT EXPRESS', 'code' => 'KILAT', 'is_active' => true]);

        $pageAfter = Livewire::test(ListCsaShipments::class);
        $cabangAfter = $pageAfter->instance()->getTable()->getFilter('target_sheet')->getOptions();
        $brandAfter = $pageAfter->instance()->getTable()->getFilter('brand')->getOptions();
        $medanEkspedisi = ShipmentOptions::ekspedisi('MEDAN');

        $this->assertSame('MEDAN (2)', $cabangAfter['MEDAN']);
        $this->assertSame(['ITEL' => 'ITEL', 'TECNO' => 'TECNO'], $brandAfter);
        $this->assertArrayHasKey('EKSPEDISI BARU MEDAN', $medanEkspedisi);
        $this->assertArrayHasKey('KILAT EXPRESS', $medanEkspedisi);
    }

    public function test_concurrent_inline_and_modal_edits_on_different_columns_do_not_overwrite_each_other(): void
    {
        $shipment = $this->shipment('SJ-CONC', 'CIREBON', [
            'nama_ekspedisi' => null,
            'no_resi_awb' => null,
            'biaya_kirim' => null,
        ]);
        Expedition::create(['name' => 'RAX', 'code' => 'RAX', 'is_active' => true]);

        $adminA = $this->centralAdmin();
        $adminB = $this->centralAdmin();

        // Admin A & Admin B membuka tabel bersamaan
        $this->actingAs($adminA);
        $sessionA = Livewire::test(ListCsaShipments::class);

        $this->actingAs($adminB);
        $sessionB = Livewire::test(ListCsaShipments::class);

        // Admin A mengisi ekspedisi & no resi lewat tabel inline
        $this->actingAs($adminA);
        $sessionA
            ->call('updateTableColumnState', 'nama_ekspedisi', (string) $shipment->getKey(), 'RAX')
            ->call('updateTableColumnState', 'no_resi_awb', (string) $shipment->getKey(), 'RESI-ADMIN-A');

        // Di saat bersamaan Admin B mengisi biaya kirim & status pengiriman lewat tabel inline
        $this->actingAs($adminB);
        $sessionB
            ->call('updateTableColumnState', 'biaya_kirim', (string) $shipment->getKey(), '75000')
            ->call('updateTableColumnState', 'status_pengiriman', (string) $shipment->getKey(), 'ON DELIVERY');

        $shipment->refresh();
        $this->assertSame('RAX', $shipment->nama_ekspedisi);
        $this->assertSame('RESI-ADMIN-A', $shipment->no_resi_awb);
        $this->assertEquals(75000, (float) $shipment->biaya_kirim);
        $this->assertSame('ON DELIVERY', $shipment->status_pengiriman);

        // Admin A membuka modal "Lengkapi" (saat itu tanggal_diterima masih null), sementara Admin B
        // mengisi tanggal_diterima = 2026-09-10 sebelum Admin A sempat menekan Simpan.
        $this->actingAs($adminA);
        $modalSessionA = Livewire::test(ListCsaShipments::class)
            ->mountAction(TestAction::make('edit')->table($shipment));

        $this->actingAs($adminB);
        Livewire::test(ListCsaShipments::class)
            ->call('updateTableColumnState', 'tanggal_diterima', (string) $shipment->getKey(), '2026-09-10');

        // Admin A hanya mengubah qty_koli di modal lalu simpan -> tanggal_diterima milik Admin B tidak terhapus!
        $this->actingAs($adminA);
        $modalSessionA
            ->setActionData(['qty_koli' => 4])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $shipment->refresh();
        $this->assertSame(4, $shipment->qty_koli);
        $this->assertSame('2026-09-10', $shipment->tanggal_diterima?->toDateString());
        $this->assertSame('RESI-ADMIN-A', $shipment->no_resi_awb);
    }

    public function test_reset_data_action_requires_super_admin_password_and_confirmation(): void
    {
        $import = $this->import();
        $csa = $this->shipment('SJ-CSA', 'CIREBON', ['csa_import_id' => $import->id, 'source' => CsaShipment::SOURCE_CSA]);
        $to = $this->shipment('2601000002-01', 'JAKARTA PIK', ['csa_import_id' => $import->id, 'source' => CsaShipment::SOURCE_TO]);
        $sheet = $this->shipment('SJ-SHEET', 'BANDUNG', ['source' => CsaShipment::SOURCE_SPREADSHEET]);

        // Admin cabang dan user non-super-admin tidak bisa melihat atau menjalankan Reset Data
        $this->actingAs($this->branchAdmin('BANDUNG'));
        Livewire::test(ListCsaShipments::class)->assertActionHidden('resetData');

        $staffRole = Role::firstOrCreate(['name' => 'staff_pusat', 'guard_name' => 'web']);
        $staffRole->givePermissionTo($this->permissions());
        $staffUser = User::factory()->create(['password' => 'staffpass']);
        $staffUser->assignRole($staffRole);
        $this->actingAs($staffUser);
        Livewire::test(ListCsaShipments::class)->assertActionHidden('resetData');

        // Super admin login
        $superAdmin = $this->centralAdmin();
        $this->actingAs($superAdmin);

        // Saat belum ada password reset di DB, super admin langsung menetapkannya tanpa password akun login
        Livewire::test(ListCsaShipments::class)
            ->assertActionVisible('resetData')
            ->callAction('resetData', data: [
                'new_password' => 'resetbaru1',
                'new_password_confirmation' => 'resetbaru1',
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('Password Reset tersimpan');

        $this->assertTrue(AppSetting::hasDataPengirimanResetPassword());
        $this->assertSame(3, CsaShipment::count());

        // Super admin dengan password salah atau konfirmasi salah ditolak dan data tetap utuh
        Livewire::test(ListCsaShipments::class)
            ->assertActionVisible('resetData')
            ->callAction('resetData', data: [
                'scope' => 'all',
                'confirmation' => 'salah',
                'password' => 'password-salah',
            ])
            ->assertHasFormErrors(['confirmation', 'password']);

        $this->assertSame(3, CsaShipment::count());

        // Reset khusus Realisasi TO: hanya baris TO yang terhapus
        Livewire::test(ListCsaShipments::class)
            ->callAction('resetData', data: [
                'scope' => 'to',
                'confirmation' => 'RESET',
                'password' => 'resetbaru1',
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('Reset Data Pengiriman berhasil');

        $this->assertModelMissing($to);
        $this->assertModelExists($csa);
        $this->assertModelExists($sheet);
        $this->assertModelExists($import);

        // Ubah password reset lewat toggle di modal resetData (tombol berubah jadi "Simpan Password", bukan "Ya, Reset Data")
        $toggleModal = Livewire::test(ListCsaShipments::class)
            ->mountAction('resetData')
            ->set('mountedActions.0.data.manage_password', true);
        $partialHtml = $toggleModal->effects['partials']['action-modals.0'] ?? '';
        $this->assertStringContainsString('Simpan Password', $partialHtml);
        $this->assertStringNotContainsString('Ya, Reset Data', $partialHtml);

        Livewire::test(ListCsaShipments::class)
            ->callAction('resetData', data: [
                'manage_password' => true,
                'current_reset_password' => 'password-salah',
                'new_password' => 'resetbaru2',
                'new_password_confirmation' => 'resetbaru2',
            ])
            ->assertHasFormErrors(['current_reset_password']);

        Livewire::test(ListCsaShipments::class)
            ->callAction('resetData', data: [
                'manage_password' => true,
                'current_reset_password' => 'resetbaru1',
                'new_password' => 'resetbaru2',
                'new_password_confirmation' => 'resetbaru2',
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('Password Reset tersimpan');

        // Password lama tidak berlaku lagi
        Livewire::test(ListCsaShipments::class)
            ->callAction('resetData', data: [
                'scope' => 'all',
                'confirmation' => 'RESET',
                'password' => 'resetbaru1',
            ])
            ->assertHasFormErrors(['password']);

        // Reset semua beserta riwayat Upload CSA memakai password baru
        Livewire::test(ListCsaShipments::class)
            ->callAction('resetData', data: [
                'scope' => 'all',
                'reset_imports' => true,
                'confirmation' => 'RESET',
                'password' => 'resetbaru2',
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('Reset Data Pengiriman berhasil');

        $this->assertSame(0, CsaShipment::count());
        $this->assertSame(0, CsaImport::count());

        // Jika permission ResetDataPengiriman dimatikan di Role & Permission, fitur Reset hilang untuk super_admin sekalipun
        $superAdmin->roles()->first()?->revokePermissionTo('ResetDataPengiriman');
        $superAdmin->forgetCachedPermissions();
        Livewire::test(ListCsaShipments::class)->assertActionHidden('resetData');
    }

    private function import(): CsaImport
    {
        return CsaImport::create([
            'user_id' => User::factory()->create()->id,
            'file_name' => 'laporan.xlsx',
            'file_path' => '/tmp/laporan.xlsx',
            'status' => 'completed',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function shipment(string $noSj, string $cabang, array $attributes = []): CsaShipment
    {
        return CsaShipment::create(array_merge([
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => $noSj,
            'badan_usaha' => 'PT Media Selular Indonesia',
            'kode_gudang' => 'G-'.$cabang,
            'target_sheet' => $cabang,
            'tujuan_dealer' => 'TOKO '.$noSj,
            'tanggal_kirim' => '2026-09-02',
            'total_nominal_sj' => 1000000,
            'qty_unit' => 1,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function parsedItem(string $noSj, array $overrides = []): array
    {
        return array_merge([
            'no_sj' => $noSj, 'no_trans' => null, 'no_so' => null,
            'tanggal_order' => '2026-09-01', 'tanggal_kirim' => '2026-09-02',
            'badan_usaha' => 'PT Media Selular Indonesia', 'kode_gudang' => 'GMCRB', 'nama_gudang' => 'CIREBON',
            'target_sheet' => 'CIREBON', 'tujuan_dealer' => 'TOKO '.$noSj, 'alamat_kirim' => null, 'nama_kota' => 'CIREBON',
            'brand' => 'ITEL', 'reff_note' => null, 'total_nominal_sj' => 1000000, 'qty_unit' => 1, 'qty_koli' => 0,
            'berat' => 0, 'ketentuan_biaya_kirim' => null, 'nama_ekspedisi' => null, 'no_resi_awb' => null,
            'biaya_kirim' => null, 'status_pembayaran' => null, 'status_pengiriman' => null, 'ket_isi_unit' => '1x ITEL',
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function fakeParser(array $items): void
    {
        $this->mock(CsaExcelParserService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('parseAndAggregate')
            ->andReturn([
                'total_raw_rows' => count($items),
                'total_shipments' => count($items),
                'by_sheet' => [],
                'shipments' => $items,
            ]));
    }

    /**
     * File .xlsx dengan satu tab per cabang; baris pertama tiap tab biasanya header spreadsheet.
     *
     * @param  array<string, list<array<int, mixed>>>  $tabs
     */
    private function spreadsheet(array $tabs): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('pengiriman_').'.xlsx';
        $dateStyle = (new Style)->setFormat('dd/mm/yyyy');

        $writer = new Writer;
        $writer->openToFile($path);

        foreach (array_keys($tabs) as $index => $name) {
            if ($index > 0) {
                $writer->addNewSheetAndMakeItCurrent();
            }

            $writer->getCurrentSheet()->setName($name);

            foreach ($tabs[$name] as $values) {
                $writer->addRow(Row::fromValuesWithStyles($values, null, [0 => $dateStyle, 1 => $dateStyle, 20 => $dateStyle]));
            }
        }

        $writer->close();

        return $path;
    }

    /**
     * Satu baris spreadsheet (kolom A–Y) dari nilai per huruf kolom.
     *
     * @param  array<string, mixed>  $cells
     * @return list<mixed>
     */
    private function sheetRow(array $cells): array
    {
        $row = array_fill(0, 25, null);

        foreach ($cells as $column => $value) {
            $row[ord($column) - ord('A')] = $value;
        }

        return $row;
    }

    private function centralAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        $role->givePermissionTo($this->permissions());

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function branchAdmin(string $cabang): User
    {
        $role = Role::firstOrCreate(['name' => 'admin_cabang', 'guard_name' => 'web']);
        $role->givePermissionTo($this->permissions());

        $user = User::factory()->create(['cabang' => $cabang]);
        $user->assignRole(Role::firstOrCreate(['name' => 'panel_user', 'guard_name' => 'web']), $role);

        return $user;
    }

    /**
     * @return list<string>
     */
    private function permissions(): array
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        return self::PERMISSIONS;
    }

    public function test_tujuan_dealer_filter_scopes_data_pengiriman_and_supports_search(): void
    {
        $admin = $this->centralAdmin();
        $this->actingAs($admin);

        $atlantis = $this->shipment('SJ-ATL-01', 'CIREBON', [
            'tujuan_dealer' => 'CV. ATLANTIS JAYA PRATAMA',
        ]);
        $depo = $this->shipment('SJ-DEP-01', 'JAKARTA', [
            'tujuan_dealer' => 'DEPO SEMARANG',
        ]);
        $other = $this->shipment('SJ-OTH-01', 'BANDUNG', [
            'tujuan_dealer' => 'TOKO BINTANG SELULAR',
        ]);

        $this->assertSame(
            ['CV. ATLANTIS JAYA PRATAMA' => 'CV. ATLANTIS JAYA PRATAMA'],
            DataPengirimanTable::dealerOptions('atlantis'),
        );

        Livewire::test(ListCsaShipments::class)
            ->assertCanSeeTableRecords([$atlantis, $depo, $other])
            ->assertSeeHtml('Filter Tujuan / Dealer')
            ->assertDontSeeHtml('Urutkan A → Z')
            ->call('applyDealerHeaderFilter', ['CV. ATLANTIS JAYA PRATAMA', 'DEPO SEMARANG'])
            ->assertCanSeeTableRecords([$atlantis, $depo])
            ->assertCanNotSeeTableRecords([$other])
            ->sortTable('tujuan_dealer', 'desc')
            ->assertCanSeeTableRecords([$depo, $atlantis], inOrder: true)
            ->sortTable('tujuan_dealer', 'asc')
            ->assertCanSeeTableRecords([$atlantis, $depo], inOrder: true)
            ->call('applyDealerHeaderFilter', [])
            ->assertCanSeeTableRecords([$atlantis, $depo, $other]);
    }

    public function test_depot_workbook_keeps_rows_with_same_sj_number_in_different_badan_usaha_separate(): void
    {
        $path = $this->spreadsheet([
            'CIREBON' => [
                DataPengirimanExporter::HEADERS,
                $this->sheetRow(['B' => '20/10/2026', 'C' => 'PT. MEDIA SELULAR INDONESIA', 'D' => 'CIREBON', 'E' => 'LEVI CELL', 'I' => '2610009100', 'J' => 8175000, 'L' => 2]),
                $this->sheetRow(['B' => '20/10/2026', 'C' => 'CV. TOP SELULAR', 'D' => 'CIREBON', 'E' => 'PULSA PERSADA', 'I' => '2610009100', 'J' => 4027000, 'L' => 1]),
            ],
        ]);

        $result = app(CsaExcelParserService::class)->parseAndAggregate($path);
        @unlink($path);

        $this->assertSame(2, $result['total_shipments']);
        $byIssuer = collect($result['shipments'])->keyBy('badan_usaha');
        $this->assertSame(8175000.0, (float) $byIssuer['PT. MEDIA SELULAR INDONESIA']['total_nominal_sj']);
        $this->assertSame('LEVI CELL', $byIssuer['PT. MEDIA SELULAR INDONESIA']['tujuan_dealer']);
        $this->assertSame(4027000.0, (float) $byIssuer['CV. TOP SELULAR']['total_nominal_sj']);
        $this->assertSame('PULSA PERSADA', $byIssuer['CV. TOP SELULAR']['tujuan_dealer']);
    }
}
