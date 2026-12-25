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
    private const PERMISSIONS = ['ViewAny:DealerReturn', 'View:DealerReturn', 'Create:DealerReturn', 'Update:DealerReturn'];

    public function up(): void
    {
        Schema::create('dealer_returns', function (Blueprint $table): void {
            $table->id();
            $table->uuid('token')->unique();
            $table->foreignId('depo_id')->nullable()->constrained()->nullOnDelete();
            $table->string('depo_name');
            $table->string('dealer');
            $table->string('dealer_code');
            $table->string('pic');
            $table->string('phone');
            $table->string('invoice');
            $table->date('purchased_at');
            $table->date('sold_at')->nullable();
            $table->string('brand');
            $table->string('product');
            $table->string('imei', 15)->index();
            $table->string('active_imei', 15)->nullable()->unique();
            $table->string('category', 8);
            $table->text('complaint');
            $table->json('evidence');
            $table->string('status')->default('pending');
            $table->json('history');
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        $permissions = array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), self::PERMISSIONS);
        Role::where('name', Utils::getSuperAdminName())->where('guard_name', 'web')->first()?->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('dealer_returns');
        Permission::where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
