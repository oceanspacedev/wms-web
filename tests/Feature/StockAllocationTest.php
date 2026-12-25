<?php

namespace Tests\Feature;

use App\Filament\Resources\StockAllocations\Pages\ListStockAllocations;
use App\Filament\Resources\StockAllocations\Pages\ViewStockAllocation;
use App\Filament\Resources\StockAllocations\RelationManagers\LinesRelationManager;
use App\Filament\Resources\StockAllocations\RelationManagers\MutationsRelationManager;
use App\Filament\Resources\StockAllocations\RelationManagers\TransfersRelationManager;
use App\Filament\Resources\StockAllocations\StockAllocationResource;
use App\Models\BadanUsaha;
use App\Models\StockAllocation;
use App\Models\StockAllocationLine;
use App\Models\StockAllocationTransfer;
use App\Models\StockMutation;
use App\Models\User;
use App\Services\StockAllocationExporter;
use App\Services\StockAllocationService;
use App\Services\StockMutationExporter;
use App\Services\StockMutationService;
use App\Services\XlsxReader;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StockAllocationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Jawa Barat, 1 SKU:
     * - GTBDG stok 10, laku 10/hari (DOS 1)  → butuh 290 untuk 30 hari
     * - GTKRW stok 50, laku 2/hari (DOS 25)  → butuh 10
     * - GTC   stok 400, laku 1/hari (DOS 400) → lebih 370
     * - GTTSK stok 20, tidak ada penjualan   → lebih 20
     * Jawa Tengah GTSMG stok 5, laku 1/hari → butuh 25 (tidak boleh diambil dari Jawa Barat).
     * Gudang retur tidak ikut dihitung.
     *
     * @return list<list<mixed>>
     */
    private function dataRows(): array
    {
        $row = fn (string $gudang, string $region, string $keterangan, int $qty, string $sku = '50001'): array => [
            $gudang, $region, 'REALME', 'NOTE 80 4GB 64GB', 'GLACIER BLUE', 'WJ', $keterangan, $qty, $sku, 'HP REALME NOTE 80 4GB 64GB GLACIER BLUE WJ',
        ];

        return [
            ['GUDANG', 'REGION', 'BRAND', 'TYPE', 'WARNA', 'PRODUK_CEK', 'KETERANGAN', 'QTY', 'KODE_SKU', 'NAMA_BARANG'],
            $row('GTBDG', 'JAWA BARAT', 'STOCK', 10),
            $row('GTBDG', 'JAWA BARAT', 'ST 30 HARI GS', 300),
            $row('GTKRW', 'JAWA BARAT', 'STOCK', 50),
            $row('GTKRW', 'JAWA BARAT', 'ST 30 HARI GS', 60),
            $row('GTC', 'JAWA BARAT', 'STOCK', 400),
            $row('GTC', 'JAWA BARAT', 'ST 30 HARI GS', 30),
            $row('GTTSK', 'JAWA BARAT', 'STOCK', 20),
            $row('GTSMG', 'JAWA TENGAH', 'STOCK', 5),
            $row('GTSMG', 'JAWA TENGAH', 'ST 30 HARI GS', 30),
            $row('GTKK CRB', 'RETUR', 'STOCK', 100),
        ];
    }

    private function allocate(int $targetDos = 30, int $minTransfer = 2): StockAllocation
    {
        $path = $this->workbook(['Parameter' => [['Target Coverage', 30]], 'Data' => $this->dataRows()]);

        try {
            return app(StockAllocationService::class)->import($path, 'DOS Oktober', 'DOS Oktober.xlsx', $targetDos, $minTransfer, null);
        } finally {
            @unlink($path);
        }
    }

    private function transfer(StockAllocation $allocation, string $from, string $to): StockAllocationTransfer
    {
        return $allocation->transfers()->where('from_warehouse', $from)->where('to_warehouse', $to)->sole();
    }

    public function test_critical_warehouse_is_filled_from_overstocked_warehouses_in_the_same_region(): void
    {
        $allocation = $this->allocate();

        $this->assertSame(20, $this->transfer($allocation, 'GTTSK', 'GTBDG')->qty);
        $this->assertSame(270, $this->transfer($allocation, 'GTC', 'GTBDG')->qty);
        $this->assertSame(10, $this->transfer($allocation, 'GTC', 'GTKRW')->qty);
        $this->assertSame(3, $allocation->transfer_count);
        $this->assertSame(300, $allocation->transfer_qty);

        // Kebutuhan PO 290 + 10 + 25 = 325; yang tersisa hanya Jawa Tengah karena transfer tidak lintas region
        $this->assertSame(325, $allocation->po_qty_before);
        $this->assertSame(25, $allocation->po_qty_after);
        $this->assertSame(5, $allocation->warehouse_count);
        $this->assertFalse($allocation->lines()->where('region', 'RETUR')->exists());

        $bandung = $allocation->lines()->where('warehouse', 'GTBDG')->sole();
        $this->assertSame('critical', $bandung->status);
        $this->assertEqualsWithDelta(1.0, $bandung->dos_before, 0.01);
        $this->assertEqualsWithDelta(30.0, $bandung->dos_after, 0.01);
        $this->assertSame(0, $bandung->po_qty);

        // Gudang pengirim tetap menyisakan stok di atas target 30 hari
        $cirebon = $allocation->lines()->where('warehouse', 'GTC')->sole();
        $this->assertSame('overstock', $cirebon->status);
        $this->assertSame(280, $cirebon->transfer_out);
        $this->assertEqualsWithDelta(120.0, $cirebon->dos_after, 0.01);

        $this->assertSame('no_sales', $allocation->lines()->where('warehouse', 'GTTSK')->sole()->status);
        $this->assertSame('warning', $allocation->lines()->where('warehouse', 'GTKRW')->sole()->status);
        $this->assertSame(25, $allocation->lines()->where('warehouse', 'GTSMG')->sole()->po_qty);
    }

    public function test_transfers_below_the_minimum_quantity_are_not_suggested(): void
    {
        $allocation = $this->allocate(minTransfer: 25);

        // 20 unit dari GTTSK dan kebutuhan 10 unit GTKRW di bawah minimal 25 unit
        $this->assertSame(1, $allocation->transfer_count);
        $this->assertSame(290, $this->transfer($allocation, 'GTC', 'GTBDG')->qty);
        $this->assertSame(10 + 25, $allocation->po_qty_after);
    }

    public function test_rejected_and_changed_transfers_update_the_remaining_po(): void
    {
        $allocation = $this->allocate();
        $service = app(StockAllocationService::class);

        $service->decide($allocation, [$this->transfer($allocation, 'GTC', 'GTBDG')], StockAllocationTransfer::STATUS_REJECTED, null);
        $allocation->refresh();

        $this->assertSame(2, $allocation->transfer_count);
        $this->assertSame(30, $allocation->transfer_qty);
        $this->assertSame(25 + 270, $allocation->po_qty_after);

        $toKarawang = $this->transfer($allocation, 'GTC', 'GTKRW');
        $service->changeQty($toKarawang, 4, null);

        $this->assertSame(StockAllocationTransfer::STATUS_APPROVED, $toKarawang->refresh()->status);
        $this->assertSame(10, $toKarawang->suggested_qty);
        $this->assertSame(25 + 270 + 6, $allocation->refresh()->po_qty_after);
    }

    public function test_file_without_the_required_columns_is_rejected(): void
    {
        $path = $this->workbook(['Sheet1' => [['NAMA', 'ALAMAT'], ['A', 'B']]]);

        try {
            $this->expectException(RuntimeException::class);
            app(StockAllocationService::class)->read($path);
        } finally {
            @unlink($path);
        }
    }

    public function test_upload_calculates_and_opens_the_result(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Create:StockAllocation']);
        $badanUsaha = BadanUsaha::query()->where('is_active', true)->orderBy('id')->firstOrFail();
        $path = $this->workbook(['Data' => $this->dataRows()]);

        Livewire::test(ListStockAllocations::class)
            ->callAction('upload', data: [
                'badan_usaha_id' => $badanUsaha->id,
                'file' => UploadedFile::fake()->createWithContent('DOS Oktober.xlsx', (string) file_get_contents($path)),
                'target_dos' => 30,
                'min_transfer_qty' => 2,
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('Alokasi selesai dihitung')
            ->assertRedirect();

        @unlink($path);

        $allocation = StockAllocation::sole();
        $this->assertSame('DOS Oktober', $allocation->name);
        $this->assertSame($badanUsaha->id, $allocation->badan_usaha_id);
        $this->assertSame(300, $allocation->transfer_qty);
        $this->assertSame([], Storage::disk('local')->allFiles('stock-allocation-imports'));

        Livewire::test(ListStockAllocations::class)
            ->assertSee('Lihat Detail')
            ->assertSee($badanUsaha->nama)
            ->filterTable('badan_usaha_id', $badanUsaha->id)
            ->assertCanSeeTableRecords([$allocation]);

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertSee($badanUsaha->nama);
    }

    public function test_upload_is_hidden_without_create_permission(): void
    {
        $this->actingAsAdmin(['ViewAny:StockAllocation']);

        Livewire::test(ListStockAllocations::class)->assertActionHidden('upload');
    }

    public function test_detail_page_shows_summary_and_transfers_can_be_approved(): void
    {
        $allocation = $this->allocate();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation']);

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertOk()
            ->assertSee('5 gudang · 1 SKU · target stok cukup 30 hari')
            // Kartu ringkasan tidak ada lagi; angka totalnya ada di daftar Alokasi Stok
            ->assertDontSee(['PO Awal', 'Sisa PO', '325 unit'])
            ->assertSeeLivewire(TransfersRelationManager::class)
            // Nama file yang panjang tidak ditampilkan di header detail
            ->assertDontSee('DOS Oktober');

        $transfer = $this->transfer($allocation, 'GTC', 'GTBDG');

        Livewire::test(TransfersRelationManager::class, ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class])
            ->assertCanSeeTableRecords($allocation->transfers)
            ->assertSee([
                'GTC → GTBDG',
                'Sebelum → sesudah',
                'GTC 400 → 120 hari · GTBDG 1 → 30 hari',
                'GTTSK Tidak laku · GTBDG 1 → 30 hari',
                'GTC 400 → 120 hari · GTKRW 25 → 30 hari',
            ])
            ->assertSee('3 saran · 3 belum disetujui')
            ->callAction(TestAction::make('approve')->table($transfer))
            ->assertDispatched('stock-allocation-updated');

        $this->assertSame(StockAllocationTransfer::STATUS_APPROVED, $transfer->refresh()->status);

        Livewire::test(LinesRelationManager::class, ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class])
            ->assertCanSeeTableRecords($allocation->lines)
            ->assertSee('5 baris · 2 kritis · 1 perlu PO')
            ->assertSee('target 30 hari')
            ->filterTable('needs_po')
            ->assertCanSeeTableRecords($allocation->lines()->where('po_qty', '>', 0)->get())
            ->assertCanNotSeeTableRecords($allocation->lines()->where('po_qty', 0)->get());
    }

    public function test_quick_actions_switch_to_a_menu_after_a_transfer_decision(): void
    {
        $allocation = $this->allocate();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation']);
        $transfer = $this->transfer($allocation, 'GTC', 'GTKRW');
        $buttons = ['aria-label="Setujui"', 'aria-label="Ubah Qty"', 'aria-label="Tolak"'];

        Livewire::test(TransfersRelationManager::class, ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class])
            ->filterTable('to_warehouse', 'GTKRW')
            ->assertSeeHtmlInOrder($buttons)
            ->callAction(TestAction::make('reject')->table($transfer))
            ->assertSee('GTC 400 → 130 hari · GTKRW 25 → 25 hari')
            ->assertDontSeeHtml($buttons)
            ->assertSee('Batalkan Keputusan')
            ->callAction(TestAction::make('reset')->table($transfer))
            ->assertSee('GTC 400 → 120 hari · GTKRW 25 → 30 hari')
            ->assertSeeHtmlInOrder($buttons)
            ->callAction(TestAction::make('approve')->table($transfer))
            ->assertDontSeeHtml($buttons)
            ->assertSee('Batalkan Keputusan');

        $this->assertSame(StockAllocationTransfer::STATUS_APPROVED, $transfer->refresh()->status);
    }

    public function test_transfers_cannot_be_approved_without_update_permission(): void
    {
        $allocation = $this->allocate();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation']);
        $transfer = $this->transfer($allocation, 'GTC', 'GTBDG');

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertActionHidden('approveAll')
            ->assertActionHidden('createMutations')
            ->assertActionVisible('export');

        Livewire::test(TransfersRelationManager::class, ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class])
            ->assertActionHidden(TestAction::make('approve')->table($transfer))
            ->assertDontSeeHtml(['aria-label="Setujui"', 'aria-label="Ubah Qty"', 'aria-label="Tolak"'])
            ->mountAction(TestAction::make('explain')->table($transfer))
            ->assertMountedActionModalSee([
                'Pengirim',
                'Penerima',
                'GTC',
                'GTBDG',
                'Kirim 270 unit',
                'Target buffer 30 hari',
                'Total terjual (30 hari)',
                '300 unit',
                '10 / hari',
                'Dikirim ke',
                '2 gudang · 280 unit',
                '→ GTBDG',
                '→ GTKRW',
                'Diterima dari',
                '2 gudang · 290 unit',
                '← GTC',
                '← GTTSK',
            ]);
    }

    public function test_recalculate_uses_the_new_parameters(): void
    {
        $allocation = $this->allocate();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation']);

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->callAction('recalculate', data: ['target_dos' => 30, 'min_transfer_qty' => 25])
            ->assertHasNoFormErrors();

        $allocation->refresh();
        $this->assertSame(25, $allocation->min_transfer_qty);
        $this->assertSame(1, $allocation->transfer_count);
    }

    public function test_export_contains_transfers_lines_and_po(): void
    {
        $allocation = $this->allocate();
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('alokasi_').'.xlsx';

        app(StockAllocationExporter::class)->write($allocation, $path);

        $reader = new XlsxReader;
        $strings = $reader->sharedStrings($path);
        $sheets = $reader->sheets($path);
        $count = fn (string $sheet): int => iterator_count($reader->iterateRows($path, $sheets[$sheet], $strings)) - 1;

        $this->assertSame(['Saran Transfer', 'Per Gudang', 'Rekomendasi PO'], array_keys($sheets));
        $this->assertSame(3, $count('Saran Transfer'));
        $this->assertSame(StockAllocationLine::count(), $count('Per Gudang'));
        $this->assertSame(1, $count('Rekomendasi PO'));

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        foreach (['xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml'] as $sheetXml) {
            $xml = (string) $zip->getFromName($sheetXml);
            $this->assertStringContainsString('<cols>', $xml);
            $this->assertStringContainsString('ySplit="1"', $xml);
            $this->assertStringContainsString('<autoFilter', $xml);
        }
        $zip->close();

        @unlink($path);
    }

    public function test_approved_transfers_become_one_mutation_document_per_route_and_are_locked(): void
    {
        $allocation = $this->allocate();
        $service = app(StockAllocationService::class);
        $service->decide($allocation, [$this->transfer($allocation, 'GTC', 'GTBDG'), $this->transfer($allocation, 'GTC', 'GTKRW')], StockAllocationTransfer::STATUS_APPROVED, null);

        $mutations = app(StockMutationService::class)->createFromApproved($allocation, null);

        // Yang belum disetujui (GTTSK → GTBDG) tidak ikut
        $this->assertSame(['GTC → GTBDG', 'GTC → GTKRW'], $mutations->map(fn (StockMutation $m): string => $m->from_warehouse.' → '.$m->to_warehouse)->sort()->values()->all());
        $this->assertSame(['MUT-'.now()->format('ym').'-001', 'MUT-'.now()->format('ym').'-002'], $mutations->pluck('number')->sort()->values()->all());
        $this->assertSame(270, (int) StockMutation::where('to_warehouse', 'GTBDG')->sole()->items()->sum('qty'));
        $this->assertNull($this->transfer($allocation, 'GTTSK', 'GTBDG')->stock_mutation_id);

        // Saran yang sudah masuk dokumen tidak bisa diubah lagi
        $locked = $this->transfer($allocation, 'GTC', 'GTBDG');
        $service->decide($allocation, [$locked], StockAllocationTransfer::STATUS_REJECTED, null);
        $this->assertSame(StockAllocationTransfer::STATUS_APPROVED, $locked->refresh()->status);
        $this->expectException(RuntimeException::class);
        $service->changeQty($locked, 5, null);
    }

    public function test_mutation_is_shipped_then_received_and_a_difference_is_flagged(): void
    {
        $allocation = $this->allocate();
        app(StockAllocationService::class)->decide($allocation, [$this->transfer($allocation, 'GTC', 'GTBDG')], StockAllocationTransfer::STATUS_APPROVED, null);
        $mutation = app(StockMutationService::class)->createFromApproved($allocation, null)->sole();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation']);

        $page = ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class];

        Livewire::test(MutationsRelationManager::class, $page)
            ->assertCanSeeTableRecords([$mutation])
            ->assertSee(['1 dokumen · 1 disiapkan', 'Lihat Isi', 'GTC → GTBDG'])
            ->assertActionHidden(TestAction::make('receive')->table($mutation))
            ->callAction(TestAction::make('ship')->table($mutation), data: ['shipped_via' => 'mobil gudang'])
            ->assertNotified('Dokumen '.$mutation->number.' ditandai dikirim');

        $mutation->refresh();
        $this->assertSame(StockMutation::STATUS_SHIPPED, $mutation->status);
        $this->assertSame('mobil gudang', $mutation->shipped_via);

        $item = $mutation->items()->sole();

        Livewire::test(MutationsRelationManager::class, $page)
            ->assertSee('1 dokumen · 1 dikirim')
            ->callAction(TestAction::make('receive')->table($mutation), data: [
                'items' => [['id' => $item->id, 'product_name' => $item->product_name, 'qty' => 270, 'received_qty' => 268]],
                'received_note' => '2 unit dus penyok',
            ])
            ->assertHasNoFormErrors()
            ->assertSee(['1 dokumen · 1 diterima', 'Diterima, ada selisih']);

        $mutation->refresh()->load('items');
        $this->assertSame(StockMutation::STATUS_RECEIVED, $mutation->status);
        $this->assertSame(268, $mutation->items->sole()->received_qty);
        $this->assertTrue($mutation->hasDifference());
    }

    public function test_mutation_search_matches_both_warehouses_and_distinguishes_empty_results(): void
    {
        $allocation = $this->allocate();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation']);
        $page = ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class];

        Livewire::test(MutationsRelationManager::class, $page)
            ->assertSee('Belum ada dokumen mutasi');

        app(StockAllocationService::class)->decide($allocation, [$this->transfer($allocation, 'GTC', 'GTBDG')], StockAllocationTransfer::STATUS_APPROVED, null);
        $mutation = app(StockMutationService::class)->createFromApproved($allocation, null)->sole();

        Livewire::test(MutationsRelationManager::class, $page)
            ->searchTable('GTC')
            ->assertCanSeeTableRecords([$mutation])
            ->searchTable('GTBDG')
            ->assertCanSeeTableRecords([$mutation])
            ->searchTable('GTKRW')
            ->assertCanNotSeeTableRecords([$mutation])
            ->assertSee('Dokumen tidak ditemukan')
            ->searchTable('')
            ->filterTable('status', StockMutation::STATUS_RECEIVED)
            ->assertSee('Dokumen tidak ditemukan');
    }

    public function test_partial_approval_prioritizes_document_creation_and_keeps_approval_available(): void
    {
        $allocation = $this->allocate();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation']);
        app(StockAllocationService::class)->decide($allocation, [$this->transfer($allocation, 'GTC', 'GTBDG')], StockAllocationTransfer::STATUS_APPROVED, null);

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertSeeInOrder(['Buat Dokumen Mutasi', 'Lainnya', 'Setujui Semua Saran'])
            ->mountAction('approveAll')
            ->assertMountedActionModalSee('2 saran transfer');
    }

    public function test_detail_page_creates_mutation_documents_and_blocks_recalculation(): void
    {
        $allocation = $this->allocate();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation']);

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertActionHidden('createMutations');

        app(StockAllocationService::class)->decide($allocation, $allocation->transfers, StockAllocationTransfer::STATUS_APPROVED, null);

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertActionVisible('createMutations')
            ->callAction('createMutations')
            ->assertNotified('3 dokumen mutasi dibuat')
            ->assertRedirect(StockAllocationResource::getUrl('view', ['record' => $allocation, 'relation' => 2]));

        $this->assertSame(3, $allocation->mutations()->count());

        Livewire::test(TransfersRelationManager::class, ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class])
            ->assertSee('Penjelasan Hitungan')
            ->assertDontSee(['Ubah Qty', 'Batalkan Keputusan'])
            ->assertDontSeeHtml(['aria-label="Setujui"', 'aria-label="Ubah Qty"', 'aria-label="Tolak"']);

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertActionHidden('createMutations')
            ->assertActionHidden('recalculate');
    }

    public function test_changed_qty_cannot_exceed_the_stock_the_source_has_left(): void
    {
        $allocation = $this->allocate();
        $service = app(StockAllocationService::class);
        // GTC stok 400 sudah dipakai 270 ke GTBDG, jadi ke GTKRW maksimal 130
        $toKarawang = $this->transfer($allocation, 'GTC', 'GTKRW');

        $this->assertSame(130, $service->availableQty($toKarawang));

        try {
            $service->changeQty($toKarawang, 200, null);
            $this->fail('Qty melebihi stok gudang pengirim seharusnya ditolak');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('tinggal 130 unit', $exception->getMessage());
        }

        $this->assertSame(10, $toKarawang->refresh()->qty);

        $service->changeQty($toKarawang, 130, null);
        $this->assertSame(0, $allocation->lines()->where('warehouse', 'GTC')->sole()->stockAfter());
    }

    public function test_rejected_transfer_cannot_be_used_again_once_its_stock_went_to_another_transfer(): void
    {
        $allocation = $this->allocate();
        $service = app(StockAllocationService::class);
        $toBandung = $this->transfer($allocation, 'GTC', 'GTBDG');

        $service->decide($allocation, [$toBandung], StockAllocationTransfer::STATUS_REJECTED, null);
        $service->changeQty($this->transfer($allocation, 'GTC', 'GTKRW'), 300, null);

        $this->expectException(RuntimeException::class);

        try {
            $service->decide($allocation, [$toBandung->refresh()], StockAllocationTransfer::STATUS_APPROVED, null);
        } finally {
            $this->assertSame(StockAllocationTransfer::STATUS_REJECTED, $toBandung->refresh()->status);
            $this->assertGreaterThanOrEqual(0, $allocation->lines()->where('warehouse', 'GTC')->sole()->stockAfter());
        }
    }

    public function test_detail_page_limits_changed_qty_and_explains_a_refused_approval(): void
    {
        $allocation = $this->allocate();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation']);
        $page = ['ownerRecord' => $allocation, 'pageClass' => ViewStockAllocation::class];
        $toBandung = $this->transfer($allocation, 'GTC', 'GTBDG');
        $toKarawang = $this->transfer($allocation, 'GTC', 'GTKRW');

        Livewire::test(TransfersRelationManager::class, $page)
            ->callAction(TestAction::make('changeQty')->table($toKarawang), data: ['qty' => 200])
            ->assertHasFormErrors(['qty' => 'max']);

        $this->assertSame(10, $toKarawang->refresh()->qty);

        $service = app(StockAllocationService::class);
        $service->decide($allocation, [$toBandung], StockAllocationTransfer::STATUS_REJECTED, null);
        $service->changeQty($toKarawang, 300, null);

        Livewire::test(TransfersRelationManager::class, $page)
            ->callAction(TestAction::make('approve')->table($toBandung->refresh()))
            ->assertNotified('Tidak bisa disimpan');

        $this->assertSame(StockAllocationTransfer::STATUS_REJECTED, $toBandung->refresh()->status);
    }

    public function test_view_stock_allocation_can_approve_all_pending_transfers(): void
    {
        $allocation = $this->allocate();
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation']);

        $this->assertSame(3, $allocation->transfers()->where('status', StockAllocationTransfer::STATUS_PENDING)->count());

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertSeeInOrder(['Setujui Semua Saran', 'Lainnya'])
            ->callAction('approveAll')
            ->assertNotified('3 saran transfer berhasil disetujui')
            ->assertActionHidden('approveAll')
            ->assertActionVisible('createMutations');

        $this->assertSame(3, $allocation->transfers()->where('status', StockAllocationTransfer::STATUS_APPROVED)->count());
    }

    public function test_allocation_with_mutation_documents_cannot_be_deleted(): void
    {
        $allocation = $this->allocate();
        app(StockAllocationService::class)->decide($allocation, [$this->transfer($allocation, 'GTC', 'GTBDG')], StockAllocationTransfer::STATUS_APPROVED, null);
        $mutation = app(StockMutationService::class)->createFromApproved($allocation, null)->sole();
        app(StockMutationService::class)->ship($mutation, 'mobil gudang', null);
        $this->actingAsAdmin(['ViewAny:StockAllocation', 'View:StockAllocation', 'Update:StockAllocation', 'Delete:StockAllocation', 'DeleteAny:StockAllocation']);

        Livewire::test(ViewStockAllocation::class, ['record' => $allocation->getRouteKey()])
            ->assertActionHidden('delete');

        Livewire::test(ListStockAllocations::class)
            ->assertActionHidden(TestAction::make('delete')->table($allocation))
            ->selectTableRecords([$allocation])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $this->assertFalse($allocation->delete());
        $this->assertModelExists($allocation);
        $this->assertModelExists($mutation);
    }

    public function test_allocation_without_mutation_documents_can_still_be_deleted(): void
    {
        $allocation = $this->allocate();

        $this->assertTrue($allocation->delete());
        $this->assertModelMissing($allocation);
    }

    public function test_cancelling_a_mutation_unlocks_its_transfers(): void
    {
        $allocation = $this->allocate();
        app(StockAllocationService::class)->decide($allocation, [$this->transfer($allocation, 'GTC', 'GTBDG')], StockAllocationTransfer::STATUS_APPROVED, null);
        $mutation = app(StockMutationService::class)->createFromApproved($allocation, null)->sole();
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('mutasi_').'.xlsx';

        app(StockMutationExporter::class)->write($mutation, $path);
        $this->assertGreaterThan(0, filesize($path));
        @unlink($path);

        app(StockMutationService::class)->cancel($mutation);

        $this->assertModelMissing($mutation);
        $this->assertFalse($this->transfer($allocation, 'GTC', 'GTBDG')->isLocked());
    }

    /**
     * @param  list<string>  $permissions
     */
    private function actingAsAdmin(array $permissions): User
    {
        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        return $admin;
    }

    /**
     * @param  array<string, list<list<mixed>>>  $tabs
     */
    private function workbook(array $tabs): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('stok_').'.xlsx';

        $writer = new Writer;
        $writer->openToFile($path);

        foreach (array_keys($tabs) as $index => $name) {
            if ($index > 0) {
                $writer->addNewSheetAndMakeItCurrent();
            }

            $writer->getCurrentSheet()->setName($name);

            foreach ($tabs[$name] as $values) {
                $writer->addRow(Row::fromValues($values));
            }
        }

        $writer->close();

        return $path;
    }
}
