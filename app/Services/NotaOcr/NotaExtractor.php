<?php

namespace App\Services\NotaOcr;

/**
 * Satu provider AI yang membaca foto nota surat jalan menjadi kolom terstruktur. Provider aktif dipilih di
 * Pengaturan > AI (lihat AppServiceProvider). Tidak ada provider cadangan: kalau gagal, kegagalannya dicatat
 * dan tidak ada panggilan kedua yang ikut memakan token.
 */
interface NotaExtractor
{
    /** Nama provider untuk riwayat, mis. "claude" atau "gemini". */
    public function name(): string;

    /** Sudah punya API key. */
    public function isConfigured(): bool;

    /**
     * @throws NotaExtractionException
     */
    public function extract(NotaImage $image): NotaExtraction;

    /**
     * Cek API key dan nama model tanpa membaca foto (tidak memakai token).
     *
     * @throws NotaExtractionException
     */
    public function testConnection(): void;
}
