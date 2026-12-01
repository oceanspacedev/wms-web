<?php

namespace App\Services;

use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\DealerAlias;
use App\Models\TrackingOrder;
use Illuminate\Support\Collection;

/**
 * Saran alias dealer dari data: surat jalan yang belum tertaut, dengan baris laporan yang No SJ, badan usaha, dan
 * harganya cocok tapi nama dealernya lain sama sekali. Dikelompokkan per pasangan nama supaya admin cukup sekali
 * menyetujui "CV MITRA MANDIRI SUKSES = SMART CELL" untuk semua surat jalannya.
 */
class DealerAliasSuggester
{
    /**
     * @return Collection<int, array{key: string, courier: string, report: string, sj_numbers: list<string>}>
     */
    public function suggest(): Collection
    {
        $orders = TrackingOrder::query()
            ->whereNull('pair_locked_at')
            ->whereNull('bukan_csa_at')
            ->where('jumlah_value_nota', '>', 0)
            ->where('no_sj', '!=', '')
            ->whereDoesntHave('linkedShipments')
            ->get(['id', 'no_sj', 'nama_dealer', 'jumlah_value_nota', 'badan_usaha_id', 'badan_usaha_source']);

        $rowsBySj = $orders->isEmpty() ? collect() : CsaShipment::query()
            ->ledger()
            ->whereIn('no_sj', $orders->pluck('no_sj')->unique()->values()->all())
            ->whereNull('tracking_order_id')
            ->whereNotNull('badan_usaha_id')
            ->get(['id', 'no_sj', 'source', 'badan_usaha_id', 'tujuan_dealer', 'total_nominal_sj'])
            ->groupBy(fn (CsaShipment $row): string => mb_strtoupper(trim((string) $row->no_sj)));

        $pairs = [];

        foreach ($orders as $order) {
            $knownBadanUsahaId = $order->badan_usaha_source === BadanUsaha::SOURCE_CSA_MATCH ? null : $order->badan_usaha_id;

            foreach ($rowsBySj->get(mb_strtoupper(trim((string) $order->no_sj)), collect()) as $row) {
                if (($knownBadanUsahaId !== null && $row->badan_usaha_id !== $knownBadanUsahaId)
                    || ! TrackingOrderShipmentSyncService::isSamePrice((float) $order->jumlah_value_nota, $row)
                    || DealerMatcher::isSameDealer($order->nama_dealer, $row->tujuan_dealer)
                    || ! DealerMatcher::isDistinctive($order->nama_dealer)
                    || ! DealerMatcher::isDistinctive($row->tujuan_dealer)) {
                    continue;
                }

                $courier = DealerAlias::normalize($order->nama_dealer);
                $report = DealerAlias::normalize($row->tujuan_dealer);
                $key = md5($courier."\0".$report);

                $pairs[$key] ??= ['key' => $key, 'courier' => $courier, 'report' => $report, 'sj_numbers' => []];
                $pairs[$key]['sj_numbers'][] = (string) $order->no_sj;
            }
        }

        return collect($pairs)
            ->map(fn (array $pair): array => [...$pair, 'sj_numbers' => array_values(array_unique($pair['sj_numbers']))])
            ->sortBy([fn (array $a, array $b): int => count($b['sj_numbers']) <=> count($a['sj_numbers']), ['courier', 'asc']])
            ->values();
    }
}
