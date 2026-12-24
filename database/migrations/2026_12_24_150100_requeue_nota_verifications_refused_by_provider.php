<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SJ yang tercatat "Gagal" hanya karena provider AI menolak (kuota, izin, server sibuk) atau tidak bisa dihubungi
 * dikembalikan ke antrean. Fotonya tidak pernah dibaca, jadi tidak ada yang salah dengan SJ-nya. Riwayat
 * kegagalannya tetap disimpan. SJ yang punya satu saja kegagalan lain (foto tidak terbaca, bukan nota, file hilang)
 * tidak disentuh.
 */
return new class extends Migration
{
    /** Pesan penolakan provider seperti yang dulu tersimpan di tracking_order_revisions.error_message. */
    private const REFUSALS = ['Gemini gagal (403%', 'Gemini gagal (429%', 'Gemini gagal (5%', '%tidak bisa dihubungi%'];

    public function up(): void
    {
        DB::table('tracking_orders')
            ->where('nota_verification_status', 'failed')
            ->whereExists(fn (Builder $query) => $this->failures($query)->where(fn (Builder $q) => $this->refusal($q)))
            ->whereNotExists(fn (Builder $query) => $this->failures($query)->where(fn (Builder $q) => $q->whereNull('error_message')->orWhereNot(fn (Builder $q) => $this->refusal($q))))
            ->update(['nota_verification_status' => null, 'nota_verified_at' => null]);
    }

    /**
     * Riwayat kegagalan tetap ada dan status lama tidak bisa dibedakan lagi dari antrean biasa: tidak dikembalikan.
     */
    public function down(): void {}

    private function failures(Builder $query): Builder
    {
        return $query->selectRaw('1')
            ->from('tracking_order_revisions')
            ->whereColumn('tracking_order_revisions.tracking_order_id', 'tracking_orders.id')
            ->where('tracking_order_revisions.status', 'failed');
    }

    private function refusal(Builder $query): void
    {
        foreach (self::REFUSALS as $pattern) {
            $query->orWhere('error_message', 'like', $pattern);
        }
    }
};
