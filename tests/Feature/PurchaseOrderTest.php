<?php

namespace Tests\Feature;

use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Models\PurchaseOrder;
use App\Models\User;
use Database\Seeders\PurchaseOrderSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_access_purchase_orders_index(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $response = $this->actingAs($admin)->get('/admin/purchase-orders');
        $response->assertStatus(200);
    }

    public function test_purchase_orders_can_be_seeded_and_queried(): void
    {
        $this->seed();
        $this->seed(PurchaseOrderSeeder::class);

        $this->assertDatabaseHas('purchase_orders', [
            'no_po' => 'PO-202609-0012',
            'no_do' => 'SJ-MKM-8821',
            'nama_supplier' => 'PT Sumber Makmur Pratama',
            'status_penerimaan' => 'Lengkap',
            'status_verifikasi_finance' => 'Disetujui',
        ]);

        $po = PurchaseOrder::where('no_po', 'PO-202609-0012')->firstOrFail();
        $this->assertSame('GUDANG MSIS BANDUNG', $po->nama_gudang);
    }

    public function test_super_admin_can_access_create_and_view_purchase_order(): void
    {
        $this->seed();
        $this->seed(PurchaseOrderSeeder::class);

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $po = PurchaseOrder::firstOrFail();

        $createResponse = $this->actingAs($admin)->get('/admin/purchase-orders/create');
        $createResponse->assertStatus(200);

        $viewResponse = $this->actingAs($admin)->get("/admin/purchase-orders/{$po->id}");
        $viewResponse->assertOk()->assertSee(['Tidak ada lampiran', 'Tidak ada resi']);
    }

    public function test_purchase_order_photos_link_to_their_original_files_in_a_new_tab(): void
    {
        $this->seed();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        config(['filesystems.default' => 'public', 'filament.default_filesystem_disk' => 'public']);
        $disk = Storage::fake('public');
        $photos = [
            'foto_do' => 'purchase-orders/do/document.jpg',
            'foto_resi' => 'purchase-orders/resi/receipt.jpg',
            'foto_penerimaan' => 'purchase-orders/penerimaan/delivery.jpg',
        ];
        foreach ($photos as $path) {
            $disk->put($path, 'photo');
        }

        $order = PurchaseOrder::factory()->create($photos);
        $detail = $this->actingAs($admin)->get("/admin/purchase-orders/{$order->id}")->assertOk();

        foreach ($photos as $path) {
            $detail->assertSee('<a href="'.$disk->url($path).'" target="_blank"><img ', false);
        }

        Livewire::test(ListPurchaseOrders::class)
            ->assertSeeHtml('<a href="'.$disk->url($order->foto_penerimaan).'" target="_blank"><img ');
    }

    public function test_private_photos_have_temporary_links_and_missing_files_have_no_link(): void
    {
        $this->seed();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        config(['filesystems.default' => 'local', 'filament.default_filesystem_disk' => 'local']);
        $disk = Storage::fake('local');
        $order = PurchaseOrder::factory()->create([
            'foto_do' => 'purchase-orders/do/document.jpg',
            'foto_resi' => 'purchase-orders/resi/missing.jpg',
        ]);
        $disk->put($order->foto_do, 'photo');

        $this->actingAs($admin)->get("/admin/purchase-orders/{$order->id}")
            ->assertOk()
            ->assertSee('href="'.url($order->foto_do).'?expiration=', false)
            ->assertSee('Tidak ada resi')
            ->assertDontSee('missing.jpg');
    }

    public function test_panel_user_only_sees_their_own_purchase_orders_like_the_mobile_app(): void
    {
        $permissions = collect(['ViewAny', 'View'])
            ->map(fn (string $ability): Permission => Permission::findOrCreate("{$ability}:PurchaseOrder", 'web'));
        $staff = User::factory()->create();
        $staff->assignRole(Role::findOrCreate('panel_user', 'web'));
        $staff->givePermissionTo($permissions);

        $ownOrder = PurchaseOrder::factory()->create(['user_id' => $staff->id]);
        $otherOrder = PurchaseOrder::factory()->create(['user_id' => User::factory()->create()->id]);

        $this->actingAs($staff);

        Livewire::test(ListPurchaseOrders::class)
            ->assertCanSeeTableRecords([$ownOrder])
            ->assertCanNotSeeTableRecords([$otherOrder]);

        $this->get("/admin/purchase-orders/{$ownOrder->id}")->assertOk();
        $this->get("/admin/purchase-orders/{$otherOrder->id}")->assertNotFound();
    }
}
