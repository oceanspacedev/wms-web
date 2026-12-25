<?php

namespace App\Services;

use App\Models\BadanUsaha;
use App\Models\Correction;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Models\User;
use App\Services\NotaOcr\NotaExtraction;
use App\Services\NotaOcr\NotaExtractionException;
use App\Services\NotaOcr\NotaExtractor;
use App\Services\NotaOcr\NotaImage;
use App\Services\NotaOcr\NotaProviderUnavailable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Verifikasi surat jalan terhadap foto nota: foto dibaca ulang oleh AI, lalu TrackingOrderNotaComparator
 * membandingkannya dengan isian kurir dan memutuskan tiap kolom. Kelas ini mengurus alurnya: membaca foto,
 * menerapkan kolom yang diputuskan, menyimpan riwayat (nilai lama selalu tersimpan), menilai ulang setelah
 * data pengiriman masuk, dan mengembalikan perbaikan.
 */
class TrackingOrderNotaVerificationService
{
    public function __construct(
        private NotaExtractor $extractor,
        private TrackingOrderNotaComparator $comparator,
    ) {}

    /**
     * @throws NotaProviderUnavailable provider AI menolak atau tidak bisa dihubungi; surat jalan tidak disentuh dan tetap antre
     */
    public function verify(TrackingOrder $order, ?User $user = null): TrackingOrderRevision
    {
        if (! $this->extractor->isConfigured()) {
            throw new NotaProviderUnavailable('Belum ada API key provider AI. Isi di menu Pengaturan > AI.');
        }

        try {
            $extraction = $this->extractor->extract(NotaImage::fromStorage($order->foto_nota_sj));
        } catch (NotaProviderUnavailable $exception) {
            throw $exception;
        } catch (NotaExtractionException $exception) {
            return $this->recordFailure($order, $user, $exception->getMessage());
        }

        if (! $extraction->isSuratJalan || $extraction->imageQuality === 'unreadable') {
            return $this->recordFailure($order, $user, $extraction->isSuratJalan
                ? 'Foto nota tidak terbaca.'
                : 'Foto yang tersimpan bukan foto nota surat jalan.', $extraction);
        }

        [$changes, $applied, $status] = $this->evaluate($order, $extraction);

        return $this->persist($order, $user, $extraction, TrackingOrderRevision::SOURCE_AI_VERIFICATION, $changes, $applied, $status);
    }

    /**
     * Surat jalan "Perlu dicek" dinilai ulang dari bacaan AI yang sudah tersimpan di riwayat, tanpa memanggil AI
     * lagi. Dipakai setelah data pengiriman masuk: saat foto dibaca pasangannya sering belum di-upload, jadi
     * kolom yang ragu baru bisa diputuskan belakangan. Null bila tidak ada yang berubah.
     */
    public function reevaluate(TrackingOrder $order): ?TrackingOrderRevision
    {
        if ($order->nota_verification_status !== TrackingOrderRevision::STATUS_NEEDS_REVIEW) {
            return null;
        }

        $repairs = $order->revisions()
            ->whereIn('source', TrackingOrderRevision::REPAIR_SOURCES)
            ->where('status', '!=', TrackingOrderRevision::STATUS_REVERTED)
            ->get();
        $last = $repairs->first();

        if ($last === null || $last->extraction === null) {
            return null;
        }

        $extraction = NotaExtraction::fromArray($last->extraction, (string) $last->provider, (string) $last->model);
        [$changes, $applied, $status] = $this->evaluate($order, $extraction);

        if ($status === TrackingOrderRevision::STATUS_NEEDS_REVIEW && $applied === []) {
            return null;
        }

        // Putaran ini tidak mengubah apa-apa, tapi perbaikan sebelumnya masih berlaku: surat jalannya tetap "Diperbaiki"
        $hasEarlierRepair = $repairs->contains(fn (TrackingOrderRevision $revision): bool => $revision->appliedChanges() !== []);
        $orderStatus = $status === TrackingOrderRevision::STATUS_NO_CHANGE && $hasEarlierRepair
            ? TrackingOrderRevision::STATUS_APPLIED
            : $status;

        return $this->persist($order, null, $extraction, TrackingOrderRevision::SOURCE_REEVALUATION, $changes, $applied, $status, $orderStatus);
    }

