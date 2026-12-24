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
        // PO di SCM Arsip yang menerima foto satu penerimaan barang; satu DO bisa membawa beberapa PO
        Schema::create('purchase_order_arsip_links', function (Blueprint $table) {
            $table->id();
            // Dikirim ke SCM Arsip sebagai purchase_order_id: tetap sama walau PO-nya diganti, agar dokumennya ikut pindah
            $table->uuid('uuid')->unique();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->string('arsip_program_id', 100);
            $table->string('po_sj_number')->nullable();
            $table->string('status')->default('pending')->index(); // pending, sent, failed
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            // Nama index otomatis melebihi batas 64 karakter MySQL
            $table->unique(['purchase_order_id', 'arsip_program_id'], 'po_arsip_links_order_program_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_order_arsip_links');
    }
};
