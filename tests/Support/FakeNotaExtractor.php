<?php

namespace Tests\Support;

use App\Services\NotaOcr\NotaExtraction;
use App\Services\NotaOcr\NotaExtractor;
use App\Services\NotaOcr\NotaImage;

/**
 * Provider AI palsu untuk tes: selalu "membaca" kolom yang diberikan.
 */
class FakeNotaExtractor implements NotaExtractor
{
    public int $calls = 0;

    /**
     * @param  array<string, array{value: ?string, confidence: string}>  $fields
     * @param  list<string>  $alternatives
     */
    public function __construct(
        private array $fields,
        private string $providerName = 'claude',
        private array $alternatives = ['2611006208'],
    ) {}

    /**
     * Isi foto nota record 2005 seperti yang dibaca AI.
     *
     * @return array<string, array{value: ?string, confidence: string}>
     */
    public static function record2005Fields(): array
    {
        return [
            'badan_usaha' => ['value' => 'PT. MEDIA SELULAR INDONESIA', 'confidence' => 'high'],
            'no_sj' => ['value' => '2611006108', 'confidence' => 'medium'],
            'tanggal_nota' => ['value' => '2026-11-30', 'confidence' => 'high'],
            'nama_dealer' => ['value' => 'RO CELL', 'confidence' => 'high'],
            'kode_dealer' => ['value' => '320.301', 'confidence' => 'medium'],
            'alamat_dealer' => ['value' => 'IT CENTER MANADO LANTAI UGF B-51, MANADO', 'confidence' => 'high'],
            'kota_dealer' => ['value' => 'MANADO', 'confidence' => 'high'],
            'gudang_asal' => ['value' => 'GMMDO', 'confidence' => 'medium'],
            'total_nominal' => ['value' => '20244000', 'confidence' => 'high'],
            'jumlah_item' => ['value' => '13.00', 'confidence' => 'high'],
        ];
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function extract(NotaImage $image): NotaExtraction
    {
        $this->calls++;

        return NotaExtraction::fromArray([
            'is_surat_jalan' => true,
            'image_quality' => 'good',
            'fields' => $this->fields,
            'no_sj_alternatives' => $this->alternatives,
            'notes' => 'Digit ke-8 nomor SJ kabur.',
        ], $this->providerName, 'test-model');
    }

    public function testConnection(): void {}
}
