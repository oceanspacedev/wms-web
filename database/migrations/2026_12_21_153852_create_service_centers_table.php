<?php

use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = ['ViewAny:ServiceCenter', 'Create:ServiceCenter', 'Update:ServiceCenter'];

    public function up(): void
    {
        Schema::create('service_centers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('address', 500);
            $table->string('whatsapp', 16);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('dealer_return_categories', function (Blueprint $table): void {
            $table->boolean('allows_service')->default(false);
        });
        $dap = DB::table('dealer_return_categories')->where('code', 'DAP')->value('id');
        if ($dap !== null) {
            DB::table('dealer_return_categories')->where('id', $dap)->orWhere('parent_id', $dap)->update(['allows_service' => true]);
        }

        Schema::table('dealer_returns', function (Blueprint $table): void {
            $table->json('service_center')->nullable();
        });

        $permissions = array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), self::PERMISSIONS);
        Role::where('name', Utils::getSuperAdminName())->where('guard_name', 'web')->first()?->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table('dealer_returns')->whereNotNull('service_center')->exists()) {
            throw new RuntimeException('Masih ada pengajuan yang diarahkan ke Service Center.');
        }

        Schema::table('dealer_returns', function (Blueprint $table): void {
            $table->dropColumn('service_center');
        });
        Schema::table('dealer_return_categories', function (Blueprint $table): void {
            $table->dropColumn('allows_service');
        });
        Schema::dropIfExists('service_centers');
        Permission::where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
