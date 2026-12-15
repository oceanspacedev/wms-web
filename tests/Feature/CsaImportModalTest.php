<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CsaImports\Pages\ListCsaImports;
use App\Jobs\ProcessCsaImportJob;
use App\Jobs\SyncToGoogleSheetJob;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CsaImportModalTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate([
            'name' => Utils::getSuperAdminName(),
            'guard_name' => 'web',
        ]);

        Permission::firstOrCreate([
            'name' => 'ViewAny:CsaImport',
            'guard_name' => 'web',
        ]);
        Permission::firstOrCreate([
            'name' => 'Create:CsaImport',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo(['ViewAny:CsaImport', 'Create:CsaImport']);

        $this->user = User::factory()->create();
        $this->user->assignRole($role);
    }

    public function test_create_action_opens_modal_without_page_url(): void
    {
        $this->actingAs($this->user);

        Livewire::test(ListCsaImports::class)
            ->assertActionVisible('create')
            ->mountAction('create')
            ->assertActionMounted('create');
    }

    public function test_can_create_csa_import_via_modal_action(): void
    {
        Queue::fake();
        Storage::fake('local');

        $this->actingAs($this->user);

        $fakeFile = UploadedFile::fake()->create('sales_september_2026.xlsx', 100, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        Livewire::test(ListCsaImports::class)
            ->callAction('create', [
                'excel_file' => $fakeFile,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('File berhasil diunggah');

        $this->assertDatabaseHas('csa_imports', [
            'user_id' => $this->user->id,
            'status' => 'pending',
        ]);

        // Data hanya masuk ke web (Data Pengiriman), tidak lagi dikirim ke Google Spreadsheet
        Queue::assertPushed(ProcessCsaImportJob::class, function (ProcessCsaImportJob $job): bool {
            return $job->autoSyncToSheet === false;
        });

        // Upload tidak lagi memproses/menyinkronkan di dalam request
        Queue::assertNotPushed(SyncToGoogleSheetJob::class);
    }

    public function test_can_upload_multiple_excel_files_at_once_via_modal_action(): void
    {
        Queue::fake();
        Storage::fake('local');

        $this->actingAs($this->user);

        $firstFile = UploadedFile::fake()->create('PENJUALAN_CVCS_DES_2026.xlsx', 100, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $secondFile = UploadedFile::fake()->create('REALISASI_TO_CVCS_DES_2026.xlsx', 120, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $thirdFile = UploadedFile::fake()->create('REALISASI_TO_CS_ONLINE_DES_2026.xlsx', 80, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        Livewire::test(ListCsaImports::class)
            ->callAction('create', [
                'excel_file' => [$firstFile, $secondFile, $thirdFile],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('File berhasil diunggah');

        $this->assertDatabaseCount('csa_imports', 3);
        $this->assertDatabaseHas('csa_imports', [
            'user_id' => $this->user->id,
            'file_name' => 'PENJUALAN_CVCS_DES_2026.xlsx',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('csa_imports', [
            'user_id' => $this->user->id,
            'file_name' => 'REALISASI_TO_CVCS_DES_2026.xlsx',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('csa_imports', [
            'user_id' => $this->user->id,
            'file_name' => 'REALISASI_TO_CS_ONLINE_DES_2026.xlsx',
            'status' => 'pending',
        ]);

        Queue::assertPushed(ProcessCsaImportJob::class, 3);
        Queue::assertNotPushed(SyncToGoogleSheetJob::class);
    }

    public function test_admin_table_pages_include_sticky_horizontal_scrollbar_script(): void
    {
        $this->actingAs($this->user)
            ->get('/admin/csa-imports')
            ->assertOk()
            ->assertSee('wms-sticky-table-scrollbar', false);
    }
}
