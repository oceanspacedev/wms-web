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
        Schema::table('dealer_returns', function (Blueprint $table): void {
            $table->string('inbound_carrier', 100)->nullable();
            $table->string('inbound_tracking_number', 100)->nullable();
            $table->string('resolution', 40)->nullable();
            $table->string('outbound_carrier', 100)->nullable();
            $table->string('outbound_tracking_number', 100)->nullable();
            $table->string('handover_recipient', 120)->nullable();
            $table->date('handed_over_on')->nullable();
            $table->string('handover_reference')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dealer_returns', function (Blueprint $table): void {
            $table->dropColumn([
                'inbound_carrier', 'inbound_tracking_number', 'resolution',
                'outbound_carrier', 'outbound_tracking_number', 'handover_recipient',
                'handed_over_on', 'handover_reference',
            ]);
        });
    }
};
