<?php

namespace Tests\Feature;

use App\Filament\Resources\CsaShipments\Pages\ListCsaShipments;
use App\Filament\Resources\TrackingOrders\Pages\ListTrackingOrders;
use App\Filament\Resources\TrackingOrders\Pages\ViewTrackingOrder;
use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\TrackingOrderShipmentSyncService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\ImportsCsaReports;
use Tests\TestCase;

class TrackingOrderMatchResolutionTest extends TestCase
{
    use ImportsCsaReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Laporan CSA sudah di-upload sampai 26 Okt
        $this->shipment('2610000999', 'PT. MEDIA SELULAR INDONESIA', 'TOKO PATOKAN', '2026-10-26');
    }

    public function test_admin_links_a_row_of_an_ambiguous_surat_jalan(): void
    {
        $msi = $this->shipment('2610000100', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $this->shipment('2610000100', 'CV . TOP', 'TOKO SEJAHTERA', '2026-10-20', 900000);

        // Dealer tidak jelas cocok ke salah satunya: tidak ditautkan dan badan usaha tidak ditebak
        $order = TrackingOrder::create(['no_sj' => '2610000100', 'nama_dealer' => 'Toko Tak Jelas', 'nama_penerima' => 'Siti', 'tanggal_pengiriman' => '2026-10-20']);
        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $order->currentMatchStatus());

        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'perlu_ditindak')
            ->assertActionVisible(TestAction::make('linkShipments')->table($order))
            ->assertActionHidden(TestAction::make('unlinkShipments')->table($order))
            ->callAction(TestAction::make('linkShipments')->table($order), data: ['shipment_ids' => [$msi->id]])
            ->assertHasNoFormErrors();

        $order->refresh();
        $this->assertSame($this->badanUsaha('MSI')->id, $order->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_ADMIN, $order->badan_usaha_source);
        $this->assertSame($admin->id, $order->pair_locked_by);
        $this->assertSame(TrackingOrder::MATCH_MATCHED, $order->currentMatchStatus());

        $msi->refresh();
        $this->assertSame($order->id, $msi->tracking_order_id);
        $this->assertSame(CsaShipment::LINK_ADMIN, $msi->link_source);
        $this->assertSame($admin->id, $msi->linked_by);
        // Langsung melengkapi Data Pengiriman yang ditautkan
        $this->assertSame(CsaShipment::STATUS_RECEIVED, $msi->status_pengiriman);

        // Sinkron otomatis tidak mengubah pasangan yang ditetapkan admin
        app(TrackingOrderShipmentSyncService::class)->syncAll();
        $this->assertSame($order->id, $msi->refresh()->tracking_order_id);
    }

    public function test_admin_fixes_a_mistyped_surat_jalan_number(): void
    {
        $this->shipment('2610000200', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);

        $order = TrackingOrder::create(['no_sj' => 'SJ-2610000201', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000, 'tanggal_pengiriman' => '2026-10-20']);
        $this->assertSame(TrackingOrder::MATCH_NOT_FOUND, $order->currentMatchStatus());

        Livewire::actingAs($this->admin())
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'perlu_ditindak')
            ->assertActionHidden(TestAction::make('linkShipments')->table($order))
            ->callAction(TestAction::make('fixNoSj')->table($order), data: ['no_sj' => 'SJ 2610000200', 'badan_usaha_id' => null, 'reason' => 'Salah ketik, sesuai foto nota'])
            ->assertHasNoFormErrors();

        $order->refresh();
        $this->assertSame('2610000200', $order->no_sj);
        $this->assertSame('SJ-2610000201', $order->no_sj_input);
        // Badan usaha ditebak ulang dari No SJ yang sudah benar
        $this->assertSame($this->badanUsaha('MSI')->id, $order->badan_usaha_id);
        $this->assertSame(TrackingOrder::MATCH_MATCHED, $order->currentMatchStatus());
    }

    public function test_non_sales_nota_numbers_are_non_csa_from_the_start(): void
    {
        $order = TrackingOrder::create(['no_sj' => '036213', 'nama_dealer' => 'Pabuaran', 'jumlah_value_nota' => 1, 'tanggal_pengiriman' => '2026-10-10']);

        $this->assertNotNull($order->bukan_csa_at);
        $this->assertNull($order->bukan_csa_by);
        $this->assertSame(TrackingOrder::MATCH_NON_CSA, $order->currentMatchStatus());

        // Nomor 6 digit lain bukan nota non-penjualan
        $this->assertFalse(TrackingOrder::isNonSalesNoSj('136213'));
        $this->assertFalse(TrackingOrder::isNonSalesNoSj('2611000001'));
    }

    public function test_admin_marks_a_manual_nota_as_non_csa_and_creates_its_shipment(): void
    {
        $order = TrackingOrder::create([
            'no_sj' => 'NM-561',
            'nama_dealer' => 'Toko Manual',
            'alamat_dealer' => 'Jl. Kenanga 5',
            'jumlah_value_nota' => 750000,
            'nama_penerima' => 'Budi',
            'tanggal_nota' => '2026-10-10',
            'tanggal_pengiriman' => '2026-10-11',
        ]);
        $this->assertSame(TrackingOrder::MATCH_NOT_FOUND, $order->currentMatchStatus());

        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'perlu_ditindak')
            ->callAction(TestAction::make('markNonCsa')->table($order))
            ->set('activeTab', 'perlu_ditindak')
            ->assertCanNotSeeTableRecords([$order])
            ->set('activeTab', 'bukan_csa')
            ->assertCanSeeTableRecords([$order]);

        $order->refresh();
        $this->assertSame(TrackingOrder::MATCH_NON_CSA, $order->currentMatchStatus());
        $this->assertSame($admin->id, $order->bukan_csa_by);

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'bukan_csa')
            ->assertActionVisible(TestAction::make('unmarkNonCsa')->table($order))
            ->callAction(TestAction::make('createShipment')->table($order), data: ['target_sheet' => 'CIREBON'])
            ->assertHasNoFormErrors();

        $shipment = CsaShipment::query()->where('no_sj', 'NM-561')->sole();
        $this->assertSame(CsaShipment::SOURCE_MANUAL, $shipment->source);
        $this->assertSame('Toko Manual', $shipment->tujuan_dealer);
        $this->assertSame('2026-10-11', $shipment->tanggal_kirim->toDateString());
        $this->assertSame(750000.0, (float) $shipment->total_nominal_sj);
        $this->assertSame('CIREBON', $shipment->target_sheet);
        // Dibuat admin dari surat jalan ini: langsung tertaut dan bukti terimanya dilengkapi
        $this->assertSame($order->id, $shipment->tracking_order_id);
        $this->assertSame(CsaShipment::LINK_ADMIN, $shipment->link_source);
        $this->assertSame(CsaShipment::STATUS_RECEIVED, $shipment->status_pengiriman);
        $this->assertSame(TrackingOrder::MATCH_MATCHED, $order->currentMatchStatus());
    }

    public function test_marking_non_csa_can_be_undone_and_needs_update_permission(): void
    {
        $order = TrackingOrder::create(['no_sj' => '036562', 'nama_dealer' => 'Toko Manual', 'tanggal_pengiriman' => '2026-10-10']);
        $order->markNonCsa(true);

        Livewire::actingAs($this->admin())
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'bukan_csa')
            ->callAction(TestAction::make('unmarkNonCsa')->table($order));

        $this->assertNull($order->refresh()->bukan_csa_at);
        $this->assertSame(TrackingOrder::MATCH_NOT_FOUND, $order->currentMatchStatus());

        // Kurir pemilik SJ bisa melihatnya, tapi tanpa izin ubah tidak bisa menindaklanjuti
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(Permission::findOrCreate('ViewAny:TrackingOrder', 'web'));
        $order->forceFill(['user_id' => $viewer->id])->saveQuietly();

        Livewire::actingAs($viewer)
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'perlu_ditindak')
            ->assertActionHidden(TestAction::make('fixNoSj')->table($order))
            ->assertActionHidden(TestAction::make('markNonCsa')->table($order))
            ->assertActionHidden(TestAction::make('createShipment')->table($order));
    }

    /**
     * Kasus nyata SJ 2611000883: No SJ dan badan usaha cocok dengan pengiriman lain (dealer & nominal beda jauh).
     */
    public function test_same_number_and_badan_usaha_without_evidence_is_suspect_not_paired(): void
    {
        $other = $this->shipment('2611000883', 'CV. TOP SELULAR', 'MUKTI JAYA PUTERA CELL', '2026-10-20', 12095000);

        $order = TrackingOrder::create([
            'no_sj' => '2611000883',
            'badan_usaha_id' => $this->badanUsaha('TOP')->id,
            'nama_dealer' => 'CV SARANA MITRA SEJAHTERA',
            'jumlah_value_nota' => 43000000,
            'nama_penerima' => 'Kiki',
            'alamat_dealer' => 'Jl. Hamka 168',
            'tanggal_pengiriman' => '2026-10-21',
        ]);

        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $order->currentMatchStatus());
        // Tidak menulis apa pun ke baris pengiriman lain
        $other->refresh();
        $this->assertNull($other->tanggal_diterima);
        $this->assertNull($other->status_pengiriman);
        $this->assertSame(0, $order->linkedShipments()->count());

        $admin = $this->admin();
        $admin->givePermissionTo(Permission::findOrCreate('ViewAny:CsaShipment', 'web'));

        // Data Pengiriman tidak menampilkan surat jalan ini sebagai bukti terima
        Livewire::actingAs($admin)
            ->test(ListCsaShipments::class)
            ->assertActionHidden(TestAction::make('buktiTerima')->table($other));

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'perlu_ditindak')
            ->assertCanSeeTableRecords([$order])
            ->assertActionVisible(TestAction::make('linkShipments')->table($order))
            ->assertActionVisible(TestAction::make('fixNoSj')->table($order))
            ->assertActionHidden(TestAction::make('createShipment')->table($order))
            // Belum ada isian yang terlanjur tertulis
            ->assertActionDoesNotExist(TestAction::make('clearWrongFill')->table($order));
    }

    public function test_admin_links_a_suspect_pair_after_checking_the_nota(): void
    {
        $shipment = $this->shipment('2610000300', 'PT. MEDIA SELULAR INDONESIA', 'CV. EKA GENESIS', '2026-10-20', 5250000);
        // Kurir menulis nama pemilik dan tidak mengisi nominal
        $order = TrackingOrder::create(['no_sj' => '2610000300', 'badan_usaha_id' => $this->badanUsaha('MSI')->id, 'nama_dealer' => 'Pak Budi', 'nama_penerima' => 'Budi', 'tanggal_pengiriman' => '2026-10-21']);
        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $order->currentMatchStatus());

        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'perlu_ditindak')
            ->mountAction(TestAction::make('linkShipments')->table($order))
            ->assertMountedActionModalSee(['CV. EKA GENESIS', 'Pak Budi'])
            ->fillForm(['shipment_ids' => [$shipment->id]])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $order->refresh();
        $this->assertSame($admin->id, $order->pair_locked_by);
        $this->assertSame(TrackingOrder::MATCH_MATCHED, $order->currentMatchStatus());
        $this->assertSame(CsaShipment::STATUS_RECEIVED, $shipment->refresh()->status_pengiriman);

        // Tautan admin hanya berlaku untuk No SJ itu: No SJ diubah, tautan dilepas beserta isiannya dan kunci dibuka
        $order->update(['no_sj' => '2610000301']);
        $shipment->refresh();
        $this->assertNull($order->refresh()->pair_locked_at);
        $this->assertNull($shipment->tracking_order_id);
        $this->assertNull($shipment->status_pengiriman);
    }

    public function test_admin_unlinks_a_wrong_auto_link_and_sync_does_not_relink_it(): void
    {
        $shipment = $this->shipment('2610000600', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $shipment->update(['nama_ekspedisi' => 'RAX']);
        $order = TrackingOrder::create(['no_sj' => '2610000600', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000, 'nama_penerima' => 'Siti', 'tanggal_pengiriman' => '2026-10-21']);

        $shipment->refresh();
        $this->assertSame(CsaShipment::LINK_AUTO, $shipment->link_source);
        $this->assertSame(CsaShipment::STATUS_RECEIVED, $shipment->status_pengiriman);

        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->callAction(TestAction::make('unlinkShipments')->table($order), data: ['shipment_ids' => [$shipment->id]])
            ->assertHasNoFormErrors();

        $shipment->refresh();
        $this->assertNull($shipment->tracking_order_id);
        // Isian dari surat jalan ini dikosongkan; isian admin (ekspedisi RAX) tetap
        $this->assertNull($shipment->status_pengiriman);
        $this->assertNull($shipment->tanggal_diterima);
        $this->assertSame('RAX', $shipment->nama_ekspedisi);
        $this->assertSame($admin->id, $order->refresh()->pair_locked_by);

        app(TrackingOrderShipmentSyncService::class)->syncAll();
        $this->assertNull($shipment->refresh()->tracking_order_id);

        // Dikembalikan ke otomatis: dicocokkan ulang dengan aturan otomatis
        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->callAction(TestAction::make('unlockPair')->table($order));

        $this->assertNull($order->refresh()->pair_locked_at);
        $this->assertSame($order->id, $shipment->refresh()->tracking_order_id);
        $this->assertSame(CsaShipment::LINK_AUTO, $shipment->link_source);
    }

    public function test_admin_moves_a_row_from_the_wrong_surat_jalan(): void
    {
        $shipment = $this->shipment('2610000700', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        // Dua bukti terima bersaing; admin pernah memilih yang salah, lalu mengoreksinya.
        $wrong = TrackingOrder::create(['no_sj' => '2610000700', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000, 'nama_penerima' => 'Siti', 'tanggal_pengiriman' => '2026-10-22']);
        $right = TrackingOrder::create(['no_sj' => '2610000700', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000, 'nama_penerima' => 'Rina', 'tanggal_pengiriman' => '2026-10-21']);
        $this->assertNull($shipment->refresh()->tracking_order_id);
        app(TrackingOrderShipmentSyncService::class)->link($wrong, collect([$shipment]), $this->admin());
        $this->assertSame($wrong->id, $shipment->refresh()->tracking_order_id);

        Livewire::actingAs($this->admin())
            ->test(ListTrackingOrders::class)
            ->callAction(TestAction::make('linkShipments')->table($right), data: ['shipment_ids' => [$shipment->id]])
            ->assertHasNoFormErrors();

        $shipment->refresh();
        $this->assertSame($right->id, $shipment->tracking_order_id);
        // Tanggal diterima dari surat jalan yang salah dibuang dan diganti yang benar
        $this->assertSame('2026-10-21', $shipment->tanggal_diterima?->toDateString());
        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $wrong->currentMatchStatus());
    }

    public function test_unlink_keeps_identical_original_values_and_later_operator_edits(): void
    {
        $shipment = $this->shipment('2611000883', 'CV. TOP SELULAR', 'ABADI JAYA', '2026-10-20', 1500000);
        $shipment->update(['nama_ekspedisi' => 'INTERNAL', 'status_pengiriman' => 'RECEIVED']);
        $order = TrackingOrder::create([
            'no_sj' => $shipment->no_sj, 'nama_dealer' => 'ABADI JAYA', 'jumlah_value_nota' => 1500000,
            'alamat_dealer' => 'Jalan Abadi 1', 'nama_penerima' => 'Kiki', 'tanggal_pengiriman' => '2026-10-30',
        ]);

        $this->assertSame('Jalan Abadi 1', $shipment->refresh()->sj_filled_values['alamat_kirim']);
        $this->assertSame('2026-10-30', $shipment->sj_filled_values['tanggal_diterima']);
        $shipment->update(['alamat_kirim' => 'Alamat kantor']);
        $shipment->update(['alamat_kirim' => 'Jalan Abadi 1']);
        $order->update(['tanggal_pengiriman' => '2026-10-31']);
        $this->assertSame('2026-10-31', $shipment->refresh()->tanggal_diterima->toDateString());

        Livewire::actingAs($this->admin())
            ->test(ListTrackingOrders::class)
            ->mountAction(TestAction::make('unlinkShipments')->table($order))
            ->assertMountedActionModalSee('Akan dikosongkan: tanggal diterima')
            ->fillForm(['shipment_ids' => [$shipment->id]])->callMountedAction()
            ->assertHasNoFormErrors();

        $shipment->refresh();
        $this->assertNull($shipment->tracking_order_id);
        $this->assertNull($shipment->tanggal_diterima);
        $this->assertNull($shipment->sj_filled_values);
        $this->assertSame('Jalan Abadi 1', $shipment->alamat_kirim);
        $this->assertSame('INTERNAL', $shipment->nama_ekspedisi);
        $this->assertSame('RECEIVED', $shipment->status_pengiriman);
    }

    public function test_unlink_preserves_preexisting_proof_without_field_history(): void
    {
        $shipment = $this->shipment('2611000884', 'CV. TOP SELULAR', 'ABADI JAYA', '2026-10-20', 1500000);
        $order = TrackingOrder::create([
            'no_sj' => $shipment->no_sj, 'nama_dealer' => 'ABADI JAYA', 'jumlah_value_nota' => 1500000,
            'nama_penerima' => 'Kiki', 'tanggal_pengiriman' => '2026-10-30',
        ]);
        CsaShipment::whereKey($shipment->id)->update(['sj_filled_values' => null]);

        app(TrackingOrderShipmentSyncService::class)->unlink($order, collect([$shipment]));

        $this->assertNull($shipment->refresh()->tracking_order_id);
        $this->assertSame('RECEIVED', $shipment->status_pengiriman);
        $this->assertSame('2026-10-30', $shipment->tanggal_diterima->toDateString());
    }

    public function test_auto_link_is_released_when_the_shipment_no_longer_matches(): void
    {
        $shipment = $this->shipment('2610000400', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $order = TrackingOrder::create(['no_sj' => '2610000400', 'badan_usaha_id' => $this->badanUsaha('MSI')->id, 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000, 'nama_penerima' => 'Siti', 'tanggal_pengiriman' => '2026-10-21']);

        $this->assertSame($order->id, $shipment->refresh()->tracking_order_id);
        $this->assertSame(TrackingOrder::MATCH_MATCHED, $order->currentMatchStatus());

        // Laporan berikutnya memuat dealer lain untuk No SJ ini: tautan otomatis dilepas beserta isiannya
        $shipment->update(['tujuan_dealer' => 'TOKO LAIN SAMA SEKALI']);
        $this->assertNull($shipment->refresh()->tracking_order_id);
        $this->assertNull($shipment->status_pengiriman);
        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $order->currentMatchStatus());
    }

    public function test_twin_rows_of_the_same_delivery_are_linked_together(): void
    {
        // Laporan CSA (tanpa PPN) dan spreadsheet (harga belum diisi) untuk pengiriman yang sama
        $csa = $this->shipment('2610002171', 'PT Media Selular Indonesia', 'SURYA CELL PETALING', '2026-10-10', 10617024.32);
        $sheet = $this->shipment('2610002171', 'PT. MEDIA SELULAR INDONESIA', 'SURYA CELL PETALING/PASKAR DEDE', '2026-10-10', 0);
        $sheet->update(['source' => CsaShipment::SOURCE_SPREADSHEET]);
        // Pengiriman lain dengan No SJ dan badan usaha sama tapi tanggal kirim lain: bukan kembarannya
        $other = $this->shipment('2610002171', 'PT. MEDIA SELULAR INDONESIA', 'SURYA CELL PETALING', '2026-10-31', 0);

        $order = TrackingOrder::create(['no_sj' => '2610002171', 'nama_dealer' => 'Surya Cell Petaling', 'jumlah_value_nota' => 11784897, 'tanggal_pengiriman' => '2026-10-11']);

        $this->assertSame($this->badanUsaha('MSI')->id, $order->badan_usaha_id);
        $this->assertEqualsCanonicalizing([$csa->id, $sheet->id], $order->linkedShipments()->pluck('id')->all());
        $this->assertNull($other->refresh()->tracking_order_id);

        $sheet->update(['tanggal_kirim' => '2026-10-31']);
        $this->assertNull($sheet->refresh()->tracking_order_id);
        $this->assertSame($order->id, $csa->refresh()->tracking_order_id);
    }

    public function test_branch_operator_can_only_choose_shipments_within_their_branch(): void
    {
        $operator = User::factory()->create(['cabang' => 'CIREBON']);
        foreach (['ViewAny:TrackingOrder', 'Update:TrackingOrder', 'Update:CsaShipment'] as $permission) {
            $operator->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $outside = $this->shipment('2610000708', 'CV . TOP', 'DEALER BANDUNG', '2026-10-20', 1500000);
        $outside->update(['target_sheet' => 'BANDUNG']);
        $local = $this->shipment('2610000708', 'CV . TOP', 'DEALER CIREBON', '2026-10-20', 1500000);
        $order = TrackingOrder::create(['user_id' => $operator->id, 'no_sj' => $local->no_sj, 'nama_dealer' => 'Nama dalam nota']);

        Livewire::actingAs($operator)->test(ListTrackingOrders::class)
            ->mountAction(TestAction::make('linkShipments')->table($order))
            ->assertMountedActionModalSee('DEALER CIREBON')
            ->assertMountedActionModalDontSee('DEALER BANDUNG')
            ->fillForm(['shipment_ids' => [$local->id], 'remember_dealer' => false])
            ->callMountedAction()->assertHasNoFormErrors();

        $this->assertNull($outside->fresh()->tracking_order_id);
        $this->assertSame($order->id, $local->fresh()->tracking_order_id);
    }

    public function test_two_independent_shipments_with_the_same_keys_require_operator_review(): void
    {
        $one = $this->shipment('2610000705', 'CV . TOP', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $two = $this->shipment('2610000705', 'CV . TOP', 'TOKO ABADI JAYA', '2026-10-20', 1500100);
        $order = TrackingOrder::create(['no_sj' => $one->no_sj, 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000]);

        $this->assertNull($one->refresh()->tracking_order_id);
        $this->assertNull($two->refresh()->tracking_order_id);
        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $order->currentMatchStatus());
    }

    public function test_competing_proofs_stay_unpaired_across_a_full_sync_until_the_duplicate_number_is_corrected(): void
    {
        $shipment = $this->shipment('2610000701', 'CV . TOP', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $data = ['no_sj' => $shipment->no_sj, 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000];
        $first = TrackingOrder::create([...$data, 'nama_penerima' => 'Rina']);
        $this->assertSame($first->id, $shipment->refresh()->tracking_order_id);

        TrackingOrder::query()->insert(array_map(fn (int $number): array => ['no_sj' => 'OTHER-'.$number], range(1, 201)));
        $second = TrackingOrder::create([...$data, 'nama_penerima' => 'Siti']);

        $this->assertNull($shipment->refresh()->tracking_order_id);
        app(TrackingOrderShipmentSyncService::class)->syncAll();
        $this->assertNull($shipment->refresh()->tracking_order_id);
        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $first->currentMatchStatus());
        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $second->currentMatchStatus());

        $second->update(['no_sj' => '2610000702']);
        $this->assertSame($first->id, $shipment->refresh()->tracking_order_id);

        $second->update(['no_sj' => $first->no_sj]);
        $this->assertNull($shipment->refresh()->tracking_order_id);
        $first->delete();
        $this->assertSame($second->id, $shipment->refresh()->tracking_order_id);
    }

    public function test_a_changed_shipment_number_moves_the_proof_to_the_matching_order(): void
    {
        $shipment = $this->shipment('2610000721', 'CV . TOP', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $shipment->update(['source' => CsaShipment::SOURCE_MANUAL]);
        $data = ['nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000];
        $old = TrackingOrder::create([...$data, 'no_sj' => '2610000721']);
        $correct = TrackingOrder::create([...$data, 'no_sj' => '2610000722']);
        $this->assertSame($old->id, $shipment->refresh()->tracking_order_id);

        $shipment->update(['no_sj' => $correct->no_sj]);
        $this->assertSame($correct->id, $shipment->refresh()->tracking_order_id);
        $this->assertNull($old->refresh()->badan_usaha_id);
        $this->assertSame(TrackingOrder::MATCH_MATCHED, $correct->currentMatchStatus());

        $shipment->update(['no_sj' => '2610000799']);
        $this->assertNull($shipment->refresh()->tracking_order_id);
        $this->assertNull($correct->refresh()->badan_usaha_id);
    }

    public function test_delivery_proof_added_after_manual_pairing_reaches_the_locked_shipment(): void
    {
        $shipment = $this->shipment('2610000703', 'CV . TOP', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $order = TrackingOrder::create(['no_sj' => $shipment->no_sj, 'nama_dealer' => 'Nama dalam nota']);
        app(TrackingOrderShipmentSyncService::class)->link($order, collect([$shipment]), $this->admin());
        $this->assertNull($shipment->refresh()->status_pengiriman);

        $order->update(['nama_penerima' => 'Siti', 'tanggal_pengiriman' => '2026-10-21']);

        $this->assertSame($order->id, $shipment->refresh()->tracking_order_id);
        $this->assertSame(CsaShipment::LINK_ADMIN, $shipment->link_source);
        $this->assertSame(CsaShipment::STATUS_RECEIVED, $shipment->status_pengiriman);
        $this->assertSame('2026-10-21', $shipment->tanggal_diterima?->toDateString());
    }

    public function test_every_tab_shows_its_count(): void
    {
        TrackingOrder::create(['no_sj' => '2610000500', 'nama_dealer' => 'Toko', 'tanggal_pengiriman' => '2026-11-20']);

        Livewire::actingAs($this->admin())
            ->test(ListTrackingOrders::class)
            ->assertSeeInOrder(['Semua', '1', 'Perlu ditindak', '0', 'Menunggu data', '1', 'Berpasangan', '0', 'Bukan CSA', '0']);
    }

    /** @return array<string, array{bool}> */
    public static function arrivalDirections(): array
    {
        return [
            'penjualan masuk dulu' => [true],
            'surat jalan masuk dulu' => [false],
        ];
    }

    #[DataProvider('arrivalDirections')]
    public function test_same_sj_across_two_badan_usaha_behaves_consistently_in_both_arrival_orders_and_preserves_original_data(bool $salesFirst): void
    {
        // Kasus 1: No SJ sama di dua badan usaha, dealer & nominal berbeda — otomatis terpasang tepat di kedua arah
        $distinctNoSj = '2610008001';
        $createDistinctOrders = fn (): array => [
            TrackingOrder::create(['no_sj' => $distinctNoSj, 'nama_dealer' => 'Levi Cell', 'jumlah_value_nota' => 8175000, 'nama_penerima' => 'Siti', 'tanggal_pengiriman' => '2026-10-21']),
            TrackingOrder::create(['no_sj' => $distinctNoSj, 'nama_dealer' => 'Pulsa Persada Perkasa', 'jumlah_value_nota' => 4027000, 'nama_penerima' => 'Budi', 'tanggal_pengiriman' => '2026-10-21']),
        ];

        if (! $salesFirst) {
            [$orderMsi, $orderTop] = $createDistinctOrders();
        }

        $this->importCsaReport([[
            'no_sj' => $distinctNoSj, 'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA', 'target_sheet' => 'CIREBON',
            'tujuan_dealer' => 'LEVI CELL', 'total_nominal_sj' => 7364865, 'tanggal_kirim' => '2026-10-20', 'nama_ekspedisi' => 'RAX',
        ]]);
        $this->importCsaReport([[
            'no_sj' => $distinctNoSj, 'badan_usaha' => 'CV. TOP SELULAR', 'target_sheet' => 'CIREBON',
            'tujuan_dealer' => 'PT. PULSA PERSADA PERKASA', 'total_nominal_sj' => 3627928, 'tanggal_kirim' => '2026-10-20',
        ]]);

        if ($salesFirst) {
            [$orderMsi, $orderTop] = $createDistinctOrders();
        }

        $msiRow = CsaShipment::query()->where('no_sj', $distinctNoSj)->where('badan_usaha_id', $this->badanUsaha('MSI')->id)->sole();
        $topRow = CsaShipment::query()->where('no_sj', $distinctNoSj)->where('badan_usaha_id', $this->badanUsaha('TOP')->id)->sole();

        $this->assertSame($orderMsi->id, $msiRow->tracking_order_id);
        $this->assertSame('RAX', $msiRow->nama_ekspedisi);
        $this->assertSame(CsaShipment::STATUS_RECEIVED, $msiRow->status_pengiriman);
        $this->assertSame($orderTop->id, $topRow->tracking_order_id);
        $this->assertSame('INTERNAL', $topRow->nama_ekspedisi);
        $this->assertSame($this->badanUsaha('MSI')->id, $orderMsi->refresh()->badan_usaha_id);
        $this->assertSame($this->badanUsaha('TOP')->id, $orderTop->refresh()->badan_usaha_id);

        // Kasus 2: No SJ, dealer, dan nominal sama di dua badan usaha; badan usaha kedua masuk belakangan
        $sharedNoSj = '2610008002';
        $createSharedOrder = fn (): TrackingOrder => TrackingOrder::create([
            'no_sj' => $sharedNoSj, 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1110000,
            'alamat_dealer' => 'Jl. Abadi 10', 'nama_penerima' => 'Rina', 'tanggal_pengiriman' => '2026-10-21',
        ]);

        if (! $salesFirst) {
            $sharedOrder = $createSharedOrder();
        }

        $this->importCsaReport([[
            'no_sj' => $sharedNoSj, 'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA', 'target_sheet' => 'CIREBON',
            'tujuan_dealer' => 'TOKO ABADI JAYA', 'total_nominal_sj' => 1000000, 'tanggal_kirim' => '2026-10-20', 'nama_ekspedisi' => 'RAX',
        ]]);

        if ($salesFirst) {
            $sharedOrder = $createSharedOrder();
        }

        $sharedMsi = CsaShipment::query()->where('no_sj', $sharedNoSj)->where('badan_usaha_id', $this->badanUsaha('MSI')->id)->sole();
        $this->assertSame($sharedOrder->id, $sharedMsi->tracking_order_id);
        $this->assertSame('RAX', $sharedMsi->nama_ekspedisi);
        $this->assertSame('Jl. Abadi 10', $sharedMsi->alamat_kirim);
        $this->assertSame(CsaShipment::STATUS_RECEIVED, $sharedMsi->status_pengiriman);
        // Operator mengubah tanggal diterima: kepemilikan kolom berpindah ke operator
        $sharedMsi->update(['tanggal_diterima' => '2026-10-25']);

        // Laporan badan usaha kedua dengan No SJ, dealer, dan nominal sama masuk belakangan
        $this->importCsaReport([[
            'no_sj' => $sharedNoSj, 'badan_usaha' => 'CV. TOP SELULAR', 'target_sheet' => 'CIREBON',
            'tujuan_dealer' => 'TOKO ABADI JAYA', 'total_nominal_sj' => 1000000, 'tanggal_kirim' => '2026-10-20', 'nama_ekspedisi' => 'J&T Express',
        ]]);

        $sharedMsi->refresh();
        $sharedTop = CsaShipment::query()->where('no_sj', $sharedNoSj)->where('badan_usaha_id', $this->badanUsaha('TOP')->id)->sole();
        $sharedOrder->refresh();

        // Tautan otomatis lama dilepas tanpa kehilangan data asli maupun edit operator; tebakan badan usaha dibuang
        $this->assertNull($sharedMsi->tracking_order_id);
        $this->assertNull($sharedMsi->alamat_kirim);
        $this->assertNull($sharedMsi->status_pengiriman);
        $this->assertSame('RAX', $sharedMsi->nama_ekspedisi);
        $this->assertSame('2026-10-25', $sharedMsi->tanggal_diterima?->toDateString());
        $this->assertNull($sharedTop->tracking_order_id);
        $this->assertSame('J&T Express', $sharedTop->nama_ekspedisi);
        $this->assertNull($sharedOrder->badan_usaha_id);
        $this->assertNull($sharedOrder->badan_usaha_source);
        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $sharedOrder->currentMatchStatus());
    }

    public function test_both_menus_explain_why_a_shared_sj_across_two_badan_usaha_needs_check_and_filter_it(): void
    {
        $msi = $this->shipment('2610008100', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $top = $this->shipment('2610008100', 'CV. TOP SELULAR', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $unrelated = $this->shipment('2610008199', 'PT. MEDIA SELULAR INDONESIA', 'TOKO LAIN', '2026-10-20', 500000);
        $order = TrackingOrder::create([
            'no_sj' => '2610008100', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000,
            'nama_penerima' => 'Siti', 'tanggal_pengiriman' => '2026-10-21',
        ]);

        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'perlu_ditindak')
            ->assertCanSeeTableRecords([$order])
            ->assertSee('No SJ di 2 badan usaha')
            ->mountAction(TestAction::make('linkShipments')->table($order))
            ->assertMountedActionModalSee([
                'No SJ 2610008100 dipakai di 2 badan usaha',
                'CV. TOP SELULAR dan PT. MEDIA SELULAR INDONESIA',
                'cocok di lebih dari satu badan usaha',
            ]);

        Livewire::actingAs($admin)
            ->test(ListCsaShipments::class)
            ->assertActionHidden(TestAction::make('manageSuratJalan')->table($unrelated))
            ->filterTable('pasangan_sj', 'perlu_dicek')
            ->assertCanSeeTableRecords([$msi, $top])
            ->assertCanNotSeeTableRecords([$unrelated])
            ->assertActionVisible(TestAction::make('manageSuratJalan')->table($msi))
            ->assertActionVisible(TestAction::make('manageSuratJalan')->table($top))
            ->assertSee('Perlu dicek · Pasangan SJ')
            ->mountAction(TestAction::make('manageSuratJalan')->table($top))
            ->assertMountedActionModalSee([
                'No SJ 2610008100 dipakai di 2 badan usaha',
                'CV. TOP SELULAR dan PT. MEDIA SELULAR INDONESIA',
                'Abadi Jaya',
            ]);
    }

    public function test_operator_can_link_move_between_badan_usaha_unlink_and_unlock_from_data_pengiriman_without_losing_original_data(): void
    {
        $msi = $this->shipment('2610008200', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $msi->update(['nama_ekspedisi' => 'RAX']);
        $top = $this->shipment('2610008200', 'CV. TOP SELULAR', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $top->update(['nama_ekspedisi' => 'J&T Express']);
        $order = TrackingOrder::create([
            'no_sj' => '2610008200', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000,
            'alamat_dealer' => 'Jl. Merdeka 8', 'nama_penerima' => 'Siti', 'tanggal_pengiriman' => '2026-10-21',
        ]);

        $admin = $this->admin();

        // 1. Tautkan dari menu Data Pengiriman ke MSI
        Livewire::actingAs($admin)
            ->test(ListCsaShipments::class)
            ->callAction(TestAction::make('manageSuratJalan')->table($msi), data: ['choice' => (string) $order->id])
            ->assertHasNoFormErrors()
            ->assertNotified('Pasangan surat jalan disimpan');

        $msi->refresh();
        $order->refresh();
        $this->assertSame($order->id, $msi->tracking_order_id);
        $this->assertSame('RAX', $msi->nama_ekspedisi);
        $this->assertSame('Jl. Merdeka 8', $msi->alamat_kirim);
        $this->assertSame(CsaShipment::STATUS_RECEIVED, $msi->status_pengiriman);
        $this->assertSame($this->badanUsaha('MSI')->id, $order->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_ADMIN, $order->badan_usaha_source);

        // Operator mengubah tanggal diterima di MSI: nilai ini harus bertahan saat SJ dipindahkan ke TOP
        $msi->update(['tanggal_diterima' => '2026-10-24']);

        // 2. Pindahkan langsung dari MSI ke TOP dari menu Data Pengiriman (di baris TOP)
        Livewire::actingAs($admin)
            ->test(ListCsaShipments::class)
            ->mountAction(TestAction::make('manageSuratJalan')->table($top))
            ->assertMountedActionModalSee(['Pindahkan dari PT. MEDIA SELULAR INDONESIA ke baris ini', 'mengosongkan: alamat kirim, status pengiriman'])
            ->fillForm(['choice' => (string) $order->id])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Pasangan surat jalan disimpan');

        $msi->refresh();
        $top->refresh();
        $order->refresh();
        $this->assertNull($msi->tracking_order_id);
        $this->assertNull($msi->alamat_kirim);
        $this->assertNull($msi->status_pengiriman);
        $this->assertSame('RAX', $msi->nama_ekspedisi);
        $this->assertSame('2026-10-24', $msi->tanggal_diterima?->toDateString());
        $this->assertSame($order->id, $top->tracking_order_id);
        $this->assertSame('J&T Express', $top->nama_ekspedisi);
        $this->assertSame('Jl. Merdeka 8', $top->alamat_kirim);
        $this->assertSame('2026-10-21', $top->tanggal_diterima?->toDateString());
        $this->assertSame($this->badanUsaha('TOP')->id, $order->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_ADMIN, $order->badan_usaha_source);

        // 3. Lepas tautan dari menu Data Pengiriman
        Livewire::actingAs($admin)
            ->test(ListCsaShipments::class)
            ->callAction(TestAction::make('manageSuratJalan')->table($top), data: ['choice' => 'unlink'])
            ->assertHasNoFormErrors()
            ->assertNotified('Tautan surat jalan dilepas');

        $top->refresh();
        $this->assertNull($top->tracking_order_id);
        $this->assertNull($top->alamat_kirim);
        $this->assertNull($top->tanggal_diterima);
        $this->assertSame('J&T Express', $top->nama_ekspedisi);
        $this->assertNotNull($order->refresh()->pair_locked_at);

        // 4. Tautkan lagi lalu kembalikan ke otomatis dari menu Data Pengiriman
        Livewire::actingAs($admin)
            ->test(ListCsaShipments::class)
            ->callAction(TestAction::make('manageSuratJalan')->table($top), data: ['choice' => (string) $order->id])
            ->callAction(TestAction::make('manageSuratJalan')->table($top), data: ['choice' => 'unlock'])
            ->assertNotified('Pasangan surat jalan dikembalikan ke otomatis');

        $this->assertNull($order->refresh()->pair_locked_at);
        // Karena badan usaha surat jalan sudah diketahui TOP, pencocokan otomatis menautkannya kembali ke TOP
        $this->assertSame($order->id, $top->refresh()->tracking_order_id);
        $this->assertSame(CsaShipment::LINK_AUTO, $top->link_source);
    }

    public function test_operator_can_switch_badan_usaha_from_surat_jalan_menu_and_view_page_without_losing_original_data(): void
    {
        $msi = $this->shipment('2610008300', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $msi->update(['nama_ekspedisi' => 'RAX']);
        $top = $this->shipment('2610008300', 'CV. TOP SELULAR', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $top->update(['nama_ekspedisi' => 'J&T Express']);

        $order = TrackingOrder::create([
            'no_sj' => '2610008300', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000,
            'alamat_dealer' => 'Jl. Sudirman 1', 'nama_penerima' => 'Siti', 'tanggal_pengiriman' => '2026-10-21',
        ]);
        $admin = $this->admin();

        // Memilih dua badan usaha sekaligus tetap ditolak tanpa mengubah database
        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->callAction(TestAction::make('linkShipments')->table($order), data: ['shipment_ids' => [$msi->id, $top->id]])
            ->assertNotified('Pasangan belum diubah');

        $this->assertNull($msi->refresh()->tracking_order_id);
        $this->assertNull($top->refresh()->tracking_order_id);

        // Tautkan ke MSI lalu pindahkan langsung ke TOP dari halaman detail Surat Jalan (ViewTrackingOrder)
        app(TrackingOrderShipmentSyncService::class)->link($order, collect([$msi]), $admin);
        $this->assertSame($this->badanUsaha('MSI')->id, $order->refresh()->badan_usaha_id);

        Livewire::actingAs($admin)
            ->test(ViewTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('linkShipments')
            ->assertMountedActionModalSee(['Saat ini tertaut ke PT. MEDIA SELULAR INDONESIA', 'Memilih baris dari badan usaha lain akan mengganti tautan lama'])
            ->fillForm(['shipment_ids' => [$top->id]])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $msi->refresh();
        $top->refresh();
        $order->refresh();
        $this->assertNull($msi->tracking_order_id);
        $this->assertNull($msi->alamat_kirim);
        $this->assertSame('RAX', $msi->nama_ekspedisi);
        $this->assertSame($order->id, $top->tracking_order_id);
        $this->assertSame('J&T Express', $top->nama_ekspedisi);
        $this->assertSame('Jl. Sudirman 1', $top->alamat_kirim);
        $this->assertSame($this->badanUsaha('TOP')->id, $order->badan_usaha_id);

        // Pilihan asli kurir di aplikasi (SOURCE_APP) tidak ditimpa saat admin memindahkan tautan ke badan usaha lain
        $appOrder = TrackingOrder::create([
            'no_sj' => '2610008301', 'nama_dealer' => 'Toko App', 'jumlah_value_nota' => 1000000,
            'badan_usaha_id' => $this->badanUsaha('MSI')->id, 'badan_usaha_source' => BadanUsaha::SOURCE_APP,
        ]);
        $topOther = $this->shipment('2610008301', 'CV. TOP SELULAR', 'TOKO APP', '2026-10-20', 1000000);
        app(TrackingOrderShipmentSyncService::class)->link($appOrder, collect([$topOther]), $admin, replaceOtherBadanUsaha: true);

        $this->assertSame($this->badanUsaha('MSI')->id, $appOrder->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_APP, $appOrder->badan_usaha_source);
    }

    public function test_unlink_clears_stale_auto_guessed_badan_usaha_but_keeps_courier_input(): void
    {
        $msi = $this->shipment('2610008400', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $autoOrder = TrackingOrder::create(['no_sj' => '2610008400', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000]);
        $this->assertSame(BadanUsaha::SOURCE_CSA_MATCH, $autoOrder->badan_usaha_source);

        app(TrackingOrderShipmentSyncService::class)->unlink($autoOrder, collect([$msi]), $this->admin());

        $this->assertNull($autoOrder->refresh()->badan_usaha_id);
        $this->assertNull($autoOrder->badan_usaha_source);

        $top = $this->shipment('2610008401', 'CV. TOP SELULAR', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $appOrder = TrackingOrder::create([
            'no_sj' => '2610008401', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000,
            'badan_usaha_id' => $this->badanUsaha('TOP')->id, 'badan_usaha_source' => BadanUsaha::SOURCE_APP,
        ]);

        app(TrackingOrderShipmentSyncService::class)->unlink($appOrder, collect([$top]), $this->admin());

        $this->assertSame($this->badanUsaha('TOP')->id, $appOrder->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_APP, $appOrder->badan_usaha_source);
    }

    public function test_concurrent_pair_change_is_rejected_and_cross_branch_move_is_blocked_for_branch_operator(): void
    {
        $shipment = $this->shipment('2610008500', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1500000);
        $first = TrackingOrder::create(['no_sj' => '2610008500', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000]);
        $second = TrackingOrder::create(['no_sj' => '2610008500', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000]);
        $admin = $this->admin();

        // Operator A membuka modal saat baris belum tertaut; Operator B lebih dulu menautkannya ke $first
        $session = Livewire::actingAs($admin)
            ->test(ListCsaShipments::class)
            ->mountAction(TestAction::make('manageSuratJalan')->table($shipment));

        app(TrackingOrderShipmentSyncService::class)->link($first, collect([$shipment]), $admin);

        $session
            ->fillForm(['choice' => (string) $second->id])
            ->callMountedAction()
            ->assertNotified('Pasangan belum diubah');

        $this->assertSame($first->id, $shipment->refresh()->tracking_order_id);

        // Perlindungan perubahan bersamaan yang sama juga berlaku dari menu Surat Jalan
        $third = TrackingOrder::create(['no_sj' => '2610008500', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000]);
        $sjSession = Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->mountAction(TestAction::make('linkShipments')->table($second));

        app(TrackingOrderShipmentSyncService::class)->link($third, collect([$shipment]), $admin);

        $sjSession
            ->fillForm(['shipment_ids' => [$shipment->id]])
            ->callMountedAction()
            ->assertNotified('Pasangan belum diubah');

        $this->assertSame($third->id, $shipment->refresh()->tracking_order_id);

        // Admin cabang CIREBON tidak boleh memindahkan SJ yang tertaut ke badan usaha lain di cabang BANDUNG
        $bandungMsi = $this->shipment('2610008501', 'PT. MEDIA SELULAR INDONESIA', 'DEALER RAHASIA BANDUNG', '2026-10-20', 1500000);
        $bandungMsi->update(['target_sheet' => 'BANDUNG']);
        $cirebonTop = $this->shipment('2610008501', 'CV. TOP SELULAR', 'DEALER CIREBON', '2026-10-20', 1500000);

        $branchOperator = User::factory()->create(['cabang' => 'CIREBON']);
        foreach (['ViewAny:CsaShipment', 'Update:CsaShipment', 'ViewAny:TrackingOrder', 'Update:TrackingOrder'] as $permission) {
            $branchOperator->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $branchOrder = TrackingOrder::create(['user_id' => $branchOperator->id, 'no_sj' => '2610008501', 'nama_dealer' => 'Dealer Nota']);
        app(TrackingOrderShipmentSyncService::class)->link($branchOrder, collect([$bandungMsi]), $admin);

        Livewire::actingAs($branchOperator)
            ->test(ListCsaShipments::class)
            ->mountAction(TestAction::make('manageSuratJalan')->table($cirebonTop))
            ->assertMountedActionModalSee(['No SJ 2610008501 dipakai di 2 badan usaha (termasuk cabang lain)', 'Pasangan badan usaha lain di cabang lain perlu dipindahkan oleh admin pusat.'])
            ->assertMountedActionModalDontSee('DEALER RAHASIA BANDUNG');

        $this->expectException(ValidationException::class);
        app(TrackingOrderShipmentSyncService::class)->link($branchOrder, collect([$cirebonTop]), $branchOperator, replaceOtherBadanUsaha: true);
    }

    public function test_partial_twin_is_not_stolen_by_another_unlocked_surat_jalan(): void
    {
        $csa = $this->shipment('2610008600', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1000000);
        $sheet = $this->shipment('2610008600', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', '2026-10-20', 1110000);
        $sheet->update(['source' => CsaShipment::SOURCE_SPREADSHEET]);

        $lockedOrder = TrackingOrder::create(['no_sj' => '2610008600', 'nama_dealer' => 'Nama Nota Lain', 'jumlah_value_nota' => 1110000]);
        app(TrackingOrderShipmentSyncService::class)->link($lockedOrder, collect([$csa]), $this->admin());

        $unlockedOrder = TrackingOrder::create(['no_sj' => '2610008600', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1110000]);

        $this->assertSame($lockedOrder->id, $csa->refresh()->tracking_order_id);
        $this->assertNull($sheet->refresh()->tracking_order_id);
        $this->assertSame(TrackingOrder::MATCH_NEEDS_CHECK, $unlockedOrder->currentMatchStatus());
    }

    private function shipment(string $noSj, string $badanUsaha, string $dealer, string $tanggalKirim, float $nominal = 0): CsaShipment
    {
        return CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => $noSj,
            'badan_usaha' => $badanUsaha,
            'kode_gudang' => 'GMCRB',
            'target_sheet' => 'CIREBON',
            'tujuan_dealer' => $dealer,
            'total_nominal_sj' => $nominal,
            'tanggal_kirim' => $tanggalKirim,
        ]);
    }

    private function badanUsaha(string $kode): BadanUsaha
    {
        return BadanUsaha::query()->where('kode', $kode)->sole();
    }

    private function admin(): User
    {
        $role = Role::findOrCreate('super_admin', 'web');

        foreach (['ViewAny:CsaShipment', 'Update:CsaShipment', 'ViewAny:TrackingOrder', 'View:TrackingOrder', 'Update:TrackingOrder', 'Create:CsaShipment'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $admin = User::factory()->create(['name' => 'Admin']);
        $admin->assignRole($role);

        return $admin;
    }
}
