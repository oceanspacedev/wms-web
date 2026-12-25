<?php

use BezhanSalleh\FilamentShield\Support\Utils;
use Database\Seeders\DealerReturnCategorySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = ['ViewAny:DealerReturnCategory', 'Update:DealerReturnCategory'];

    public function up(): void
    {
        Schema::create('dealer_return_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 8)->unique();
            $table->json('modes');
            $table->json('extras');
            $table->timestamps();
        });

        Schema::table('dealer_returns', function (Blueprint $table): void {
            $this->changeUnitFields($table, true);
            $table->json('form_fields')->nullable();
            $table->json('additional_data')->nullable();
        });

        (new DealerReturnCategorySeeder)->run();

        $permissions = array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), self::PERMISSIONS);
        Role::where('name', Utils::getSuperAdminName())->where('guard_name', 'web')->first()?->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table('dealer_returns')->whereNotNull('form_fields')->exists()) {
            throw new RuntimeException('Arsipkan pengajuan dengan formulir dinamis sebelum menghapus Master Retur.');
        }

        Schema::table('dealer_returns', function (Blueprint $table): void {
            $this->changeUnitFields($table, false);
            $table->dropColumn(['form_fields', 'additional_data']);
        });
        Schema::dropIfExists('dealer_return_categories');
        Permission::where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function changeUnitFields(Blueprint $table, bool $nullable): void
    {
        foreach (['invoice', 'brand', 'product'] as $column) {
            $table->string($column)->nullable($nullable)->change();
        }
        $table->date('purchased_at')->nullable($nullable)->change();
        $table->string('imei', 15)->nullable($nullable)->change();
        $table->text('complaint')->nullable($nullable)->change();
    }
};
