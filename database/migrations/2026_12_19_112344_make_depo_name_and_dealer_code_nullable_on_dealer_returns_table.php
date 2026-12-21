<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('dealer_returns', function (Blueprint $table): void {
            $table->string('depo_name')->nullable()->change();
            $table->string('dealer_code')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('dealer_returns')->whereNull('depo_name')->update(['depo_name' => '']);
        DB::table('dealer_returns')->whereNull('dealer_code')->update(['dealer_code' => '']);

        Schema::table('dealer_returns', function (Blueprint $table): void {
            $table->string('depo_name')->nullable(false)->change();
            $table->string('dealer_code')->nullable(false)->change();
        });
    }
};
