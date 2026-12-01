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
        Schema::table('expedition_rate_cards', function (Blueprint $table) {
            $table->index(['expedition_id', 'is_active', 'origin_depo'], 'rate_card_expedition_active_origin_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('expedition_rate_cards', function (Blueprint $table) {
            $table->dropIndex('rate_card_expedition_active_origin_index');
        });
    }
};
