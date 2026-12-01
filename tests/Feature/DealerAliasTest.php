<?php

namespace Tests\Feature;

use App\Filament\Resources\DealerAliases\Pages\ManageDealerAliases;
use App\Filament\Resources\TrackingOrders\Pages\ListTrackingOrders;
use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\DealerAlias;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\DealerMatcher;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Alias dealer dari data produksi: kurir menulis nama PT, laporan menulis nama toko (atau sebaliknya).
 */
class DealerAliasTest extends TestCase
{
    use RefreshDatabase;

    public function test_alias_replaces_only_the_dealer_name_requirement(): void
    {
        $shipment = $this->shipment('2610006808', 'SMART CELL', 90418000);
        $order = $this->order('2610006808', 'CV mitra mandiri sukses', 90418000);
        $this->assertNull($shipment->refresh()->tracking_order_id);

        DealerAlias::create(['courier_dealer' => 'cv  Mitra Mandiri Sukses', 'report_dealer' => 'smart cell']);

        // Disimpan rapi, dan surat jalannya langsung dicocokkan ulang
        $this->assertDatabaseHas('dealer_aliases', ['courier_dealer' => 'CV MITRA MANDIRI SUKSES', 'report_dealer' => 'SMART CELL']);
        $this->assertSame($order->id, $shipment->refresh()->tracking_order_id);

        // Ejaan kurir yang sedikit beda tetap dikenali; harga beda tetap tidak tertaut
        $typo = $this->order('2610006809', 'CV mitra mandiri suksess', 44850000);
        $other = $this->shipment('2610006809', 'SMART CELL', 44850000);
        $this->assertSame($typo->id, $other->refresh()->tracking_order_id);

        $wrongPrice = $this->shipment('2610006810', 'SMART CELL', 1000000);
        $this->order('2610006810', 'CV mitra mandiri sukses', 2000000);
        $this->assertNull($wrongPrice->refresh()->tracking_order_id);
    }

    public function test_deleting_an_alias_releases_the_links_it_made(): void
    {
        $alias = DealerAlias::create(['courier_dealer' => 'ENDARVK', 'report_dealer' => 'OMEGA CELL']);
        $shipment = $this->shipment('2610006427', 'OMEGA CELL', 8004000);
        $this->order('2610006427', 'ENDARVK', 8004000);
        $this->assertNotNull($shipment->refresh()->tracking_order_id);

        $alias->delete();

        $this->assertNull($shipment->refresh()->tracking_order_id);
    }

    public function test_names_that_differ_only_by_spaces_need_no_alias(): void
    {
        $this->assertTrue(DealerMatcher::isSameSpelling('PT. JAYAPHONE', 'PT JAYA PHONE'));
        $this->assertTrue(DealerMatcher::isSameSpelling('AKPONSEL', 'AK PONSEL'));
        $this->assertFalse(DealerMatcher::isSameSpelling('AACELL', 'AA SELULAR'));
    }

    public function test_admin_link_remembers_the_dealer_name_for_the_next_surat_jalan(): void
    {
        $first = $this->shipment('2611000075', 'PT. DUBAI GROUP INDONESIA', 65209000);
        $order = $this->order('2611000075', 'DUBAI SMARTPHONE', 65209000);
        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->callAction(TestAction::make('linkShipments')->table($order), data: ['shipment_ids' => [$first->id], 'remember_dealer' => true])
            ->assertHasNoFormErrors();

        $alias = DealerAlias::query()->sole();
        $this->assertSame('DUBAI SMARTPHONE', $alias->courier_dealer);
        $this->assertSame('PT. DUBAI GROUP INDONESIA', $alias->report_dealer);
        $this->assertSame(DealerAlias::SOURCE_LINK, $alias->source);
        $this->assertSame($admin->id, $alias->created_by);

        $next = $this->shipment('2611000076', 'PT. DUBAI GROUP INDONESIA', 12000000);
        $nextOrder = $this->order('2611000076', 'Dubai Smartphone', 12000000);
        $this->assertSame($nextOrder->id, $next->refresh()->tracking_order_id);
        $this->assertSame(CsaShipment::LINK_AUTO, $next->link_source);
    }

