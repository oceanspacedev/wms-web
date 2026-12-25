<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_allocations', function (Blueprint $table): void {
            $table->foreignId('badan_usaha_id')
                ->nullable()
                ->after('name')
                ->constrained('badan_usahas')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_allocations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('badan_usaha_id');
        });
    }
};