    /**
     * Nilai ulang semua surat jalan "Perlu dicek" (dipanggil setelah upload laporan pengiriman).
     *
     * @return int jumlah surat jalan yang berubah
     */
    public function reevaluatePending(): int
    {
        $changed = 0;

        TrackingOrder::query()
            ->where('nota_verification_status', TrackingOrderRevision::STATUS_NEEDS_REVIEW)
            ->chunkById(200, function (Collection $orders) use (&$changed): void {
                foreach ($orders as $order) {
                    if ($this->reevaluate($order) !== null) {
                        $changed++;
                    }
                }
            });

        return $changed;
    }

    /**
     * Putuskan tiap kolom dan status keseluruhannya; belum menyimpan apa pun.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>, 2: string} [semua kolom, kolom yang diperbaiki, status]
     */
    private function evaluate(TrackingOrder $order, NotaExtraction $extraction): array
    {
        $outcomes = $this->comparator->compare($order, $extraction, $this->personCorrectedFields($order));
        $changes = array_map(fn (array $outcome): array => $outcome['change'], $outcomes);
        if (isset($changes['badan_usaha_id'])) {
            // Asal badan usaha lama ikut disimpan supaya "Kembalikan" memulihkannya persis
            $changes['badan_usaha_id']['old_source'] = $order->badan_usaha_source;
        }

        $applied = array_filter($changes, fn (array $change): bool => $change['applied']);
        $needsReview = in_array(TrackingOrderNotaComparator::REVIEW, array_column($outcomes, 'outcome'), true);

        // Satu status untuk riwayat dan surat jalan; "perlu dicek" menang walau sebagian kolom sudah diperbaiki
        $status = match (true) {
            $needsReview => TrackingOrderRevision::STATUS_NEEDS_REVIEW,
            $applied !== [] => TrackingOrderRevision::STATUS_APPLIED,
            default => TrackingOrderRevision::STATUS_NO_CHANGE,
        };

        return [$changes, $applied, $status];
    }

    /**
     * @param  array<string, array<string, mixed>>  $changes
     * @param  array<string, array<string, mixed>>  $applied
     */
    private function persist(TrackingOrder $order, ?User $user, NotaExtraction $extraction, string $source, array $changes, array $applied, string $status, ?string $orderStatus = null): TrackingOrderRevision
    {
        return DB::transaction(function () use ($order, $user, $extraction, $source, $changes, $applied, $status, $orderStatus): TrackingOrderRevision {
            $revision = $order->revisions()->create([
                'user_id' => $user?->id,
                'source' => $source,
                'status' => $status,
                'provider' => $extraction->provider,
                'model' => $extraction->model,
                'field_changes' => array_values($changes),
                'extraction' => $extraction->toArray(),
            ]);

            foreach ($applied as $change) {
                $order->{$change['field']} = $change['new'];
            }

            // Badan usaha berasal dari kop foto nota bila baru saja diperbaiki dari foto, atau bila kop membenarkan
            // hasil tebakan. Tebakan yang sudah dibenarkan foto tidak ikut ditebak ulang saat No SJ-nya diperbaiki
            $readBadanUsahaId = $changes['badan_usaha_id']['new'] ?? null;
            $confirmsGuess = $readBadanUsahaId !== null
                && $readBadanUsahaId === $order->badan_usaha_id
                && $order->badan_usaha_source === BadanUsaha::SOURCE_CSA_MATCH;

            if (isset($applied['badan_usaha_id']) || $confirmsGuess) {
                $order->badan_usaha_source = BadanUsaha::SOURCE_OCR;
            }

            $order->nota_verification_status = $orderStatus ?? $status;

            // Waktu "dibaca AI" hanya berubah saat foto benar-benar dibaca
            if ($source === TrackingOrderRevision::SOURCE_AI_VERIFICATION) {
                $order->nota_verified_at = now();
            }

            $order->save();

            return $revision;
        });
    }

