<?php

namespace Tests\Feature;

use App\Filament\Pages\MasterForm;
use App\Filament\Resources\DealerReturnCategories\DealerReturnCategoryResource;
use App\Filament\Resources\DealerReturns\Pages\ManageDealerReturns;
use App\Jobs\SendDealerReturnWhatsAppJob;
use App\Models\AppSetting;
use App\Models\DealerReturn;
use App\Models\User;
use App\Support\DealerReturnForm;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DealerReturnMasterFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
    }

    private function editor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $user->givePermissionTo(['ViewAny:DealerReturnCategory', 'Update:DealerReturnCategory', 'ViewAny:DealerReturn', 'View:DealerReturn']);

        return $user;
    }

    public function test_only_a_master_editor_can_open_the_new_page(): void
    {
        $url = route('filament.admin.pages.master-form');
        $reviewer = User::factory()->create();
        $reviewer->assignRole(Role::findOrCreate('panel_user', 'web'));
        $reviewer->givePermissionTo(['ViewAny:DealerReturn', 'Update:DealerReturn', 'ViewAny:DealerReturnCategory']);
        $this->actingAs($reviewer)->get($url)->assertForbidden();
        $this->actingAs($this->editor())->get($url)->assertOk()->assertSee(['Master Form', 'Tambah pertanyaan', 'Simpan perubahan']);
        $this->assertSame('Master Data', MasterForm::getNavigationGroup());
        $this->assertFalse(DealerReturnCategoryResource::shouldRegisterNavigation());
    }

    public function test_published_fields_are_validated_stored_and_kept_with_the_original_submission(): void
    {
        $this->actingAs($editor = $this->editor());
        Livewire::test(MasterForm::class)
            ->set('data.title', 'Retur unit dealer')
            ->set('data.fields.sales_name.label', 'Nama sales area')
            ->set('data.fields.sales_name.mode', 'required')
            ->set('data.fields.memory.mode', 'hidden')
            ->set('data.fields.damage_types.mode', 'required')
            ->set('data.fields.imei.mode', 'hidden')
            ->set('data.extras', [
                ['label' => 'Lokasi pengambilan', 'type' => 'select', 'mode' => 'required', 'options' => "Toko\nDepo"],
                ['label' => 'Hari operasional', 'type' => 'multiple', 'mode' => 'required', 'options' => "Senin\nSelasa"],
                ['label' => 'Foto dus', 'type' => 'photo', 'mode' => 'required'],
                ['label' => 'Kolom lama', 'type' => 'text', 'mode' => 'hidden'],
            ])->call('save')->assertHasNoErrors();
        auth()->logout();
        $this->get(route('returns.create'))->assertOk()->assertSee(['Retur unit dealer', 'Nama sales area', 'IMEI 1', 'Foto dus'])
            ->assertSeeInOrder(['Lokasi pengambilan', 'Toko', 'Hari operasional', 'Senin'])
            ->assertDontSee(['RAM / Memori', 'Kolom lama', 'Kategori retur']);
        $keys = collect(DealerReturnForm::fields())->mapWithKeys(fn (array $field, string $key): array => [$field['label'] => $key]);
        $place = $keys['Lokasi pengambilan'];
        $days = $keys['Hari operasional'];
        $photo = $keys['Foto dus'];
        $this->post(route('returns.store'), [$place => 'Tidak dikenal', $days => ['Rabu']])
            ->assertSessionHasErrors(['sales_name', 'imei', 'damage_types', $place, $days.'.0', $photo]);
        $this->post(route('returns.store'), ['category' => 'DOA'])->assertSessionHasErrors('category');
        $this->post(route('returns.store'), [
            'dealer' => 'Contoh Jaya', 'pic' => 'Ayu', 'phone' => '081234567890', 'sales_name' => 'Rani',
            'invoice' => 'INV-100', 'purchased_at' => today()->toDateString(), 'imei' => '012345678901234',
            'brand' => 'Samsung', 'product' => 'A36', 'complaint' => 'Kamera mati', 'damage_types' => ['Kamera'],
            'receipt' => UploadedFile::fake()->image('nota.jpg'), 'label' => UploadedFile::fake()->image('imei.jpg'),
            'damage' => UploadedFile::fake()->image('rusak.jpg'), 'declaration' => '1', 'memory' => 'hidden',
            $place => 'Toko', $days => ['Senin', 'Selasa'], $photo => UploadedFile::fake()->image('dus.jpg'),
        ])->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $this->assertSame(['Senin', 'Selasa'], $claim->additional_data[$days]);
        $this->assertArrayNotHasKey('memory', $claim->additional_data);
        Storage::disk('local')->assertExists($claim->evidence[$photo]);

        $this->actingAs($editor);
        Livewire::test(MasterForm::class)->set('data.extras', [])->call('save')->assertHasNoErrors();
        $this->get(route('returns.create'))->assertDontSee('Lokasi pengambilan');
        Livewire::test(ManageDealerReturns::class)->mountAction(TestAction::make('detail')->table($claim))
            ->assertMountedActionModalSee(['Nama sales area', 'Lokasi pengambilan', 'Senin, Selasa', 'Foto dus']);
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertSee(['Lokasi pengambilan', 'Senin, Selasa']);
        $this->post(route('returns.track.logout'));
        $this->get(route('returns.status', $claim->token))->assertDontSee('Lokasi pengambilan');
    }

    public function test_invalid_question_choices_cannot_replace_the_published_form(): void
    {
        $this->actingAs($this->editor());
        Livewire::test(MasterForm::class)
            ->set('data.extras', [['label' => 'Tujuan', 'type' => 'select', 'mode' => 'required', 'options' => "Depo\nDepo"]])
            ->call('save')->assertHasErrors(['data.extras']);
        $this->assertNull(AppSetting::getValue(DealerReturnForm::SETTING));
    }

    public function test_editor_can_add_edit_and_delete_fields_and_choices_within_each_section(): void
    {
        $this->actingAs($editor = $this->editor());

        Livewire::test(MasterForm::class)
            ->set('data.fields.city.mode', 'hidden')
            ->set('data.fields.unit_status.options', "Baru segel\nUnit display")
            ->set('data.group_extras.dealer', [
                ['label' => 'Area cabang', 'type' => 'select', 'mode' => 'required', 'options' => "Jawa Barat\nJawa Tengah"],
            ])
            ->set('data.group_extras.attachments', [
                ['label' => 'Foto kartu garansi', 'type' => 'photo', 'mode' => 'required'],
            ])
            ->call('save')
            ->assertHasNoErrors();

        auth()->logout();

        $this->get(route('returns.create'))
            ->assertOk()
            ->assertSeeInOrder(['Data Dealer', 'Area cabang', 'Data Barang'])
            ->assertSee(['Baru segel', 'Unit display', 'Foto kartu garansi'])
            ->assertDontSee(['Segel utuh', 'name="city"'], false);

        $fields = DealerReturnForm::fields();
        $branchKey = collect($fields)->search(fn (array $f): bool => $f['label'] === 'Area cabang');
        $warrantyKey = collect($fields)->search(fn (array $f): bool => $f['label'] === 'Foto kartu garansi');

        $this->post(route('returns.store'), [
            'dealer' => 'Toko Submenu', 'pic' => 'Budi', 'phone' => '081234567890',
            'invoice' => 'INV-200', 'purchased_at' => today()->toDateString(), 'imei' => '112233445566778',
            'brand' => 'Tecno', 'product' => 'Camon 50', 'complaint' => 'Layar berkedip',
            'unit_status' => 'Unit display',
            $branchKey => 'Jawa Barat',
            'receipt' => UploadedFile::fake()->image('nota.jpg'),
            'label' => UploadedFile::fake()->image('imei.jpg'),
            'damage' => UploadedFile::fake()->image('rusak.jpg'),
            $warrantyKey => UploadedFile::fake()->image('garansi.jpg'),
            'declaration' => '1',
        ])->assertSessionHasNoErrors();

        $claim = DealerReturn::sole();
        $this->assertSame('Jawa Barat', $claim->additional_data[$branchKey]);
        $this->assertSame('Unit display', $claim->additional_data['unit_status']);
        Storage::disk('local')->assertExists($claim->evidence[$warrantyKey]);

        // Hapus kolom tambahan & pulihkan kolom bawaan
        $this->actingAs($editor);
        Livewire::test(MasterForm::class)
            ->set('data.fields.city.mode', 'optional')
            ->set('data.group_extras.dealer', [])
            ->set('data.group_extras.attachments', [])
            ->call('save')
            ->assertHasNoErrors();

        auth()->logout();
        $this->get(route('returns.create'))
            ->assertOk()
            ->assertSee('name="city"', false)
            ->assertDontSee(['Area cabang', 'Foto kartu garansi']);
    }
}
