<?php

namespace Tests\Feature;

use App\Filament\Resources\DealerReturnCategories\Pages\ManageDealerReturnCategories;
use App\Filament\Resources\DealerReturns\Pages\ManageDealerReturns;
use App\Jobs\SendDealerReturnWhatsAppJob;
use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use App\Models\User;
use Database\Seeders\DealerReturnCategorySeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class DealerReturnCategoryTest extends TestCase
{
    use RefreshDatabase;

    private DealerReturnCategory $doa;

    private array $contact = ['dealer' => 'Toko Jaya', 'pic' => 'Ayu', 'phone' => '081234567890', 'category' => 'DOA', 'declaration' => '1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $this->doa = DealerReturnCategory::where('code', 'DOA')->sole();
    }

    public function test_admin_can_create_a_category_and_an_independent_subcategory(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['ViewAny:DealerReturnCategory', 'Create:DealerReturnCategory', 'Update:DealerReturnCategory']);
        $this->actingAs($user);
        $modes = ['sale' => 'required'] + array_fill_keys(array_keys($this->doa->modes), 'hidden');
        Livewire::test(ManageDealerReturnCategories::class)
            ->assertSee('Tambah kategori')
            ->callAction('create', data: ['code' => 'garansi', 'name' => 'Klaim garansi', 'modes' => $modes])
            ->assertHasNoActionErrors();

        $parent = DealerReturnCategory::where('code', 'GARANSI')->sole();
        $this->assertTrue($parent->is_active);
        $this->assertNull($parent->parent_id);
        $this->assertEquals($modes, $parent->modes);
        $contact = ['category' => $parent->code] + $this->contact;
        $this->post(route('returns.store'), $contact)->assertSessionHasErrors('sale');

        Livewire::test(ManageDealerReturnCategories::class)
            ->callAction(TestAction::make('addSubcategory')->table($parent), data: [
                'code' => 'garansi-layar', 'name' => 'Kerusakan layar', 'description' => 'Piksel mati',
            ])->assertHasNoActionErrors();

        $child = $parent->activeChildren()->sole();
        $this->assertSame($parent->modes, $child->modes);
        Livewire::test(ManageDealerReturnCategories::class)
            ->assertActionHidden(TestAction::make('addSubcategory')->table($child))
            ->callAction(TestAction::make('edit')->table($child), data: [
                'modes' => ['front' => 'required', 'sale' => 'hidden'] + $modes,
            ])->assertHasNoActionErrors();
        $this->assertEquals($modes, $parent->fresh()->modes);
        $this->get(route('returns.create'))->assertOk()->assertDontSee(['Klaim garansi', 'Kerusakan layar', 'Piksel mati']);
        $this->post(route('returns.store'), $contact)->assertSessionHasErrors('subcategory');
        $this->post(route('returns.store'), $this->contact + ['subcategory' => $child->code])->assertSessionHasErrors('subcategory');
        $this->post(route('returns.store'), ['category' => $child->code] + $this->contact)->assertSessionHasErrors('category');
        $this->post(route('returns.store'), $contact + ['subcategory' => $child->code])
            ->assertSessionHasErrors('front')->assertSessionDoesntHaveErrors('sale');
        $this->post(route('returns.store'), $contact + [
            'subcategory' => $child->code, 'front' => UploadedFile::fake()->create('layar.jpg', 10, 'image/jpeg'),
        ])->assertSessionHasNoErrors();

        $claim = DealerReturn::sole();
        $this->assertSame('GARANSI-LAYAR', $claim->subcategory);
        $user->givePermissionTo(['ViewAny:DealerReturn', 'View:DealerReturn', 'Update:DealerReturn']);
        Livewire::test(ManageDealerReturns::class)
            ->filterTable('category', $parent->code)
            ->filterTable('subcategory', $child->code)
            ->assertCanSeeTableRecords([$claim])
            ->mountAction(TestAction::make('review')->table($claim))
            ->assertMountedActionModalSee(['Klaim garansi', 'Kerusakan layar']);
        $child->update(['name' => 'Nama baru', 'is_active' => false]);
        $this->get(route('returns.status', $claim->token))->assertOk()->assertSee('Kerusakan layar')->assertDontSee('Nama baru');
        $this->get(route('returns.create'))->assertDontSee('GARANSI-LAYAR');
        $this->post(route('returns.store'), $contact + ['subcategory' => $child->code])->assertSessionHasErrors('subcategory');
        $this->post(route('returns.store'), $contact)->assertSessionHasErrors('sale')->assertSessionDoesntHaveErrors('subcategory');
    }

    public function test_category_creation_validates_codes_and_hides_inactive_families(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['ViewAny:DealerReturnCategory', 'Create:DealerReturnCategory']);
        $this->actingAs($user);
        Livewire::test(ManageDealerReturnCategories::class)
            ->callAction('create', data: ['code' => 'doa', 'name' => 'Duplikat'])
            ->assertHasActionErrors(['code' => 'unique']);

        $child = DealerReturnCategory::factory()->create(['parent_id' => $this->doa->id]);
        $this->doa->update(['is_active' => false]);
        $this->get(route('returns.create'))->assertDontSee('Dead on Arrival')->assertDontSee($child->code);
        $this->post(route('returns.store'), $this->contact + ['subcategory' => $child->code])->assertSessionHasErrors('category');
        DealerReturnCategory::query()->update(['is_active' => false]);
        $this->get(route('returns.create'))->assertOk()->assertDontSee('Belum ada kategori retur aktif.')->assertSee('Kirim pengajuan');
    }

    public function test_fresh_returns_require_an_invoice_reason_and_sealed_box_photos_but_allow_old_stock(): void
    {
        $category = DealerReturnCategory::where('code', 'FRESH')->sole();
        $fields = $category->formFields();
        $keys = array_column($fields, 'label');
        $this->assertEqualsCanonicalizing([
            'Nomor faktur', 'Tanggal pembelian', 'Merek', 'Tipe, warna, dan kapasitas', 'IMEI utama',
            'Faktur pembelian', 'Label IMEI dus', 'Alasan retur', 'Dus tampak depan', 'Dus tampak belakang', 'Segel pabrik utuh',
        ], $keys);
        $this->get(route('returns.create'))->assertOk()
            ->assertDontSee(['FRESH · Retur Fresh', 'data-earliest-purchase', 'name="category"', 'name="subcategory"'], false);

        $contact = ['category' => 'FRESH'] + $this->contact;
        $this->post(route('returns.store'), $contact)->assertSessionHasErrors(array_keys($fields))
            ->assertSessionDoesntHaveErrors(['complaint', 'damage', 'unboxing', 'issue', 'sold_at', 'sale', 'front', 'back', 'accessories']);
        $this->post(route('returns.store'), $contact + ['purchased_at' => today()->addDay()->toDateString()])
            ->assertSessionHasErrors('purchased_at');

        $data = $contact + [
            'invoice' => 'INV-FRESH', 'brand' => 'Samsung', 'product' => 'Galaxy A36', 'imei' => '123456789012345',
            'purchased_at' => today()->subDays(120)->toDateString(),
            'damage_types' => ['Lainnya'], 'activated_at' => 'invalid', 'service_location' => 'ignored',
        ];
        foreach ($fields as $key => $field) {
            if ($field['type'] === 'photo') {
                $data[$key] = UploadedFile::fake()->create($key.'.jpg', 10, 'image/jpeg');
            } elseif ($field['label'] === 'Alasan retur') {
                $data[$key] = 'Stok belum terjual';
            }
        }
        $this->post(route('returns.store'), $data)->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $this->assertSame('FRESH', $claim->category);
        $this->assertSame('pending', $claim->status);
        $this->assertSame(['Stok belum terjual'], collect($claim->additional_data)->except('declaration')->values()->all());
        $this->assertCount(5, $claim->evidence);
        $this->assertNull($claim->complaint);
        $this->get(route('returns.status', $claim->token))->assertOk()->assertSee('Retur Fresh');
    }

    public function test_a_hidden_purchase_date_does_not_block_a_required_sale_date(): void
    {
        $this->doa->update(['modes' => ['sold_at' => 'required'] + array_fill_keys(array_keys($this->doa->modes), 'hidden')]);
        $this->post(route('returns.store'), $this->contact)
            ->assertSessionHasErrors(['sold_at'])->assertSessionDoesntHaveErrors(['purchased_at']);

        $this->post(route('returns.store'), $this->contact + [
            'purchased_at' => today()->addDay()->toDateString(),
            'sold_at' => today()->toDateString(),
        ])->assertSessionHasNoErrors();

        $claim = DealerReturn::sole();
        $this->assertNull($claim->purchased_at);
        $this->assertTrue($claim->sold_at->isToday());
        $this->assertSame([], $claim->evidence);
    }

    public function test_master_access_is_separate_from_review_permission(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['ViewAny:DealerReturn', 'Update:DealerReturn']);
        $this->actingAs($user)->get(route('filament.admin.resources.master-retur.index'))->assertForbidden();

        $user->givePermissionTo('ViewAny:DealerReturnCategory');
        Livewire::test(ManageDealerReturnCategories::class)
            ->assertCanSeeTableRecords(DealerReturnCategory::all())
            ->assertActionHidden(TestAction::make('edit')->table($this->doa))
            ->assertActionHidden(TestAction::make('delete')->table($this->doa))
            ->assertActionHidden('create')
            ->assertActionHidden(TestAction::make('addSubcategory')->table($this->doa));
    }

    public function test_delete_permission_is_separate_and_guards_subcategories_and_used_categories(): void
    {
        $unused = DealerReturnCategory::factory()->create(['code' => 'TESTDEL', 'name' => 'Kategori Tes Hapus']);
        $parent = DealerReturnCategory::factory()->create(['code' => 'TESTPAR', 'name' => 'Induk Tes']);
        $child = DealerReturnCategory::factory()->create(['code' => 'TESTCHD', 'name' => 'Anak Tes', 'parent_id' => $parent->id, 'is_active' => false]);
        $used = DealerReturnCategory::factory()->create(['code' => 'TESTUSD', 'name' => 'Dipakai Retur']);
        DealerReturn::factory()->create(['category' => $used->code]);

        $viewer = User::factory()->create();
        $viewer->givePermissionTo(['ViewAny:DealerReturnCategory', 'Create:DealerReturnCategory', 'Update:DealerReturnCategory']);
        $this->actingAs($viewer);

        Livewire::test(ManageDealerReturnCategories::class)
            ->assertActionVisible('create')
            ->assertActionVisible(TestAction::make('edit')->table($unused))
            ->assertActionHidden(TestAction::make('delete')->table($unused));

        $deleter = User::factory()->create();
        $deleter->givePermissionTo(['ViewAny:DealerReturnCategory', 'Delete:DealerReturnCategory']);
        $this->actingAs($deleter);

        Livewire::test(ManageDealerReturnCategories::class)
            ->assertActionHidden('create')
            ->assertActionHidden(TestAction::make('edit')->table($unused))
            ->assertActionVisible(TestAction::make('delete')->table($unused))
            ->callAction(TestAction::make('delete')->table($parent))
            ->assertNotified('Kategori tidak bisa dihapus')
            ->callAction(TestAction::make('delete')->table($used))
            ->assertNotified('Kategori tidak bisa dihapus')
            ->callAction(TestAction::make('delete')->table($child))
            ->assertNotified('Kategori dihapus')
            ->callAction(TestAction::make('delete')->table($parent))
            ->assertNotified('Kategori dihapus')
            ->callAction(TestAction::make('delete')->table($unused))
            ->assertNotified('Kategori dihapus');

        $this->assertDatabaseMissing('dealer_return_categories', ['id' => $child->id]);
        $this->assertDatabaseMissing('dealer_return_categories', ['id' => $parent->id]);
        $this->assertDatabaseMissing('dealer_return_categories', ['id' => $unused->id]);
        $this->assertDatabaseHas('dealer_return_categories', ['id' => $used->id]);
    }

    public function test_admin_can_change_only_doa_to_require_two_photos(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['ViewAny:DealerReturnCategory', 'Update:DealerReturnCategory']);
        $this->actingAs($user);

        $modes = ['front' => 'required', 'sale' => 'required', 'imei' => 'optional'] + array_fill_keys(array_keys($this->doa->modes), 'hidden');
        Livewire::test(ManageDealerReturnCategories::class)
            ->assertSee(['FISIK', 'DOA', 'DAP', 'Retur Fresh', 'Atur kolom'])
            ->callAction(TestAction::make('edit')->table($this->doa), data: [
                'modes' => $modes,
                'extras' => [['label' => 'Nama sales', 'type' => 'text', 'mode' => 'optional']],
            ])->assertHasNoActionErrors();

        $this->seed(DealerReturnCategorySeeder::class);
        $this->assertDatabaseCount('dealer_return_categories', 4);
        $this->get(route('returns.create'))->assertOk()->assertSee('Nama Sales')->assertDontSee('Nota konsumen');
        $this->assertCount(4, $this->doa->refresh()->formFields());
        $this->assertSame('required', DealerReturnCategory::where('code', 'FISIK')->sole()->formFields()['damage']['mode']);
        $this->assertSame('required', DealerReturnCategory::where('code', 'DAP')->sole()->formFields()['sold_at']['mode']);

        $this->post(route('returns.store'), $this->contact)->assertSessionHasErrors(['front', 'sale'])
            ->assertSessionDoesntHaveErrors(['imei', 'issue', 'purchased_at', 'complaint']);

        $this->post(route('returns.store'), $this->contact + [
            'front' => UploadedFile::fake()->create('unit.jpg', 10, 'image/jpeg'),
            'sale' => UploadedFile::fake()->create('nota.png', 10, 'image/png'),
            'issue' => UploadedFile::fake()->create('ignored.mp4', 10, 'video/mp4'),
            'invoice' => 'IGNORED',
        ])->assertSessionHasNoErrors();

        $claim = DealerReturn::sole();
        $this->assertNull($claim->invoice);
        $this->assertNull($claim->active_imei);
        $this->assertEqualsCanonicalizing(['sale', 'front'], array_keys($claim->evidence));
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->get(route('returns.status', $claim->token))->assertOk();
        $user->givePermissionTo(['ViewAny:DealerReturn', 'View:DealerReturn', 'Update:DealerReturn']);
        Livewire::test(ManageDealerReturns::class)
            ->mountAction(TestAction::make('review')->table($claim))
            ->assertMountedActionModalSee(['Nota konsumen', 'Unit tampak depan']);
    }

    public function test_additional_fields_are_validated_and_keep_original_labels_when_settings_change(): void
    {
        $this->doa->update([
            'modes' => array_fill_keys(array_keys($this->doa->modes), 'hidden'),
            'extras' => [
                ['label' => 'Nomor seri', 'type' => 'text', 'mode' => 'required'],
                ['label' => 'Tanggal aktivasi', 'type' => 'date', 'mode' => 'optional'],
                ['label' => 'Foto segel', 'type' => 'photo', 'mode' => 'required'],
                ['label' => 'Video tes', 'type' => 'video', 'mode' => 'optional'],
            ],
        ]);
        [$serial, $date, $photo, $video] = array_keys($this->doa->formFields());
        $this->post(route('returns.store'), $this->contact + [
            $photo => UploadedFile::fake()->create('test.mp4', 20, 'video/mp4'),
            $date => 'invalid',
        ])->assertSessionHasErrors([$serial, $photo, $date]);

        $this->post(route('returns.store'), $this->contact + [
            $serial => 'AB-123',
            $photo => UploadedFile::fake()->create('segel.jpg', 10, 'image/jpeg'),
            $video => UploadedFile::fake()->create('tes.mp4', 20, 'video/mp4'),
        ])->assertSessionHasNoErrors();
        $this->doa->update(['extras' => []]);
        $claim = DealerReturn::sole();
        $this->assertSame('AB-123', $claim->additional_data[$serial]);
        $this->get(route('returns.create'))->assertDontSee('Foto segel');
        $this->get(route('returns.evidence', [$claim, $photo]))->assertForbidden();

        $user = User::factory()->create();
        $user->givePermissionTo(['ViewAny:DealerReturn', 'View:DealerReturn', 'Update:DealerReturn']);
        $this->actingAs($user);
        Livewire::test(ManageDealerReturns::class)
            ->mountAction(TestAction::make('review')->table($claim))
            ->assertMountedActionModalSee(['Nomor seri', 'AB-123', 'Foto segel', 'Video tes', route('returns.evidence', [$claim, $video])]);
        $this->get(route('returns.evidence', [$claim, $photo]))->assertOk();
    }
}
