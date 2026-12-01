<?php

namespace App\Console\Commands;

use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Services\TrackingOrderShipmentSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillSuratJalanPairingCommand extends Command
{
    /** Ejaan "sudah diterima" yang diseragamkan; dicocokkan persis supaya "BELUM DI TERIMA" tidak ikut berubah. */
    private const RECEIVED_SPELLINGS = ['sudah diterima', 'diterima', 'sudah di terima', 'di terima'];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'surat-jalan:backfill';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Rapikan data lama setelah migrasi badan usaha & pasangan surat jalan (aman dijalankan ulang)';

    /**
     * Execute the console command.
     */
    public function handle(TrackingOrderShipmentSyncService $sync): int
    {
        $this->components->task('Rapikan No SJ lama ke 10 digit', fn () => $this->normalizeNoSj());
        $this->components->task('Terjemahkan teks badan usaha Data Pengiriman ke master', fn () => CsaShipment::syncBadanUsahaIds());
        $this->components->task('Seragamkan ejaan status diterima menjadi RECEIVED', fn () => $this->normalizeReceivedStatus());
        $this->components->task('Tandai nota non-penjualan (036xxx) sebagai Bukan CSA', fn () => $this->markNonSalesNotas());

        $stats = [];
        $this->components->task('Tautkan surat jalan ke Data Pengiriman', function () use ($sync, &$stats): void {
            $stats = $sync->syncAll();
        });

        $this->components->info("Tertaut {$stats['linked']}, dilepas {$stats['unlinked']}, badan usaha ditebak {$stats['guessed']}.");

        return self::SUCCESS;
    }

    /**
     * Tanpa event model: "SJ-2610006866" dan ",2611000084" menjadi 10 digitnya; ketikan asli ada di no_sj_input.
     */
    private function normalizeNoSj(): void
    {
        DB::table('tracking_orders')->orderBy('id')->select(['id', 'no_sj'])->chunkById(500, function ($orders): void {
            foreach ($orders as $order) {
                $normalized = TrackingOrder::normalizeNoSj($order->no_sj);

                if ($normalized !== $order->no_sj) {
                    DB::table('tracking_orders')->where('id', $order->id)->update(['no_sj' => $normalized]);
                }
            }
        });
    }

    /**
     * Hanya data di aplikasi; Google Sheet tidak ikut diperbarui.
     */
    private function normalizeReceivedStatus(): void
    {
        $values = DB::table('csa_shipments')
            ->whereNotNull('status_pengiriman')
            ->distinct()
            ->pluck('status_pengiriman')
            ->filter(fn (string $value): bool => in_array(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value))), self::RECEIVED_SPELLINGS, true))
            ->reject(fn (string $value): bool => $value === CsaShipment::STATUS_RECEIVED)
            ->values()
            ->all();

        if ($values !== []) {
            DB::table('csa_shipments')
                ->whereIn('status_pengiriman', $values)
                ->update(['status_pengiriman' => CsaShipment::STATUS_RECEIVED]);
        }
    }

    private function markNonSalesNotas(): void
    {
        $ids = DB::table('tracking_orders')
            ->whereNull('bukan_csa_at')
            ->where('no_sj', 'like', '0%')
            ->get(['id', 'no_sj'])
            ->filter(fn (object $order): bool => TrackingOrder::isNonSalesNoSj($order->no_sj))
            ->pluck('id');

        foreach ($ids->chunk(500) as $chunk) {
            DB::table('tracking_orders')->whereIn('id', $chunk->all())->update(['bukan_csa_at' => now()]);
        }
    }
}
