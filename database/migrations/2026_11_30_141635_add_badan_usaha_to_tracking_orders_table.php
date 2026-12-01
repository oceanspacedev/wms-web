<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kolom surat jalan untuk badan usaha, verifikasi foto nota, dan pasangan Data Pengiriman. Perapian data lama
     * (No SJ, nota 036xxx, tautan otomatis) dijalankan terpisah lewat `php artisan surat-jalan:backfill`.
     */
    public function up(): void
    {
        Schema::table('tracking_orders', function (Blueprint $table) {
            // Ketikan asli kurir, disimpan sebelum No SJ dirapikan sistem, admin, atau AI
            $table->string('no_sj_input', 100)->nullable()->after('no_sj');

            $table->foreignId('badan_usaha_id')->nullable()->after('no_sj_input')->constrained('badan_usahas')->nullOnDelete();
            // Asal penentuan badan usaha: app, admin, csa_match (ditebak dari data pengiriman), ocr
            $table->string('badan_usaha_source', 20)->nullable()->after('badan_usaha_id');

            // Hasil verifikasi nota terakhir dari foto nota: applied | no_change | needs_review | failed
            $table->string('nota_verification_status', 20)->nullable()->after('notes')->index();
            $table->timestamp('nota_verified_at')->nullable()->after('nota_verification_status');

            // Surat jalan ini memang tidak ada di laporan CSA (ditandai admin, atau nota non-penjualan 036xxx)
            $table->timestamp('bukan_csa_at')->nullable()->after('nota_verified_at');
            $table->foreignId('bukan_csa_by')->nullable()->after('bukan_csa_at')->constrained('users')->nullOnDelete();

            // Admin sudah menetapkan pasangannya (menautkan/melepas): sinkron otomatis tidak mengubah tautannya lagi
            $table->timestamp('pair_locked_at')->nullable()->after('bukan_csa_by');
            $table->foreignId('pair_locked_by')->nullable()->after('pair_locked_at')->constrained('users')->nullOnDelete();

            $table->index(['badan_usaha_id', 'no_sj']);
        });

        DB::table('tracking_orders')->whereNull('no_sj_input')->update(['no_sj_input' => DB::raw('no_sj')]);
    }

    public function down(): void
    {
        Schema::table('tracking_orders', function (Blueprint $table) {
            $table->dropIndex(['badan_usaha_id', 'no_sj']);
            $table->dropIndex(['nota_verification_status']);
            $table->dropConstrainedForeignId('pair_locked_by');
            $table->dropConstrainedForeignId('bukan_csa_by');
            $table->dropConstrainedForeignId('badan_usaha_id');
            $table->dropColumn([
                'no_sj_input',
                'badan_usaha_source',
                'nota_verification_status',
                'nota_verified_at',
                'bukan_csa_at',
                'pair_locked_at',
            ]);
        });
    }
};
