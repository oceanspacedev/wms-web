<?php

namespace App\Filament\Resources\Corrections\Actions;

use App\Models\Correction;
use App\Models\User;
use App\Services\Corrections\CorrectionApprovers;
use App\Services\Corrections\CorrectionRefused;
use App\Services\Corrections\CorrectionService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Tombol di menu Perbaikan dan tab Riwayat Perubahan: lihat nilai lama dan baru, setujui, tolak, atau batalkan.
 * Setiap keputusan mengirim event DECIDED supaya halaman ubah dan tab riwayatnya memuat ulang datanya,
 * kecuali bila datanya terhapus: dari tab riwayat halaman langsung kembali ke daftar.
 */
class CorrectionActions
{
    /** Livewire event setelah perbaikan disetujui, ditolak, atau dibatalkan. */
    public const DECIDED = 'correction-decided';

    /**
     * Dibuka juga dengan mengetuk barisnya. Di ponsel tombol baris tidak terlihat, jadi keputusan ada di kaki modal.
     */
    public static function detail(): Action
    {
        return Action::make('detail')
            ->label('Detail')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->modalHeading(fn (Correction $record): string => "Perbaikan {$record->record_label}")
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->modalContent(fn (Correction $record): View => self::content($record))
            ->extraModalFooterActions([
                self::approve()->cancelParentActions(),
                self::reject()->cancelParentActions(),
                self::cancel()->cancelParentActions(),
            ]);
    }

    public static function approve(): Action
    {
        return Action::make('approve')
            ->label('Setujui')
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->visible(fn (Correction $record): bool => self::canDecide($record))
            ->modalHeading(fn (Correction $record): string => "Setujui perbaikan {$record->record_label}?")
            ->modalDescription(fn (Correction $record): string => self::approveDescription($record))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalContent(fn (Correction $record): View => self::content($record))
            ->schema([
                Textarea::make('note')
                    ->label('Catatan (boleh kosong)')
                    ->rows(2)
                    ->maxLength(CorrectionService::REASON_MAX),
            ])
            ->modalSubmitActionLabel('Setujui')
            ->action(function (Correction $record, array $data, Component $livewire): void {
                $correction = self::run(fn (CorrectionService $service): Correction => $service->approve($record, self::user(), $data['note'] ?? null), $livewire);

                Notification::make()
                    ->success()
                    ->title($correction->isPending() ? 'Disetujui, lanjut ke '.$correction->currentStep()?->label : 'Perbaikan disetujui dan diterapkan')
                    ->send();
            });
    }

    public static function reject(): Action
    {
        return Action::make('reject')
            ->label('Tolak')
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->visible(fn (Correction $record): bool => self::canDecide($record))
            ->modalHeading(fn (Correction $record): string => "Tolak perbaikan {$record->record_label}?")
            ->modalDescription('Data tidak diubah. Pengaju bisa memperbaiki lalu mengirim ulang.')
            ->modalWidth(Width::FiveExtraLarge)
            ->modalContent(fn (Correction $record): View => self::content($record))
            ->schema([
                Textarea::make('note')
                    ->label('Catatan untuk pengaju')
                    ->helperText('Wajib: jelaskan kenapa ditolak.')
                    ->rows(2)
                    ->required()
                    ->maxLength(CorrectionService::REASON_MAX),
            ])
            ->modalSubmitActionLabel('Tolak')
            ->action(function (Correction $record, array $data, Component $livewire): void {
                self::run(fn (CorrectionService $service): Correction => $service->reject($record, self::user(), $data['note'] ?? null), $livewire);

                Notification::make()->success()->title('Perbaikan ditolak')->send();
            });
    }

    /**
     * Pengaju menarik perbaikannya selama masih menunggu, sama seperti di aplikasi.
     */
    public static function cancel(): Action
    {
        return Action::make('cancelCorrection')
            ->label('Batalkan pengajuan')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(fn (Correction $record): bool => $record->isPending() && $record->user_id === auth()->id())
            ->requiresConfirmation()
            ->modalHeading(fn (Correction $record): string => "Batalkan pengajuan perbaikan {$record->record_label}?")
            ->modalDescription('Data tidak diubah. Setelah dibatalkan Anda bisa mengirim perbaikan baru.')
            ->modalSubmitActionLabel('Batalkan pengajuan')
            ->action(function (Correction $record, Component $livewire): void {
                self::run(fn (CorrectionService $service): Correction => $service->cancel($record, self::user()), $livewire);

                Notification::make()->success()->title('Pengajuan dibatalkan')->send();
            });
    }

    private static function content(Correction $record): View
    {
        return view('filament.corrections.correction-detail', ['correction' => $record->loadMissing('steps')]);
    }

    private static function approveDescription(Correction $record): string
    {
        $remaining = $record->steps->where('status', 'waiting')->count();

        if (app(CorrectionApprovers::class)->isSuperAdmin(self::user()) && $remaining > 1) {
            return 'Sebagai super admin, persetujuan Anda menyelesaikan semua langkah yang tersisa dan langsung menerapkan perbaikannya.';
        }

        return $remaining > 1
            ? 'Setelah Anda setujui, perbaikan lanjut ke langkah berikutnya.'
            : ($record->isDelete() ? 'Data ini langsung dihapus. Isinya tetap tersimpan di riwayat.' : 'Perubahan langsung diterapkan ke data.');
    }

    private static function canDecide(Correction $record): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(CorrectionApprovers::class)->canDecide($record->loadMissing('steps'), $user);
    }

    /**
     * @param  callable(CorrectionService): Correction  $decide
     */
    private static function run(callable $decide, Component $livewire): Correction
    {
        try {
            $correction = $decide(app(CorrectionService::class));
        } catch (CorrectionRefused $refused) {
            Notification::make()->danger()->title('Tidak bisa diputuskan')->body($refused->getMessage())->persistent()->send();

            throw new Halt;
        }

        // Data di halaman ini baru saja terhapus: halamannya tidak bisa dimuat ulang, jadi kembali ke daftar
        if ($livewire instanceof RelationManager && $correction->isDelete() && $correction->status === Correction::STATUS_APPROVED) {
            $livewire->redirect($livewire->getPageClass()::getResource()::getUrl('index'));

            return $correction;
        }

        $livewire->dispatch(self::DECIDED);

        return $correction;
    }

    private static function user(): User
    {
        /** @var User */
        return auth()->user();
    }
}
