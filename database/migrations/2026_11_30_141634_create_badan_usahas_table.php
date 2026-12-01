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
    /**
     * Badan usaha resmi + potongan ejaan yang menandainya di laporan CSA, spreadsheet lama, dan nota.
     *
     * @var list<array{kode: string, nama: string, aliases: list<string>}>
     */
    private const BADAN_USAHA = [
        ['kode' => 'MSI', 'nama' => 'PT. MEDIA SELULAR INDONESIA', 'aliases' => ['MEDIA SELUL', 'MDIA SELUL', 'MEDIA SELLUL']],
        ['kode' => 'TOP', 'nama' => 'CV. TOP SELULAR', 'aliases' => ['TOP SELUL', 'TOP SELLUL', 'CV TOP']],
        ['kode' => 'CPL', 'nama' => 'CV. COMPLETE SELULAR', 'aliases' => ['COMPLETE SELUL', 'COMPLETE SELLUL']],
        ['kode' => 'SMI', 'nama' => 'PT. SATU MEDIA INDONESIA', 'aliases' => ['SATU MEDIA']],
        ['kode' => 'RISM', 'nama' => 'PT. RETAIL INDONESIA SELALU MAJU', 'aliases' => ['RETAIL INDONESIA']],
        ['kode' => 'MTK', 'nama' => 'CV. MAJU TEKNOLOGI', 'aliases' => ['MAJU TEKNO', 'MAJU TECNO']],
        ['kode' => 'CSN', 'nama' => 'PT. COMPLETE SOLUSI NUSANTARA', 'aliases' => ['COMPLETE SOLUSI NUSANTARA']],
        ['kode' => 'SBI', 'nama' => 'PT. SATU BISNIS INDONESIA', 'aliases' => ['SATU BISNIS INDONESIA']],
        ['kode' => 'DST', 'nama' => 'PT. DATA SELULAR TEKNOLOGI', 'aliases' => ['DATA SELULAR TEKNOLOGI']],
    ];

    /**
     * @var list<string>
     */
    private const PERMISSIONS = [
        'ViewAny:BadanUsaha',
        'View:BadanUsaha',
        'Create:BadanUsaha',
        'Update:BadanUsaha',
        'Delete:BadanUsaha',
        'View:NotaOcrSettingsPage',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('badan_usahas', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 20)->unique();
            $table->string('nama')->unique();
            $table->json('aliases')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('badan_usahas')->insert(array_map(fn (array $row): array => [
            'kode' => $row['kode'],
            'nama' => $row['nama'],
            'aliases' => json_encode($row['aliases']),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], self::BADAN_USAHA));

        $this->grantPermissionsToSuperAdmin();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('badan_usahas');
    }

    private function grantPermissionsToSuperAdmin(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = array_map(
            fn (string $name): Permission => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']),
            self::PERMISSIONS,
        );

        Role::where('name', Utils::getSuperAdminName())
            ->where('guard_name', 'web')
            ->first()
            ?->givePermissionTo($permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
