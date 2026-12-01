<?php

namespace App\Services\NotaOcr;

/**
 * Hasil baca satu foto nota. Tiap kolom berisi teks apa adanya dari nota + tingkat keyakinan
 * (high = semua huruf/angka jelas, medium = ada karakter yang bisa salah baca, low = tebakan/tidak terbaca).
 */
final class NotaExtraction
{
    public const CONFIDENCE_HIGH = 'high';

    public const CONFIDENCE_MEDIUM = 'medium';

    public const CONFIDENCE_LOW = 'low';

    /** Kolom yang dibaca dari nota. */
    public const FIELDS = [
        'badan_usaha', 'no_sj', 'tanggal_nota', 'nama_dealer', 'kode_dealer',
        'alamat_dealer', 'kota_dealer', 'gudang_asal', 'total_nominal', 'jumlah_item',
    ];

    /**
     * @param  array<string, array{value: ?string, confidence: string}>  $fields
     * @param  list<string>  $noSjAlternatives
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly bool $isSuratJalan,
        public readonly string $imageQuality,
        public readonly array $fields,
        public readonly array $noSjAlternatives,
        public readonly ?string $notes,
    ) {}

    /**
     * Bangun dari JSON jawaban AI; kolom yang hilang/rusak dianggap tidak terbaca, bukan error.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $provider, string $model): self
    {
        $fields = [];
        $rawFields = is_array($data['fields'] ?? null) ? $data['fields'] : [];

        foreach (self::FIELDS as $field) {
            $item = is_array($rawFields[$field] ?? null) ? $rawFields[$field] : [];
            $value = $item['value'] ?? null;
            $value = is_scalar($value) ? trim((string) $value) : null;
            $confidence = in_array($item['confidence'] ?? null, [self::CONFIDENCE_HIGH, self::CONFIDENCE_MEDIUM, self::CONFIDENCE_LOW], true)
                ? $item['confidence']
                : self::CONFIDENCE_LOW;

            $fields[$field] = [
                'value' => $value === '' ? null : $value,
                'confidence' => $value === null || $value === '' ? self::CONFIDENCE_LOW : $confidence,
            ];
        }

        $alternatives = array_values(array_filter(
            array_map(fn ($alt): string => is_scalar($alt) ? trim((string) $alt) : '', is_array($data['no_sj_alternatives'] ?? null) ? $data['no_sj_alternatives'] : []),
        ));

        return new self(
            provider: $provider,
            model: $model,
            isSuratJalan: (bool) ($data['is_surat_jalan'] ?? false),
            imageQuality: in_array($data['image_quality'] ?? null, ['good', 'partial', 'unreadable'], true) ? $data['image_quality'] : 'unreadable',
            fields: $fields,
            noSjAlternatives: $alternatives,
            notes: is_string($data['notes'] ?? null) && trim($data['notes']) !== '' ? trim($data['notes']) : null,
        );
    }

    public function value(string $field): ?string
    {
        return $this->fields[$field]['value'] ?? null;
    }

    public function confidence(string $field): string
    {
        return $this->fields[$field]['confidence'] ?? self::CONFIDENCE_LOW;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model,
            'is_surat_jalan' => $this->isSuratJalan,
            'image_quality' => $this->imageQuality,
            'fields' => $this->fields,
            'no_sj_alternatives' => $this->noSjAlternatives,
            'notes' => $this->notes,
        ];
    }
}
