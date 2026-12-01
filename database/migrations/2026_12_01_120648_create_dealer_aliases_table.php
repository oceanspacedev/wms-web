<?php

use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = [
        'ViewAny:DealerAlias',
        'View:DealerAlias',
        'Create:DealerAlias',
        'Update:DealerAlias',
        'Delete:DealerAlias',
    ];

    /**
     * Nama dealer di nota kurir yang menunjuk dealer di laporan walau namanya lain sama sekali (nama PT vs nama toko,
     * nama pemilik). Hanya menggantikan syarat nama dealer; No SJ, badan usaha, dan harga tetap wajib cocok.
     */
    public function up(): void
    {
        Schema::create('dealer_aliases', function (Blueprint $table) {
            $table->id();
            $table->string('courier_dealer');
            $table->string('report_dealer');
            // link: dicatat saat admin menautkan; suggestion: disetujui dari saran data; manual: diisi di master
            $table->string('source', 20)->default('manual');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['courier_dealer', 'report_dealer']);
            $table->index('report_dealer');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = array_map(
            fn (string $name): Permission => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']),
            self::PERMISSIONS,
        );

        Role::where('name', Utils::getSuperAdminName())->where('guard_name', 'web')->first()?->givePermissionTo($permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('dealer_aliases');
        Permission::whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
