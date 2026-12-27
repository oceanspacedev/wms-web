<?php

namespace App\Support;

use App\Models\BadanUsaha;
use App\Models\Depo;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Satu kolom yang boleh diperbaiki: label, jenis nilai, perlu persetujuan atau bebas, dan kanal yang boleh
 * mengubahnya. Validasi API, pembandingan nilai, tampilan riwayat, dan panel membaca daftar ini dari modelnya.
 */
final class CorrectionField
{
    public const TEXT = 'text';

    public const INTEGER = 'integer';

    public const MONEY = 'money';

    public const DATE = 'date';

    public const COORDINATE = 'coordinate';

    public const PHOTO = 'photo';

    public const BADAN_USAHA = 'badan_usaha';

    public const DEPO = 'depo';

    /** PO di SCM Arsip: daftar [{program_id, no_po}]. */
    public const ARSIP_PO = 'arsip_po';

    /**
     * @param  list<mixed>  $rules  aturan nilai dari aplikasi, selain wajib atau boleh kosong
     * @param  bool  $freeWhenEmpty  mengisi kolom yang masih kosong tidak perlu persetujuan
     * @param  bool  $unique  nilainya tidak boleh dipakai data lain
     * @param  Closure(string): string|null  $normalizeUsing  dirapikan seperti model menyimpannya
     * @param  mixed  $emptyValue  nilai yang tersimpan saat kolomnya dikosongkan
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $type = self::TEXT,
        public readonly bool $needsApproval = false,
        public readonly bool $panelOnly = false,
        public readonly bool $required = false,
        public readonly array $rules = [],
        public readonly ?string $directory = null,
        public readonly bool $freeWhenEmpty = false,
        public readonly bool $unique = false,
        public readonly ?Closure $normalizeUsing = null,
        public readonly mixed $emptyValue = null,
    ) {}

    /**
     * @param  list<self>  $fields
     * @return array<string, self>
     */
    public static function keyed(array $fields): array
    {
        return collect($fields)->keyBy(fn (self $field): string => $field->name)->all();
    }

    /**
     * Mengubah nilai lama ke nilai ini perlu persetujuan.
     */
    public function needsApprovalFrom(mixed $old): bool
    {
        return $this->needsApproval && ! ($this->freeWhenEmpty && self::isEmpty($old));
    }

    /**
     * Nilai kolom ini di data saat ini, dalam bentuk yang sama dengan normalize().
     */
    public function current(Model $record): mixed
    {
        if ($this->type === self::ARSIP_PO) {
            return $this->normalize($record->arsipLinks()->orderBy('id')->get()
                ->map(fn (Model $link): array => ['program_id' => $link->arsip_program_id, 'no_po' => $link->po_sj_number])
                ->all());
        }

        return $this->normalize($record->getAttribute($this->name));
    }

    /**
     * Bentuk baku untuk disimpan dan dibandingkan: tanggal Y-m-d, nominal dan koordinat angka, teks tanpa spasi di
     * ujung, kosong = $emptyValue.
     */
    public function normalize(mixed $value): mixed
    {
        if ($this->type === self::ARSIP_PO) {
            return collect(is_array($value) ? $value : [])
                ->map(fn (array $po): array => ['program_id' => trim((string) $po['program_id']), 'no_po' => filled($po['no_po'] ?? null) ? trim((string) $po['no_po']) : null])
                ->filter(fn (array $po): bool => $po['program_id'] !== '')
                ->unique('program_id')
                ->values()
                ->all();
        }

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $this->emptyValue;
        }

        return match ($this->type) {
            self::INTEGER, self::BADAN_USAHA, self::DEPO => (int) $value,
            self::MONEY => round((float) $value, 2),
            self::COORDINATE => (float) $value,
            self::DATE => ($value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : CarbonImmutable::parse((string) $value))->toDateString(),
            default => $this->normalizeUsing !== null ? ($this->normalizeUsing)(trim((string) $value)) : trim((string) $value),
        };
    }

    public function same(mixed $a, mixed $b): bool
    {
        if ($this->type === self::ARSIP_PO) {
            return collect($a)->pluck('program_id')->sort()->values()->all() === collect($b)->pluck('program_id')->sort()->values()->all();
        }

        if ($a === null || $b === null) {
            return $a === $b;
        }

        return match ($this->type) {
            self::MONEY => abs((float) $a - (float) $b) < 0.005,
            self::COORDINATE => abs((float) $a - (float) $b) < 0.0000001,
            default => $a === $b,
        };
    }

    /**
     * Nilai siap tampil: rupiah, tanggal d/m/Y, nama badan usaha atau depo, URL foto.
     */
    public function display(mixed $value): ?string
    {
        if (self::isEmpty($value)) {
            return null;
        }

        return match ($this->type) {
            self::MONEY => Rupiah::format((float) $value),
            self::DATE => CarbonImmutable::parse((string) $value)->format('d/m/Y'),
            self::PHOTO => MediaUrl::for((string) $value),
            self::BADAN_USAHA => BadanUsaha::query()->whereKey($value)->value('nama') ?? (string) $value,
            self::DEPO => Depo::query()->find($value)?->label() ?? (string) $value,
            self::ARSIP_PO => collect($value)->map(fn (array $po): string => $po['no_po'] ?? $po['program_id'])->implode(', '),
            default => (string) $value,
        };
    }

    /**
     * Jenis untuk aplikasi: hanya foto yang ditampilkan berbeda.
     */
    public function kind(): string
    {
        return $this->type === self::PHOTO ? self::PHOTO : self::TEXT;
    }

    /**
     * Aturan validasi nilai dari aplikasi. Dikirim = nilai yang diinginkan, kosong = dikosongkan, tidak dikirim = tetap.
     *
     * @return list<mixed>
     */
    public function validationRules(): array
    {
        return ['sometimes', $this->required ? 'required' : 'nullable', ...$this->rules];
    }

    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }
}
