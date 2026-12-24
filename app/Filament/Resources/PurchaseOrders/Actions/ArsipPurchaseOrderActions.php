<?php

namespace App\Filament\Resources\PurchaseOrders\Actions;

use App\Models\Correction;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderArsipLink;
use App\Models\User;
use App\Services\Corrections\CorrectionRefused;
use App\Services\Corrections\CorrectionService;
use App\Services\ScmArsipClient;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tombol "Pilih PO" dan "Kirim Ulang": menghubungkan penerimaan barang dengan PO di SCM Arsip
 * lalu mengirim fotonya ke sana. Pilihan PO disimpan lewat CorrectionService (PurchaseOrder::replaceArsipLinks).
 */
class ArsipPurchaseOrderActions
{
    public const FIRST_CHOICE_REASON = 'Memilih PO di SCM Arsip';

    public static function choose(): Action
    {
        return Action::make('chooseArsipPurchaseOrders')
            ->label('Pilih PO')
            ->icon(Heroicon::OutlinedLink)
            ->color('gray')
            ->visible(fn (PurchaseOrder $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->modalHeading('Pilih PO di SCM Arsip')
            ->modalDescription('Foto DO, resi, dan penerimaan dikirim ke PO yang dipilih. Nomor PO yang sama bisa ada di dua badan usaha, jadi cek supplier, badan usaha, dan gudangnya.')
            ->modalSubmitActionLabel('Simpan')
            ->fillForm(fn (PurchaseOrder $record): array => [
                'programs' => $record->arsipLinks()->orderBy('id')->pluck('arsip_program_id')->all(),
                'opened_with' => self::linkedPrograms($record),
                // PO pertama tidak perlu persetujuan, jadi alasannya cukup diisikan
                'reason' => $record->arsipLinks()->exists() ? null : self::FIRST_CHOICE_REASON,
            ])
            ->schema([
                // PO yang terlihat saat modal dibuka, untuk tahu apakah orang lain mengubahnya sebelum disimpan
                Hidden::make('opened_with'),
                Select::make('programs')
                    ->label('PO')
                    ->multiple()
                    ->searchable()
                    // Daftar pertama dicari dari nomor PO yang sudah diketik, tanpa nomor: PO terbaru
                    ->options(fn (PurchaseOrder $record): array => self::searchOptions(ScmArsipClient::poDigits($record->no_po)))
                    ->getSearchResultsUsing(fn (string $search): array => self::searchOptions($search))
                    ->getOptionLabelsUsing(fn (array $values, PurchaseOrder $record): array => self::optionLabels($values, $record))
                    ->searchPrompt('Ketik nomor PO, supplier, atau judul')
                    ->noSearchResultsMessage('PO tidak ditemukan di SCM Arsip')
                    ->helperText('Satu DO bisa membawa beberapa PO. Mengganti PO yang salah ikut memindahkan fotonya di SCM Arsip.'),
                Textarea::make('reason')
                    ->label('Alasan')
                    ->required()
                    ->minLength(CorrectionService::REASON_MIN)
                    ->maxLength(CorrectionService::REASON_MAX)
                    ->rows(2)
                    ->placeholder('Contoh: PO yang dipilih sebelumnya salah badan usaha')
                    ->helperText('Mengganti PO yang sudah dipilih perlu disetujui dulu. Tercatat di tab Riwayat Perubahan.'),
            ])
            ->action(function (PurchaseOrder $record, array $data): void {
                if ((string) ($data['opened_with'] ?? '') !== self::linkedPrograms($record)) {
                    self::stop('PO sudah diubah orang lain', 'Tutup lalu buka lagi Pilih PO untuk melihat PO terbaru.');
                }

                $added = array_diff(array_map('strval', $data['programs'] ?? []), $record->arsipLinks()->pluck('arsip_program_id')->all());

                try {
                    $correction = app(CorrectionService::class)->submit(
                        $record,
                        self::user(),
                        Correction::CHANNEL_PANEL,
                        $data['reason'] ?? null,
                        ['arsip_program_id' => self::chosen($record, array_map('strval', $data['programs'] ?? []))],
                    );
                } catch (CorrectionRefused $refused) {
                    self::stop('PO belum disimpan', $refused->getMessage());
                }

                // Halaman Lihat memakai record yang sama: tanpa ini status lama tetap tampil sampai dimuat ulang
                $record->unsetRelation('arsipLinks');
                $record->refresh();

                if ($correction->isPending()) {
                    Notification::make()
                        ->title('Perubahan PO dikirim. Menunggu persetujuan.')
                        ->body('Menunggu '.$correction->currentStep()?->label.'. PO belum berubah sampai disetujui.')
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('PO disimpan')
                    ->body($added !== [] ? 'Foto sedang dikirim ke SCM Arsip di belakang layar.' : null)
                    ->success()
                    ->send();
            });
    }

    public static function resend(): Action
    {
        return Action::make('resendArsipPhotos')
            ->label('Kirim Ulang')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->visible(fn (PurchaseOrder $record): bool => $record->arsipStatus() === PurchaseOrderArsipLink::STATUS_FAILED
                && (auth()->user()?->can('update', $record) ?? false))
            ->requiresConfirmation()
            ->modalHeading('Kirim ulang foto ke SCM Arsip?')
            ->action(function (PurchaseOrder $record): void {
                $record->arsipLinks()->where('status', PurchaseOrderArsipLink::STATUS_FAILED)->get()->each->queueSending();
                $record->unsetRelation('arsipLinks');

                Notification::make()
                    ->title('Foto dikirim ulang')
                    ->body('Foto sedang dikirim ke SCM Arsip di belakang layar.')
                    ->info()
                    ->send();
            });
    }

    /**
     * Keterangan saat menghapus penerimaan: foto yang sudah terkirim tetap ada di SCM Arsip,
     * karena WMS tidak bisa menghapusnya di sana. Tanpa foto terkirim: keterangan bawaan.
     *
     * @param  Collection<int, PurchaseOrder>  $records
     */
    public static function deleteWarning(Collection $records): ?string
    {
        $sent = PurchaseOrder::query()
            ->whereKey($records->pluck('id')->all())
            ->whereHas('arsipLinks', fn (Builder $links) => $links->whereNotNull('sent_at'))
            ->count();

        if ($sent === 0) {
            return null;
        }

        $photos = $records->count() === 1 ? 'Foto penerimaan ini' : "Foto dari {$sent} penerimaan";

        return "{$photos} sudah ada di SCM Arsip dan tidak ikut terhapus di sana. Minta tim SCM menghapusnya bila perlu.";
    }

    /**
     * PO pilihan beserta nomornya: dari hasil pencarian yang diingat, atau dari tautan yang sudah ada.
     *
     * @param  list<string>  $programIds
     * @return list<array{program_id: string, no_po: ?string}>
     */
    private static function chosen(PurchaseOrder $record, array $programIds): array
    {
        $links = $record->arsipLinks()->get()->keyBy('arsip_program_id');

        return collect($programIds)
            ->filter(fn (string $programId): bool => filled($programId))
            ->unique()
            ->map(function (string $programId) use ($links): array {
                $row = Cache::get(self::cacheKey($programId));
                $link = $links->get($programId);

                if (! is_array($row) && $link === null) {
                    self::stop('PO tidak ditemukan', 'Cari ulang PO-nya lalu simpan lagi.');
                }

                return ['program_id' => $programId, 'no_po' => is_array($row) ? $row['no_po'] : $link->po_sj_number];
            })
            ->values()
            ->all();
    }

    /**
     * Pilihan PO dari SCM Arsip: nomor, supplier, badan usaha, dan gudang, karena nomornya bisa kembar.
     *
     * @return array<string, string>
     */
    private static function searchOptions(?string $search): array
    {
        try {
            $rows = app(ScmArsipClient::class)->searchPurchaseOrders($search, 50);
        } catch (Throwable $e) {
            Log::warning('Gagal memuat daftar PO dari SCM Arsip', [
                'error' => $e instanceof RequestException ? "HTTP {$e->response->status()}" : $e->getMessage(),
            ]);

            Notification::make()
                ->title('Daftar PO sedang tidak bisa dimuat')
                ->body('SCM Arsip belum bisa dihubungi. Coba lagi sebentar lagi.')
                ->warning()
                ->send();

            return [];
        }

        // Diingat agar saat disimpan nomor PO pilihan diketahui tanpa memanggil SCM Arsip lagi.
        // putMany dengan daftar kosong melempar error di Laravel, jadi pencarian tanpa hasil dilewati.
        if ($rows !== []) {
            Cache::putMany(collect($rows)->keyBy(fn (array $row): string => self::cacheKey($row['program_id']))->all(), now()->addHours(12));
        }

        return collect($rows)->mapWithKeys(fn (array $row): array => [$row['program_id'] => self::label($row)])->all();
    }

    /**
     * @param  array<int, string>  $values
     * @return array<string, string>
     */
    private static function optionLabels(array $values, PurchaseOrder $record): array
    {
        $links = $record->arsipLinks->keyBy('arsip_program_id');

        return collect($values)->mapWithKeys(function (string $programId) use ($links): array {
            $row = Cache::get(self::cacheKey($programId));

            return [$programId => is_array($row) ? self::label($row) : ($links->get($programId)?->po_sj_number ?: $programId)];
        })->all();
    }

    /**
     * @param  array{no_po: string, nama_supplier: ?string, badan_usaha: ?string, kode_gudang: ?string}  $row
     */
    private static function label(array $row): string
    {
        return collect([$row['no_po'], $row['nama_supplier'], $row['badan_usaha'], $row['kode_gudang']])
            ->filter(fn (?string $part): bool => filled($part))
            ->implode(' · ');
    }

    private static function linkedPrograms(PurchaseOrder $record): string
    {
        return $record->arsipLinks()->orderBy('arsip_program_id')->pluck('arsip_program_id')->implode(',');
    }

    private static function cacheKey(string $programId): string
    {
        return 'scm-arsip:purchase-order:'.$programId;
    }

    private static function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    private static function stop(string $title, string $body): never
    {
        Notification::make()->title($title)->body($body)->danger()->persistent()->send();

        throw new Halt;
    }
}