    /**
     * Kembalikan kolom yang diperbaiki satu verifikasi nota ke nilai sebelumnya. Kolom yang sudah diubah lagi
     * setelah verifikasi nota itu dilewati supaya koreksi admin berikutnya tidak tertimpa.
     */
    public function revert(TrackingOrderRevision $revision, ?User $user = null): TrackingOrderRevision
    {
        $order = $revision->trackingOrder;

        return DB::transaction(function () use ($revision, $order, $user): TrackingOrderRevision {
            $changes = [];

            foreach ($revision->appliedChanges() as $change) {
                $field = $change['field'];
                $isUnchangedSince = $this->comparator->sameValue($field, $this->comparator->currentValue($order, $field), $change['new']);

                $changes[] = [
                    ...Arr::except($change, 'old_source'),
                    'old' => $this->comparator->currentValue($order, $field),
                    'old_display' => $this->comparator->display($field, $this->comparator->currentValue($order, $field)),
                    'new' => $change['old'],
                    'new_display' => $this->comparator->display($field, $change['old']),
                    'applied' => $isUnchangedSince,
                    'reason' => $isUnchangedSince ? 'Dikembalikan ke isian sebelum verifikasi nota' : 'Sudah diubah lagi setelah verifikasi nota, tidak dikembalikan',
                ];

                if ($isUnchangedSince) {
                    $order->{$field} = $change['old'];

                    if ($field === 'badan_usaha_id') {
                        // Riwayat lama belum menyimpan asalnya: dianggap isian admin
                        $order->fill(['badan_usaha_id' => $change['old'], 'badan_usaha_source' => $change['old'] !== null ? ($change['old_source'] ?? BadanUsaha::SOURCE_ADMIN) : null]);
                    }
                }
            }

            $revert = $order->revisions()->create([
                'user_id' => $user?->id,
                'source' => TrackingOrderRevision::SOURCE_REVERT,
                'status' => TrackingOrderRevision::STATUS_REVERTED,
                'field_changes' => $changes,
            ]);

            $revision->update(['status' => TrackingOrderRevision::STATUS_REVERTED, 'reverted_by_revision_id' => $revert->id]);

            // Tetap tercatat sudah dibaca (cron tidak mengantrekan lagi); tombol Verifikasi Nota boleh membaca ulang
            $order->nota_verification_status = TrackingOrderRevision::STATUS_REVERTED;
            $order->save();

            return $revert;
        });
    }

    /**
     * Kolom yang sudah diperbaiki orang (aplikasi atau panel) dan perbaikannya berlaku.
     *
     * @return list<string>
     */
    private function personCorrectedFields(TrackingOrder $order): array
    {
        return $order->corrections()
            ->where('action', Correction::ACTION_UPDATE)
            ->whereIn('status', [Correction::STATUS_APPLIED, Correction::STATUS_APPROVED])
            ->pluck('changes')
            ->flatMap(fn (array $changes): array => array_column($changes, 'field'))
            ->unique()
            ->values()
            ->all();
    }

    private function recordFailure(TrackingOrder $order, ?User $user, string $message, ?NotaExtraction $extraction = null): TrackingOrderRevision
    {
        $revision = $order->revisions()->create([
            'user_id' => $user?->id,
            'source' => TrackingOrderRevision::SOURCE_AI_VERIFICATION,
            'status' => TrackingOrderRevision::STATUS_FAILED,
            'provider' => $extraction?->provider,
            'model' => $extraction?->model,
            'extraction' => $extraction?->toArray(),
            'error_message' => $message,
        ]);

        $order->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_FAILED, 'nota_verified_at' => now()])->saveQuietly();

        return $revision;
    }
}
