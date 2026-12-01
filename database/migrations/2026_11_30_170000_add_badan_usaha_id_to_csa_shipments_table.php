<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Badan usaha master dan relasi ke surat jalan di Data Pengiriman. Pasangan Surat Jalan ↔ Data Pengiriman disimpan
     * sebagai relasi supaya pasangan yang salah bisa diperbaiki admin dengan melepas/menautkan baris. Pengisian data
     * lama dijalankan terpisah lewat `php artisan surat-jalan:backfill`.
     */
    public function up(): void
    {
        Schema::table('csa_shipments', function (Blueprint $table) {
            // Kolom teks badan_usaha ditulis bebas (belasan ejaan); pencocokan ke Surat Jalan memakai ID master ini
            $table->foreignId('badan_usaha_id')->nullable()->after('badan_usaha')->constrained('badan_usahas')->nullOnDelete();

            $table->foreignId('tracking_order_id')->nullable()->after('badan_usaha_id')->constrained('tracking_orders')->nullOnDelete();
            // auto: No SJ, badan usaha, dealer, dan harga cocok semua; admin: ditautkan manual
            $table->string('link_source', 10)->nullable()->after('tracking_order_id');
            $table->timestamp('linked_at')->nullable()->after('link_source');
            $table->foreignId('linked_by')->nullable()->after('linked_at')->constrained('users')->nullOnDelete();

            $table->index(['no_sj', 'badan_usaha_id']);
        });
    }

    public function down(): void
    {
        Schema::table('csa_shipments', function (Blueprint $table) {
            $table->dropIndex(['no_sj', 'badan_usaha_id']);
            $table->dropConstrainedForeignId('linked_by');
            $table->dropConstrainedForeignId('tracking_order_id');
            $table->dropConstrainedForeignId('badan_usaha_id');
            $table->dropColumn(['link_source', 'linked_at']);
        });
    }
};
