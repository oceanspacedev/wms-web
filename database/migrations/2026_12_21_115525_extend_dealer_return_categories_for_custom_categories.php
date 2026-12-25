<?php

use App\Models\DealerReturn;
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
    public function up(): void
    {
        Schema::table('dealer_return_categories', function (Blueprint $table): void {
            $table->string('code', 24)->change();
            $table->string('name', 100)->nullable();
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('parent_id')->nullable()->constrained('dealer_return_categories')->restrictOnDelete();
        });

        foreach (DealerReturn::CATEGORIES as $code => $name) {
            DB::table('dealer_return_categories')->where('code', $code)->update([
                'name' => $name, 'description' => DealerReturn::CATEGORY_DESCRIPTIONS[$code],
            ]);
        }

        Schema::table('dealer_returns', function (Blueprint $table): void {
            $table->string('category', 24)->change();
            $table->string('subcategory', 24)->nullable();
            $table->string('category_label', 300)->nullable();
        });

        $permission = Permission::findOrCreate('Create:DealerReturnCategory', 'web');
        Role::where('name', Utils::getSuperAdminName())->where('guard_name', 'web')->first()?->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table('dealer_return_categories')->whereNotIn('code', array_keys(DealerReturn::CATEGORIES))->exists()) {
            throw new RuntimeException('Masih ada kategori retur tambahan yang digunakan.');
        }

        Schema::table('dealer_returns', function (Blueprint $table): void {
            $table->dropColumn(['subcategory', 'category_label']);
            $table->string('category', 8)->change();
        });
        Schema::table('dealer_return_categories', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['name', 'description', 'is_active']);
            $table->string('code', 8)->change();
        });
        Permission::where('guard_name', 'web')->where('name', 'Create:DealerReturnCategory')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
