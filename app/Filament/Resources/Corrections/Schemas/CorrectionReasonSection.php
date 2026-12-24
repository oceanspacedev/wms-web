<?php

namespace App\Filament\Resources\Corrections\Schemas;

use App\Models\Correction;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Services\Corrections\CorrectionService;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;

/**
 * Kolom "Alasan perbaikan" di halaman ubah SJ dan PO. Wajib bila ada yang diubah; dicek saat menyimpan karena
 * menyimpan tanpa perubahan tetap boleh (menandai "Perlu dicek" sudah dicek).
 */
class CorrectionReasonSection
{
    public const FIELD = 'correction_reason';

    public static function make(): Section
    {
        return Section::make('Alasan Perbaikan')
            ->description(fn (TrackingOrder|PurchaseOrder|null $record): string => self::description($record))
            ->visibleOn('edit')
            ->columnSpanFull()
            ->schema([
                Textarea::make(self::FIELD)
                    ->hiddenLabel()
                    ->rows(2)
                    ->minLength(CorrectionService::REASON_MIN)
                    ->maxLength(CorrectionService::REASON_MAX)
                    ->placeholder('Contoh: No. SJ salah ketik, yang benar sesuai foto nota')
                    ->helperText('Wajib diisi bila ada yang diubah. Tercatat di tab Riwayat Perubahan.'),
            ]);
    }

    private static function description(TrackingOrder|PurchaseOrder|null $record): string
    {
        $pending = $record?->pendingCorrection();

        if ($pending instanceof Correction) {
            $turn = $pending->currentStep()?->label;

            return 'Masih ada perbaikan yang menunggu persetujuan'.($turn !== null ? " {$turn}" : '').'. Perubahan baru bisa dikirim setelah itu diputuskan'
                .($pending->user_id === auth()->id() ? ', atau batalkan di tab Riwayat Perubahan.' : '.');
        }

        return 'Perubahan tertentu perlu disetujui dulu sebelum tersimpan. Setelah menyimpan, Anda diberi tahu mana yang terjadi.';
    }
}
