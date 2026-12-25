<?php

namespace App\Models\Concerns;

use App\Models\Correction;
use App\Support\CorrectionField;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Data yang bisa diperbaiki pencatatnya: daftar kolomnya (sekali, di model), riwayat perbaikannya, dan cara
 * menerapkan perbaikan beserta tindak lanjutnya. Aturan siapa dan kapan ada di CorrectionService.
 */
trait Correctable
{
    /**
     * Kolom yang boleh diperbaiki, per nama kolom.
     *
     * @return array<string, CorrectionField>
     */
    abstract public static function correctionFields(): array;

    /** Nama data di riwayat dan notifikasi, mis. "SJ 2610006866". */
    abstract public function correctionLabel(): string;

    /** Identitas di nama file foto baru, mis. No SJ atau No DO. */
    abstract public function correctionFileIdentifier(): ?string;

    /**
     * Terapkan nilai baru lewat simpan biasa model (event tetap jalan) lalu tindak lanjutnya.
     *
     * @param  array<string, mixed>  $values  nilai baku per kolom (CorrectionField::normalize)
     */
    abstract public function applyCorrection(array $values, string $channel): void;

    /**
     * Isian akhir yang tidak sah karena hubungan antar kolom, per kolom.
     *
     * @param  array<string, mixed>  $values  nilai baru
     * @return array<string, string>
     */
    public function correctionErrors(array $values): array
    {
        return [];
    }

    /**
     * @return MorphMany<Correction, $this>
     */
    public function corrections(): MorphMany
    {
        return $this->morphMany(Correction::class, 'correctable')->latest('id');
    }

    public function pendingCorrection(): ?Correction
    {
        return $this->corrections()->pending()->first();
    }
}
