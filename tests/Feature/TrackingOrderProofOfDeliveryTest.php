<?php

namespace Tests\Feature;

use App\Filament\Resources\CsaShipments\Pages\ListCsaShipments;
use App\Filament\Resources\TrackingOrders\Pages\ListTrackingOrders;
use App\Filament\Resources\TrackingOrders\Pages\ViewTrackingOrder;
use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\DealerAlias;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\TrackingOrderPairComparison;
use App\Services\TrackingOrderShipmentSyncService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Data Pengiriman dan Surat Jalan yang berpasangan saling bisa dilihat, dengan aturan pasangan dan akses yang sama.
 */
class TrackingOrderProofOfDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_shipment_shows_the_proof_of_delivery_of_its_paired_surat_jalan(): void
    {
        $paired = $this->shipment('2611000500', 'PT. MEDIA SELULAR INDONESIA', 'CIREBON');
        $unpaired = $this->shipment('2611000501', 'PT. MEDIA SELULAR INDONESIA', 'CIREBON');
        // No SJ sama, tapi badan usaha lain: bukan bukti terima baris ini
        $otherBadanUsaha = $this->shipment('2611000502', 'CV . TOP', 'CIREBON');

        $this->order('2611000500', ['badan_usaha_id' => $this->badanUsaha('MSI')->id]);
        $this->order('2611000502', ['badan_usaha_id' => $this->badanUsaha('MSI')->id, 'nama_penerima' => 'Penerima Lain']);

        Livewire::actingAs($this->admin())
            ->test(ListCsaShipments::class)
            ->assertActionVisible(TestAction::make('buktiTerima')->table($paired))
            ->assertActionHidden(TestAction::make('buktiTerima')->table($unpaired))
            ->assertActionHidden(TestAction::make('buktiTerima')->table($otherBadanUsaha))
            ->assertSee('Bukti terima · Cocok')
            ->mountAction(TestAction::make('buktiTerima')->table($paired))
            ->assertMountedActionModalSee('Diterima Siti')
            ->assertMountedActionModalSee('kurir Andi')
            ->assertMountedActionModalSee('Jl. Merdeka 1, Kota Cirebon')
            ->assertMountedActionModalSeeHtml('https://www.google.com/maps?q=-6.7,108.55')
            ->assertMountedActionModalDontSee('Penerima Lain')
            // Kolom kunci berdampingan tanpa harus membuka Surat Jalan
            ->assertMountedActionModalSee(['Data Pengiriman: ', 'Abadi Jaya', 'TOKO ABADI JAYA', 'Ejaan beda, dealer yang sama']);
    }

    public function test_comparison_flags_key_fields_that_disagree(): void
    {
        $shipment = $this->shipment('2611000540', 'PT. MEDIA SELULAR INDONESIA', 'CIREBON', [
            'total_nominal_sj' => 1500000,
            'tanggal_order' => '2026-11-19',
            'tanggal_kirim' => '2026-11-22',
            'tanggal_diterima' => '2026-11-23',
        ]);
        $order = $this->order('SJ-2611000540', [
            'badan_usaha_id' => $this->badanUsaha('MSI')->id,
            'nama_dealer' => 'Toko Abadi Jaya',
            'jumlah_value_nota' => 1250000,
            'tanggal_nota' => '2026-11-19',
        ]);

        $comparison = app(TrackingOrderPairComparison::class);
        $rows = collect($comparison->compare($order->refresh(), $shipment->refresh()))->keyBy('field');

        $this->assertSame(TrackingOrderPairComparison::SAME, $rows['no_sj']['verdict']);
        $this->assertSame('Kurir mengetik "SJ-2611000540", sudah dirapikan', $rows['no_sj']['note']);
        $this->assertSame(TrackingOrderPairComparison::SAME, $rows['badan_usaha']['verdict']);
        $this->assertSame(TrackingOrderPairComparison::SAME, $rows['nama_dealer']['verdict']);
        $this->assertSame(TrackingOrderPairComparison::DIFFERENT, $rows['jumlah_value_nota']['verdict']);
        $this->assertSame('Selisih Rp 250.000', $rows['jumlah_value_nota']['note']);
        $this->assertSame(TrackingOrderPairComparison::SAME, $rows['tanggal_nota']['verdict']);
        // Kurir mencatat terima 21 Nov, padahal dikirim 22 Nov
        $this->assertSame(TrackingOrderPairComparison::DIFFERENT, $rows['tanggal_diterima']['verdict']);
        $this->assertSame('Diterima sebelum tanggal kirim (22/11/2026)', $rows['tanggal_diterima']['note']);

        // Nominal yang sama belum membuktikan dua nama dealer menunjuk toko yang sama.
        $nickname = $this->order('2611000540', ['nama_dealer' => 'Pak Haji', 'jumlah_value_nota' => 1500000]);
        $dealerRow = collect($comparison->compare($nickname, $shipment))->firstWhere('field', 'nama_dealer');
        $this->assertSame(TrackingOrderPairComparison::DIFFERENT, $dealerRow['verdict']);
        $stranger = $this->order('2611000540', ['nama_dealer' => 'Lancar Cell', 'jumlah_value_nota' => 300000]);
        $this->assertSame(TrackingOrderPairComparison::DIFFERENT, collect($comparison->compare($stranger, $shipment))->firstWhere('field', 'nama_dealer')['verdict']);

        $summary = $comparison->summary($rows->values()->all());
        $this->assertSame('danger', $summary['color']);
        $this->assertSame('2 kolom kunci beda: Nominal, Tanggal diterima. Cek mana yang salah.', $summary['text']);

        // Nominal belum diisi kurir: bukan beda, tapi belum bisa dibandingkan
        $order->update(['jumlah_value_nota' => 0, 'tanggal_pengiriman' => '2026-11-23']);
        $rows = $comparison->compare($order->refresh(), $shipment);
        $this->assertSame(TrackingOrderPairComparison::MISSING, collect($rows)->firstWhere('field', 'jumlah_value_nota')['verdict']);
        $this->assertSame(['color' => 'warning', 'text' => 'Kolom yang terisi sinkron. Belum bisa dibandingkan: Nominal.'], $comparison->summary($rows));
    }

    public function test_both_menus_flag_a_manual_link_to_another_dealer_with_the_same_amount(): void
    {
        $shipment = $this->shipment('2611000541', 'PT. MEDIA SELULAR INDONESIA', 'CIREBON');
        $order = $this->order('2611000541', ['nama_dealer' => 'Sinar Mandiri']);
        app(TrackingOrderShipmentSyncService::class)->link($order, collect([$shipment]));

        $admin = $this->admin();
        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->assertSee('Tertaut · data berbeda')
            ->mountAction(TestAction::make('dataPengiriman')->table($order))
            ->assertMountedActionModalSee(['Ditautkan oleh admin.', 'Periksa nama dealer']);
        Livewire::actingAs($admin)
            ->test(ListCsaShipments::class)
            ->assertSee('Bukti terima · Tertaut · data berbeda')
            ->mountAction(TestAction::make('buktiTerima')->table($shipment))
            ->assertMountedActionModalSee(['Ditautkan oleh admin.', 'Periksa nama dealer']);
    }

    public function test_registered_alias_and_tax_adjusted_csa_price_are_consistent_only_for_a_linked_pair(): void
    {
        DealerAlias::remember('Pak Haji', 'Toko Abadi Jaya', DealerAlias::SOURCE_MANUAL);
        $shipment = $this->shipment('2611000542', 'PT. MEDIA SELULAR INDONESIA', 'CIREBON');
        $order = $this->order('2611000542', ['nama_dealer' => 'Pak Haji', 'jumlah_value_nota' => 1665000]);
        $comparison = app(TrackingOrderPairComparison::class);
        $shipment->refresh();
        $order->refresh();

        $data = $comparison->viewData($order, $shipment);
        $this->assertSame('success', $data['summary']['color']);
        $this->assertSame('Cocok', $data['summary']['label']);
        $rows = collect($data['rows'])->keyBy('field');
        $this->assertSame('Nama lain dealer ini (alias dealer terdaftar)', $rows['nama_dealer']['note']);
        $this->assertStringContainsString('1,11', $rows['jumlah_value_nota']['note']);

        app(TrackingOrderShipmentSyncService::class)->unlink($order, collect([$shipment]));
        $summary = $comparison->viewData($order, $shipment->refresh())['summary'];
        $this->assertSame('warning', $summary['color']);
        $this->assertSame('Belum tertaut', $summary['label']);
    }

    public function test_proof_of_delivery_follows_the_surat_jalan_access_rules(): void
    {
        $shipment = $this->shipment('2611000510', 'PT. MEDIA SELULAR INDONESIA', 'CIREBON');
        $courier = User::factory()->create();
        $this->order('2611000510', ['user_id' => $courier->id]);

        // Tanpa akses menu Surat Jalan: tidak ada bukti terima
        $shipmentOnly = $this->user(['ViewAny:CsaShipment']);
        Livewire::actingAs($shipmentOnly)
            ->test(ListCsaShipments::class)
            ->assertActionHidden(TestAction::make('buktiTerima')->table($shipment));

        // Punya akses Surat Jalan tapi bukan pencatatnya: sama seperti di menu Surat Jalan, tidak terlihat
        $otherUser = $this->user(['ViewAny:CsaShipment', 'ViewAny:TrackingOrder']);
        Livewire::actingAs($otherUser)
            ->test(ListCsaShipments::class)
            ->assertActionHidden(TestAction::make('buktiTerima')->table($shipment));

        $courier->givePermissionTo([
            Permission::findOrCreate('ViewAny:CsaShipment', 'web'),
            Permission::findOrCreate('ViewAny:TrackingOrder', 'web'),
        ]);
        Livewire::actingAs($courier)
            ->test(ListCsaShipments::class)
            ->assertActionVisible(TestAction::make('buktiTerima')->table($shipment));
    }

    public function test_surat_jalan_shows_its_paired_shipment(): void
    {
        $this->shipment('2611000520', 'PT. MEDIA SELULAR INDONESIA', 'CIREBON', [
            'nama_ekspedisi' => 'JNE',
            'no_resi_awb' => 'RESI-777',
        ]);
        $matched = $this->order('2611000520');
        $waiting = $this->order('2611000521');

        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->assertActionVisible(TestAction::make('dataPengiriman')->table($matched))
            ->assertActionHidden(TestAction::make('dataPengiriman')->table($waiting))
            ->assertSee('Cocok')
            ->mountAction(TestAction::make('dataPengiriman')->table($matched))
            ->assertMountedActionModalSee('CIREBON · PT. MEDIA SELULAR INDONESIA')
            ->assertMountedActionModalSee('JNE')
            ->assertMountedActionModalSee('RESI-777')
            ->assertMountedActionModalSeeHtml('search=2611000520')
            ->assertMountedActionModalSee(['Data Pengiriman: ', 'Abadi Jaya', 'TOKO ABADI JAYA']);

        Livewire::actingAs($admin)
            ->test(ViewTrackingOrder::class, ['record' => $matched->getRouteKey()])
            ->assertActionVisible('dataPengiriman');
    }

    public function test_branch_admin_only_sees_shipments_of_their_branch(): void
    {
        $this->shipment('2611000530', 'PT. MEDIA SELULAR INDONESIA', 'BANDUNG', ['nama_ekspedisi' => 'EKSPEDISI BANDUNG']);
        $branchAdmin = $this->user(['ViewAny:CsaShipment', 'ViewAny:TrackingOrder']);
        $branchAdmin->forceFill(['cabang' => 'CIREBON'])->save();
        $order = $this->order('2611000530', ['user_id' => $branchAdmin->id]);

        Livewire::actingAs($branchAdmin)
            ->test(ListTrackingOrders::class)
            ->mountAction(TestAction::make('dataPengiriman')->table($order))
            ->assertMountedActionModalSee('Tidak ada yang bisa ditampilkan')
            ->assertMountedActionModalDontSee('EKSPEDISI BANDUNG');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function shipment(string $noSj, string $badanUsaha, string $cabang, array $attributes = []): CsaShipment
    {
        return CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => $noSj,
            'badan_usaha' => $badanUsaha,
            'kode_gudang' => 'GM',
            'target_sheet' => $cabang,
            'tujuan_dealer' => 'TOKO ABADI JAYA',
            'total_nominal_sj' => 1500000,
            'tanggal_order' => '2026-11-19',
            'tanggal_kirim' => '2026-11-20',
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function order(string $noSj, array $attributes = []): TrackingOrder
    {
        return TrackingOrder::create([
            'no_sj' => $noSj,
            'nama_dealer' => 'Abadi Jaya',
            'jumlah_value_nota' => 1500000,
            'nama_pengirim' => 'Andi',
            'nama_penerima' => 'Siti',
            'foto_penerima' => 'tracking-orders/penerima/a.jpg',
            'foto_nota_sj' => 'tracking-orders/nota/a.jpg',
            'address' => 'Jl. Merdeka 1, Kota Cirebon',
            'latitude' => -6.7,
            'longitude' => 108.55,
            'tanggal_pengiriman' => '2026-11-21',
            'tanggal_nota' => '2026-11-19',
            ...$attributes,
        ]);
    }

    private function badanUsaha(string $kode): BadanUsaha
    {
        return BadanUsaha::query()->where('kode', $kode)->sole();
    }

    private function admin(): User
    {
        $role = Role::findOrCreate('super_admin', 'web');
        $role->givePermissionTo(collect(['ViewAny:CsaShipment', 'ViewAny:TrackingOrder', 'View:TrackingOrder'])
            ->map(fn (string $permission): Permission => Permission::findOrCreate($permission, 'web')));

        $admin = User::factory()->create();
        $admin->assignRole($role);

        return $admin;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function user(array $permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(collect($permissions)->map(fn (string $permission): Permission => Permission::findOrCreate($permission, 'web')));

        return $user;
    }
}