    public function test_admin_link_without_remembering_adds_no_alias(): void
    {
        $shipment = $this->shipment('2611000080', 'SMART CELL', 5000000);
        $order = $this->order('2611000080', 'Salah Tulis Total', 5000000);

        Livewire::actingAs($this->admin())
            ->test(ListTrackingOrders::class)
            ->callAction(TestAction::make('linkShipments')->table($order), data: ['shipment_ids' => [$shipment->id]])
            ->assertHasNoFormErrors();

        $this->assertSame($order->id, $shipment->refresh()->tracking_order_id);
        $this->assertSame(0, DealerAlias::query()->count());
    }

    public function test_admin_approves_suggested_aliases_from_the_data(): void
    {
        $smart = $this->shipment('2610006808', 'SMART CELL', 90418000);
        $this->order('2610006808', 'CV mitra mandiri sukses', 90418000);
        $omega = $this->shipment('2610006427', 'OMEGA CELL', 8004000);
        $this->order('2610006427', 'ENDARVK', 8004000);
        // Harga beda: bukan saran
        $this->shipment('2610006500', 'TOKO LAIN', 1000000);
        $this->order('2610006500', 'Toko Kurir', 2000000);

        $page = Livewire::actingAs($this->admin())
            ->test(ManageDealerAliases::class)
            ->mountAction('suggestAliases')
            ->assertMountedActionModalSee(['CV MITRA MANDIRI SUKSES', 'SMART CELL', 'ENDARVK', 'OMEGA CELL', '1 surat jalan: 2610006808'])
            ->assertMountedActionModalDontSee('TOKO KURIR');

        $page->fillForm(['pairs' => [md5("ENDARVK\0OMEGA CELL")]])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('1 alias dealer disimpan');

        $this->assertSame(DealerAlias::SOURCE_SUGGESTION, DealerAlias::query()->sole()->source);
        $this->assertNotNull($omega->refresh()->tracking_order_id);
        $this->assertNull($smart->refresh()->tracking_order_id);
    }

    public function test_alias_menu_needs_permission(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(Permission::findOrCreate('ViewAny:DealerAlias', 'web'));

        Livewire::actingAs($viewer)
            ->test(ManageDealerAliases::class)
            ->assertActionHidden('suggestAliases')
            ->assertActionHidden('create');
    }

    private function shipment(string $noSj, string $dealer, float $nominal): CsaShipment
    {
        return CsaShipment::create([
            'source' => CsaShipment::SOURCE_SPREADSHEET,
            'no_sj' => $noSj,
            'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA',
            'kode_gudang' => 'SPREADSHEET',
            'target_sheet' => 'CIREBON',
            'tujuan_dealer' => $dealer,
            'total_nominal_sj' => $nominal,
            'tanggal_kirim' => '2026-10-20',
        ]);
    }

    private function order(string $noSj, string $dealer, float $nominal): TrackingOrder
    {
        return TrackingOrder::create([
            'no_sj' => $noSj,
            'badan_usaha_id' => BadanUsaha::query()->where('kode', 'MSI')->value('id'),
            'nama_dealer' => $dealer,
            'jumlah_value_nota' => $nominal,
            'nama_penerima' => 'Siti',
            'tanggal_pengiriman' => '2026-10-21',
        ]);
    }

    private function admin(): User
    {
        $role = Role::findOrCreate('super_admin', 'web');

        foreach (['Update:CsaShipment', 'ViewAny:TrackingOrder', 'Update:TrackingOrder', 'ViewAny:DealerAlias', 'Create:DealerAlias', 'Update:DealerAlias', 'Delete:DealerAlias'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $admin = User::factory()->create();
        $admin->assignRole($role);

        return $admin;
    }
}
