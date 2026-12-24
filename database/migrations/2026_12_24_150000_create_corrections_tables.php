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
        // Jalur persetujuan perbaikan, diatur super admin per depo dan per jenis data
        Schema::create('approval_routes', function (Blueprint $table) {
            $table->id();
            // null = semua depo
            $table->foreignId('depo_id')->nullable()->constrained()->cascadeOnDelete();
            // tracking_order | purchase_order; null = SJ dan PO
            $table->string('kind', 30)->nullable();
            // "{depo_id|*}|{kind|*}": unique index MySQL tidak menganggap dua NULL sama, jadi kuncinya disimpan sebagai teks
            $table->string('scope_key', 60)->unique();
            // Langkah berurutan: [{"type": "depo_admin"}, {"type": "users", "user_ids": [5]}]; kosong = langsung tersimpan
            $table->json('steps');
            $table->timestamps();
        });

        DB::table('approval_routes')->insert([
            'depo_id' => null,
            'kind' => null,
            'scope_key' => '*|*',
            'steps' => json_encode([['type' => 'depo_admin']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Perbaikan SJ dan penerimaan PO: siapa, kapan, kenapa, nilai lama dan baru
        Schema::create('corrections', function (Blueprint $table) {
            $table->id();
            // Dikirim aplikasi; permintaan yang sama dikirim ulang dijawab dengan hasil pertama
            $table->uuid('request_id')->nullable()->unique();
            // Tanpa foreign key: riwayat tetap ada setelah datanya dihapus
            $table->string('correctable_type', 30);
            $table->unsignedBigInteger('correctable_id');
            $table->string('record_label');
            // update | delete
            $table->string('action', 10);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name');
            // app | panel
            $table->string('channel', 10);
            $table->text('reason');
            // Per kolom: field, label, nilai lama dan baru apa adanya
            $table->json('changes');
            // applied | pending | approved | rejected | cancelled
            $table->string('status', 20)->index();
            // Keputusan akhir
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reviewer_name')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();

            $table->index(['correctable_type', 'correctable_id', 'status'], 'corrections_correctable_status_index');
        });

        // Salinan langkah jalur persetujuan saat perbaikan dikirim; giliran = langkah menunggu yang pertama
        Schema::create('correction_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('correction_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->string('label');
            // depo_admin | users | super_admin
            $table->string('kind', 20);
            // Depo pencatat untuk langkah admin depo
            $table->foreignId('depo_id')->nullable()->constrained()->nullOnDelete();
            // Akun yang disebut untuk langkah users
            $table->json('user_ids')->nullable();
            // waiting | approved | rejected | skipped
            $table->string('status', 20);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decider_name')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['correction_id', 'position']);
            $table->index(['status', 'correction_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('correction_steps');
        Schema::dropIfExists('corrections');
        Schema::dropIfExists('approval_routes');
    }
};
