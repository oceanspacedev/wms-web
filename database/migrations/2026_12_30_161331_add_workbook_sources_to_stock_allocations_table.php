<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('stock_allocations', function (Blueprint $table) {
            $table->string('sales_sheet')->nullable();
            $table->string('import_issue')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_allocations', function (Blueprint $table) {
            $table->dropColumn(['sales_sheet', 'import_issue']);
        });
    }
};
