<?php

namespace App\Console\Commands;

use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Services\NotaOcr\NotaExtractor;
use App\Services\NotaOcr\NotaOcrSettings;
use App\Services\TrackingOrderNotaVerificationService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class VerifyTrackingOrderNotasCommand extends Command
{
    /** Surat jalan yang gagal dibaca baru dicoba lagi setelah jeda ini. */
    private const RETRY_AFTER_HOURS = 6;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'surat-jalan:verify-nota
                            {ids?* : ID surat jalan tertentu}
                            {--scheduled : Mode cron: ikuti saklar, interval, dan jumlah per putaran dari Pengaturan AI}
                            {--pending : Hanya yang belum pernah diverifikasi}
                            {--status= : Hanya yang status verifikasi nota terakhirnya ini (failed, needs_review, ...)}
                            {--limit= : Batasi jumlah surat jalan}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Perbaiki isian surat jalan dengan membaca ulang foto nota memakai AI (riwayat nilai lama tetap tersimpan)';

    /**
     * Execute the console command.
     */
    public function handle(NotaOcrSettings $settings, NotaExtractor $extractor, TrackingOrderNotaVerificationService $service): int
    {
        if (! $settings->isEnabled()) {
            $this->components->warn('Verifikasi nota dimatikan di Pengaturan AI.');

            return self::SUCCESS;
        }

        if ($this->option('scheduled') && (! $settings->isAutoEnabled() || ! $settings->isDue())) {
            return self::SUCCESS;
        }

        if (! $extractor->isConfigured()) {
            $this->error('Belum ada API key provider AI. Isi di menu Pengaturan > AI.');

            return self::FAILURE;
        }

        $ids = $this->option('scheduled') ? $this->scheduledBatch($settings) : $this->selectedIds();

        if ($ids->isEmpty()) {
            if ($this->option('scheduled')) {
                $settings->recordRun();
            }

            $this->info('Tidak ada surat jalan yang cocok.');

            return self::SUCCESS;
        }

        $totals = array_fill_keys(array_keys(TrackingOrderRevision::STATUS_LABELS), 0);
        $bar = $this->output->createProgressBar($ids->count());

        foreach ($ids as $id) {
            $order = TrackingOrder::query()->find($id);
            if ($order !== null) {
                $totals[$service->verify($order)->status]++;
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        if ($this->option('scheduled')) {
            $settings->recordRun();
        }

        $this->table(['Hasil', 'Jumlah SJ'], collect($totals)
            ->filter()
            ->map(fn (int $count, string $status): array => [TrackingOrderRevision::STATUS_LABELS[$status], $count])
            ->values()
            ->all());

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, int>
     */
    private function selectedIds(): Collection
    {
        return TrackingOrder::query()
            ->withNotaPhoto()
            ->when($this->argument('ids'), fn (Builder $q, array $ids) => $q->whereKey($ids))
            ->when($this->option('pending'), fn (Builder $q) => $q->whereNull('nota_verified_at'))
            ->when($this->option('status'), fn (Builder $q, string $status) => $q->where('nota_verification_status', $status))
            ->orderBy('id')
            ->when($this->option('limit'), fn (Builder $q, string $limit) => $q->limit((int) $limit))
            ->pluck('id');
    }

    /**
     * Satu putaran cron: surat jalan terbaru yang belum diverifikasi dulu, sisanya untuk coba ulang yang gagal karena
     * AI tidak bisa dihubungi. Foto yang sudah dibaca tapi tidak terbaca / bukan nota tidak dicoba ulang: token sudah
     * terpakai dan foto yang sama akan memberi hasil yang sama.
     *
     * @return Collection<int, int>
     */
    private function scheduledBatch(NotaOcrSettings $settings): Collection
    {
        $size = $settings->batchSize();

        $pending = TrackingOrder::query()
            ->awaitingNotaVerification()
            ->latest('id')
            ->limit($size)
            ->pluck('id');

        if ($pending->count() >= $size) {
            return $pending;
        }

        $retry = TrackingOrder::query()
            ->withNotaPhoto()
            ->where('nota_verification_status', TrackingOrderRevision::STATUS_FAILED)
            ->where('nota_verified_at', '<=', now()->subHours(self::RETRY_AFTER_HOURS))
            ->whereDoesntHave('revisions', fn (Builder $q) => $q->where('status', TrackingOrderRevision::STATUS_FAILED)->whereNotNull('extraction'))
            ->whereHas('revisions', fn (Builder $q) => $q->where('status', TrackingOrderRevision::STATUS_FAILED), '<', $settings->maxFailedAttempts())
            ->oldest('nota_verified_at')
            ->limit($size - $pending->count())
            ->pluck('id');

        return $pending->concat($retry)->values();
    }
}
