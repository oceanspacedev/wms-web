<?php

namespace App\Filament\Resources\PurchaseOrders\Actions;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderArsipLink;
use App\Services\ScmArsipClient;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tombol "Pilih PO" dan "Kirim Ulang": menghubungkan penerimaan barang dengan PO di SCM Arsip
 * lalu mengirim fotonya ke sana.
 */
class ArsipPurchaseOrderActions
{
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
            ])
            ->action(function (PurchaseOrder $record, array $data): void {
                if ((string) ($data['opened_with'] ?? '') !== self::linkedPrograms($record)) {
                    self::stop('PO sudah diubah orang lain', 'Tutup lalu buka lagi Pilih PO untuk melihat PO terbaru.');
                }

                $hasNewPurchaseOrder = self::save($record, array_map('strval', $data['programs'] ?? []));

                Notification::make()
                    ->title('PO disimpan')
                    ->body($hasNewPurchaseOrder ? 'Foto sedang dikirim ke SCM Arsip di belakang layar.' : null)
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
     * Samakan tautan dengan PO yang dipilih. Tautan yang dilepas dipakai ulang untuk PO yang baru dipilih
     * (uuid tetap, SCM Arsip memindahkan dokumennya). Tautan yang fotonya sudah terkirim tidak bisa dilepas
     * begitu saja karena WMS tidak bisa menghapus dokumen di SCM Arsip.
     *
     * @param  list<string>  $programIds
     * @return bool Ada PO baru, jadi fotonya dikirim
     */
    private static function save(PurchaseOrder $record, array $programIds): bool
    {
        $programIds = array_values(array_unique(array_filter($programIds, filled(...))));
        $links = $record->arsipLinks()->orderBy('id')->get();
        $added = array_values(array_diff($programIds, $links->pluck('arsip_program_id')->all()));
        // Yang sudah terkirim dipasangkan lebih dulu dengan PO baru, supaya diganti, bukan ditolak
        $released = $links->whereNotIn('arsip_program_id', $programIds)
            ->sortByDesc(fn (PurchaseOrderArsipLink $link): bool => $link->wasSent())
            ->values();

        $chosen = collect($added)->mapWithKeys(fn (string $programId): array => [$programId => Cache::get(self::cacheKey($programId))]);

        if ($chosen->contains(null)) {
            self::stop('PO tidak ditemukan', 'Cari ulang PO-nya lalu simpan lagi.');
        }

        $stillSent = $released->slice(count($added))->filter(fn (PurchaseOrderArsipLink $link): bool => $link->wasSent());

        if ($stillSent->isNotEmpty()) {
            self::stop(
                'PO tidak bisa dilepas',
                'Fotonya sudah ada di SCM Arsip ('.$stillSent->map(fn (PurchaseOrderArsipLink $link): string => $link->po_sj_number ?: $link->arsip_program_id)->implode(', ')
                    .') dan tidak bisa dihapus dari WMS. Ganti dengan PO yang benar, atau minta tim SCM menghapusnya di SCM Arsip.',
            );
        }

        DB::transaction(function () use ($record, $released, $added, $chosen, $programIds): void {
            foreach ($released as $index => $link) {
                $programId = $added[$index] ?? null;

                if ($programId === null) {
                    $link->delete();

                    continue;
                }

                $link->update(['arsip_program_id' => $programId, 'po_sj_number' => $chosen[$programId]['no_po']]);
                $link->queueSending();
            }

            foreach (array_slice($added, $released->count()) as $programId) {
                $record->arsipLinks()->create(['arsip_program_id' => $programId, 'po_sj_number' => $chosen[$programId]['no_po']])->queueSending();
            }

            $numbers = $record->arsipLinks()->get()
                ->sortBy(fn (PurchaseOrderArsipLink $link): int => (int) array_search($link->arsip_program_id, $programIds, true))
                ->map(fn (PurchaseOrderArsipLink $link): ?string => $link->po_sj_number)
                ->filter(fn (?string $number): bool => filled($number));

            if ($numbers->isNotEmpty()) {
                $record->update(['no_po' => $numbers->implode(', ')]);
            }
        });

        // Halaman Lihat memakai record yang sama: tanpa ini status lama tetap tampil sampai dimuat ulang
        $record->unsetRelation('arsipLinks');

        return $added !== [];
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

    private static function stop(string $title, string $body): never
    {
        Notification::make()->title($title)->body($body)->danger()->persistent()->send();

        throw new Halt;
    }
}
