<?php

namespace App\Filament\Resources\Corrections\Concerns;

use App\Filament\Resources\Corrections\Actions\CorrectionActions;
use App\Filament\Resources\Corrections\RelationManagers\CorrectionHistoryRelationManager;
use App\Filament\Resources\Corrections\Schemas\CorrectionReasonSection;
use App\Models\Correction;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\Corrections\CorrectionRefused;
use App\Services\Corrections\CorrectionService;
use App\Support\CorrectionField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

/**
 * Halaman ubah SJ dan PO menyimpan lewat CorrectionService, sama seperti aplikasi: perubahan butuh alasan,
 * lalu langsung tersimpan atau menunggu jalur persetujuan.
 *
 * @mixin EditRecord
 */
trait SavesThroughCorrection
{
    /** Hasil simpan terakhir di permintaan ini; null bila tidak ada yang berubah. */
    protected ?Correction $savedCorrection = null;

    /**
     * Dipanggil dalam transaksi yang sama sebelum perbaikan dikirim, juga saat tidak ada yang berubah.
     */
    protected function beforeCorrection(TrackingOrder|PurchaseOrder $record): void {}

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $reason = $data[CorrectionReasonSection::FIELD] ?? null;
        unset($data[CorrectionReasonSection::FIELD]);

        $service = app(CorrectionService::class);

        // Dibaca ulang: Select relasi sudah mengisi model di memori dengan nilai form
        /** @var TrackingOrder|PurchaseOrder $fresh */
        $fresh = $record->newQuery()->findOrFail($record->getKey());
        $data = $this->withoutUntouchedPhotos($fresh, $data);
        $changed = $service->changedValues($fresh, $data, Correction::CHANNEL_PANEL);

        if ($changed !== [] && blank($reason)) {
            throw ValidationException::withMessages(['data.'.CorrectionReasonSection::FIELD => 'Tulis alasan perbaikannya.']);
        }

        try {
            $this->savedCorrection = DB::transaction(function () use ($service, $fresh, $data, $reason, $changed): ?Correction {
                $this->beforeCorrection($fresh);

                return $changed === [] ? null : $service->submit($fresh, $this->correctionUser(), Correction::CHANNEL_PANEL, $reason, $data);
            });
        } catch (CorrectionRefused $refused) {
            $this->refuseCorrection($refused, $fresh);
        }

        $this->record = $fresh->refresh();

        if ($this->savedCorrection !== null) {
            // Form menampilkan isi data sebenarnya: perbaikan yang menunggu belum mengubah apa pun
            $this->fillForm();
            $this->dispatch(CorrectionHistoryRelationManager::SAVED)->to(CorrectionHistoryRelationManager::class);
        }

        return $this->record;
    }

    /**
     * Perbaikan diputuskan atau dibatalkan di tab Riwayat Perubahan: form memuat ulang isi data, supaya simpan
     * berikutnya tidak membawa nilai lama.
     */
    #[On(CorrectionActions::DECIDED)]
    public function refreshAfterCorrectionDecided(): void
    {
        $this->record = $this->record->fresh();
        $this->fillForm();
    }

    protected function getSavedNotification(): ?Notification
    {
        $correction = $this->savedCorrection;

        if ($correction === null) {
            return parent::getSavedNotification();
        }

        if ($correction->isPending()) {
            $turn = $correction->currentStep()?->label;

            return Notification::make()
                ->warning()
                ->title('Perbaikan dikirim. Menunggu persetujuan.')
                ->body(($turn !== null ? "Menunggu {$turn}. " : '').'Data belum berubah sampai disetujui.')
                ->persistent();
        }

        return Notification::make()
            ->success()
            ->title('Perbaikan tersimpan')
            ->body('Tercatat di tab Riwayat Perubahan.');
    }

    /**
     * FileUpload membuang path yang filenya tidak ada di disk, jadi form mengirim kosong untuk foto yang tidak disentuh:
     * foto itu dilewati. Foto wajib yang filenya ada dan sengaja dikosongkan ditolak; yang tidak wajib boleh dikosongkan.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutUntouchedPhotos(TrackingOrder|PurchaseOrder $record, array $data): array
    {
        $disk = Storage::disk(config('filament.default_filesystem_disk'));

        foreach ($record::correctionFields() as $name => $field) {
            $path = $record->getAttribute($name);

            if ($field->type !== CorrectionField::PHOTO || ! array_key_exists($name, $data) || filled($data[$name]) || blank($path)) {
                continue;
            }

            if (! $disk->exists($path)) {
                unset($data[$name]);

                continue;
            }

            if ($field->required) {
                throw ValidationException::withMessages(["data.{$name}" => "{$field->label} tidak boleh dikosongkan. Ganti dengan foto yang benar."]);
            }
        }

        return $data;
    }

    /**
     * Penolakan pada kolom ditampilkan di kolomnya; selebihnya sebagai pemberitahuan.
     */
    private function refuseCorrection(CorrectionRefused $refused, TrackingOrder|PurchaseOrder $record): never
    {
        $field = match (true) {
            $refused->field === 'reason' => CorrectionReasonSection::FIELD,
            $refused->field !== null && $refused->field !== 'arsip_program_id' && array_key_exists($refused->field, $record::correctionFields()) => $refused->field,
            default => null,
        };

        if ($field !== null) {
            throw ValidationException::withMessages(["data.{$field}" => $refused->getMessage()]);
        }

        Notification::make()
            ->danger()
            ->title('Belum tersimpan')
            ->body($refused->getMessage())
            ->persistent()
            ->send();

        throw new Halt;
    }

    private function correctionUser(): User
    {
        /** @var User */
        return auth()->user();
    }
}
