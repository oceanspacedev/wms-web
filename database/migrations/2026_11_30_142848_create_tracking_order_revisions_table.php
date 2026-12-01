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
        Schema::create('tracking_order_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tracking_order_id')->constrained()->cascadeOnDelete();
            // Yang menjalankan verifikasi nota/pengembalian; null = sistem (antrian/command)
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // ai_verification | revert
            $table->string('source', 30);
            // applied | no_change | needs_review | failed | reverted
            $table->string('status', 20)->index();
            $table->string('provider', 30)->nullable();
            $table->string('model', 100)->nullable();
            // Per kolom: nilai lama, nilai dari foto, keyakinan, diterapkan atau tidak, alasan
            $table->json('field_changes')->nullable();
            // Hasil baca foto nota apa adanya, untuk audit
            $table->json('extraction')->nullable();
            $table->text('error_message')->nullable();
            $table->foreignId('reverted_by_revision_id')->nullable()->constrained('tracking_order_revisions')->nullOnDelete();
            $table->timestamps();

            $table->index(['tracking_order_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_order_revisions');
    }
};
