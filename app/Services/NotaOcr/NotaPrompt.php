<?php

namespace App\Services\NotaOcr;

/**
 * Instruksi dan skema JSON yang sama untuk semua provider, supaya hasil Claude dan Gemini bisa dibandingkan.
 */
final class NotaPrompt
{
    public static function system(): string
    {
        return <<<'PROMPT'
        You transcribe photos of "Surat Jalan" (delivery notes) issued by Indonesian mobile-phone distributors.
        The output is used to repair data that couriers typed by hand, so an honest "unreadable" is far more
        useful than a plausible guess: a wrong value silently overwrites the courier's input.

        Read only what is printed or written on the note. Do not infer values from context, and do not
        normalize spelling beyond what each field below asks for.

        Fields:
        - badan_usaha: company name in the letterhead at the top of the note (e.g. "PT. MEDIA SELULAR INDONESIA").
        - no_sj: the value labelled "Nomor SJ" / "No. SJ", exactly as printed. Do not add or drop prefixes.
        - tanggal_nota: the date labelled "Tanggal" next to the SJ number, as YYYY-MM-DD. Dates on these notes are printed DD/MM/YYYY.
        - nama_dealer: recipient name after "Kepada Yth", without the customer code in parentheses.
        - kode_dealer: the customer code in parentheses near the recipient, e.g. "320.301".
        - alamat_dealer: the recipient address lines under the name, joined with ", ".
        - kota_dealer: the city line of the recipient address, if printed separately.
        - gudang_asal: the value labelled "Gudang Asal".
        - total_nominal: the amount labelled "TOTAL", as whole rupiah digits only. Commas and dots in these amounts are thousand separators: "20,244,000" -> "20244000".
        - jumlah_item: the value labelled "Jumlah Item", as printed.

        Every field has a value (string or null) and a confidence:
        - high: every character is clearly legible.
        - medium: readable, but at least one character could be misread (blur, fold, stamp, faint print).
        - low: mostly guessed or not visible. Use null with low when you cannot read it at all.

        no_sj_alternatives: when a digit of no_sj is ambiguous, list the other plausible readings (most likely first); otherwise an empty list.
        is_surat_jalan: false when the photo is not a delivery note (a person, a package, a blank page).
        image_quality: good, partial (part of the note is cut off, blurred or covered), or unreadable.
        notes: one short sentence in Indonesian about anything that affects reliability (handwritten corrections, two notes in one photo, cut-off edge), or null.

        Respond with the JSON object only.
        PROMPT;
    }

    public static function userText(): string
    {
        return 'Transcribe this delivery note.';
    }

    /**
     * Skema JSON (strict: semua properti wajib, tanpa properti tambahan).
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $field = [
            'type' => 'object',
            'properties' => [
                'value' => ['type' => ['string', 'null']],
                'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
            ],
            'required' => ['value', 'confidence'],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'is_surat_jalan' => ['type' => 'boolean'],
                'image_quality' => ['type' => 'string', 'enum' => ['good', 'partial', 'unreadable']],
                'fields' => [
                    'type' => 'object',
                    'properties' => array_fill_keys(NotaExtraction::FIELDS, $field),
                    'required' => NotaExtraction::FIELDS,
                    'additionalProperties' => false,
                ],
                'no_sj_alternatives' => ['type' => 'array', 'items' => ['type' => 'string']],
                'notes' => ['type' => ['string', 'null']],
            ],
            'required' => ['is_surat_jalan', 'image_quality', 'fields', 'no_sj_alternatives', 'notes'],
            'additionalProperties' => false,
        ];
    }
}
