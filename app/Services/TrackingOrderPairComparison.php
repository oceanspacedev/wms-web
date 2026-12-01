<?php

namespace App\Services;

use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use Carbon\CarbonInterface;

/**
 * Bandingkan kolom kunci satu pasangan Surat Jalan dan Data Pengiriman berdampingan, supaya orang bisa langsung
 * melihat pasangan itu benar-benar sinkron atau ada yang salah tanpa membuka dua halaman. Aturan "dealer sama"
 * dan "nominal sama" memakai aturan yang sama dengan penebak badan usaha.
 */
class TrackingOrderPairComparison
{
    public const SAME = 'same';

    /** Tidak persis sama tapi menunjuk hal yang sama (ejaan/nama lain dealer, selisih nominal pembulatan). */
    public const SIMILAR = 'similar';

    public const DIFFERENT = 'different';

    /** Salah satu sisi belum diisi, jadi belum bisa dibandingkan. */
    public const MISSING = 'missing';

    /** Ditampilkan untuk dilihat saja, bukan bukti pasangan (nilainya bisa ditulis oleh surat jalan itu sendiri). */
    public const INFO = 'info';

    /**
     * @var array<string, array{label: string, color: string}>
     */
    public const VERDICTS = [
        self::SAME => ['label' => 'Sama', 'color' => 'success'],
        self::SIMILAR => ['label' => 'Dianggap sama', 'color' => 'info'],
        self::DIFFERENT => ['label' => 'Beda', 'color' => 'danger'],
        self::MISSING => ['label' => 'Belum ada', 'color' => 'warning'],
        self::INFO => ['label' => 'Info', 'color' => 'gray'],
    ];

    /**
     * @return list<array{field: string, label: string, surat_jalan: ?string, data_pengiriman: ?string, verdict: string, note: ?string}>
     */
    public function compare(TrackingOrder $order, CsaShipment $shipment): array
    {
        return [
            $this->noSj($order, $shipment),
            $this->badanUsaha($order, $shipment),
            $this->dealer($order, $shipment),
            $this->nominal($order, $shipment),
            $this->dateRow('tanggal_nota', 'Tanggal nota / order', $order->tanggal_nota, $shipment->tanggal_order),
            $this->tanggalDiterima($order, $shipment),
        ];
    }

    /**
     * Baris perbandingan dan ringkasannya, dipakai PairComparisonEntries dan indikator tabel.
     *
     * @return array{rows: list<array<string, mixed>>, summary: array{color: string, label: string, text: string}}
     */
    public function viewData(TrackingOrder $order, CsaShipment $shipment): array
    {
        $rows = $this->compare($order, $shipment);

        return ['rows' => $rows, 'summary' => $this->pairSummary($order, $shipment, $rows)];
    }

    /**
     * @param  list<array{field: string, label: string, verdict: string}>  $rows
     * @return array{color: string, label: string, text: string}
     */
    private function pairSummary(TrackingOrder $order, CsaShipment $shipment, array $rows): array
    {
        $keys = array_filter($rows, fn (array $row): bool => in_array($row['field'], ['no_sj', 'badan_usaha', 'nama_dealer', 'jumlah_value_nota'], true));
        $summary = $this->summary($keys);
        $isLinked = $order->id !== null && $shipment->tracking_order_id === $order->id;
        if (! $isLinked) {
            if ($summary['color'] === 'success') {
                return ['color' => 'warning', 'label' => 'Belum tertaut', 'text' => 'Nomor SJ, badan usaha, dealer, dan nominal cocok. Periksa calon pasangan lain dan bukti terima sebelum menautkan.'];
            }
            $summary['color'] = $summary['color'] === 'danger' ? 'danger' : 'warning';
            $summary['label'] = 'Belum tertaut';
            $summary['text'] = 'Calon pasangan. '.$summary['text'];

            return $summary;
        }

        $manual = $shipment->link_source === CsaShipment::LINK_ADMIN;
        if ($shipment->link_source === CsaShipment::LINK_AUTO && (float) $shipment->total_nominal_sj === 0.0 && $summary['color'] === 'warning') {
            return ['color' => 'gray', 'label' => 'Baris pendamping', 'text' => 'Nominal baris ini kosong. Periksa nominal pada baris penjualan pasangannya.'];
        }
        if ($summary['color'] === 'success' && ! TrackingOrderShipmentSyncService::isFullMatch($order, $shipment, $order->badan_usaha_id)) {
            $summary = ['color' => 'warning', 'text' => 'Pasangan ini memerlukan konfirmasi operator.'];
        }
        $summary['label'] = match ($summary['color']) {
            'danger' => 'Tertaut · data berbeda',
            'warning' => 'Tertaut · data kurang',
            default => $manual ? 'Cocok · tautan admin' : 'Cocok',
        };
        $summary['text'] = ($manual ? 'Ditautkan oleh admin. ' : 'Ditautkan otomatis. ').$summary['text'];

        return $summary;
    }

    /**
     * Ringkasan untuk judul tabel: kolom yang beda dan yang belum ada.
     *
     * @param  list<array{label: string, verdict: string}>  $rows
     * @return array{color: string, text: string}
     */
    public function summary(array $rows): array
    {
        $labelsOf = fn (string $verdict): array => array_column(array_filter($rows, fn (array $row): bool => $row['verdict'] === $verdict), 'label');
        $different = $labelsOf(self::DIFFERENT);
        $missing = $labelsOf(self::MISSING);

        return match (true) {
            $different !== [] => ['color' => 'danger', 'text' => count($different).' kolom kunci beda: '.implode(', ', $different).'. Cek mana yang salah.'],
            $missing !== [] => ['color' => 'warning', 'text' => 'Kolom yang terisi sinkron. Belum bisa dibandingkan: '.implode(', ', $missing).'.'],
            default => ['color' => 'success', 'text' => 'Semua kolom kunci sinkron.'],
        };
    }

    private function noSj(TrackingOrder $order, CsaShipment $shipment): array
    {
        $typed = filled($order->no_sj_input) && $order->no_sj_input !== $order->no_sj ? $order->no_sj_input : null;

        $verdict = match (true) {
            blank($order->no_sj) || blank($shipment->no_sj) => self::MISSING,
            TrackingOrderShipmentSyncService::sjKey($order->no_sj) === TrackingOrderShipmentSyncService::sjKey($shipment->no_sj) => self::SAME,
            default => self::DIFFERENT,
        };

        return $this->row(
            'no_sj',
            'No SJ',
            $order->no_sj,
            $shipment->no_sj,
            $verdict,
            $typed !== null ? "Kurir mengetik \"{$typed}\", sudah dirapikan" : null,
        );
    }

    private function badanUsaha(TrackingOrder $order, CsaShipment $shipment): array
    {
        $orderValue = $order->badanUsaha?->nama;
        $source = BadanUsaha::SOURCE_LABELS[$order->badan_usaha_source] ?? null;

        [$verdict, $note] = match (true) {
            $order->badan_usaha_id === null => [self::MISSING, 'Badan usaha surat jalan belum diketahui'],
            $shipment->badan_usaha_id === null => [self::MISSING, 'Ejaan badan usaha di Data Pengiriman belum dikenal master'],
            $order->badan_usaha_id === $shipment->badan_usaha_id => [self::SAME, null],
            default => [self::DIFFERENT, null],
        };

        return $this->row(
            'badan_usaha',
            'Badan usaha',
            $orderValue !== null && $source !== null ? "{$orderValue} ({$source})" : $orderValue,
            $shipment->badan_usaha,
            $verdict,
            $note,
        );
    }

    private function dealer(TrackingOrder $order, CsaShipment $shipment): array
    {
        $normalize = fn (?string $value): string => mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $value)));

        [$verdict, $note] = match (true) {
            blank($order->nama_dealer) || blank($shipment->tujuan_dealer) => [self::MISSING, null],
            ! DealerMatcher::isSameDealer($order->nama_dealer, $shipment->tujuan_dealer) => [self::DIFFERENT, 'Periksa nama dealer pada nota dan Data Pengiriman'],
            $normalize($order->nama_dealer) === $normalize($shipment->tujuan_dealer) => [self::SAME, null],
            DealerMatcher::isSameSpelling($order->nama_dealer, $shipment->tujuan_dealer) => [self::SIMILAR, 'Ejaan beda, dealer yang sama'],
            default => [self::SIMILAR, 'Nama lain dealer ini (alias dealer terdaftar)'],
        };

        return $this->row('nama_dealer', 'Dealer', $order->nama_dealer, $shipment->tujuan_dealer, $verdict, $note);
    }

    private function nominal(TrackingOrder $order, CsaShipment $shipment): array
    {
        $orderValue = (float) $order->jumlah_value_nota;
        $shipmentValue = (float) $shipment->total_nominal_sj;
        $difference = abs($orderValue - $shipmentValue);

        [$verdict, $note] = match (true) {
            $orderValue <= 0 => [self::MISSING, 'Kurir tidak mengisi nominal'],
            $shipmentValue <= 0 => [self::MISSING, 'Nominal di Data Pengiriman kosong'],
            $orderValue === $shipmentValue => [self::SAME, null],
            DealerMatcher::isSameNominal($orderValue, $shipmentValue) => [self::SIMILAR, 'Selisih '.self::rupiah($difference).' (maksimal 1%)'],
            TrackingOrderShipmentSyncService::isSamePrice($orderValue, $shipment) => [self::SIMILAR, 'Laporan CSA tanpa PPN: × 1,11 = '.self::rupiah($shipmentValue * TrackingOrderShipmentSyncService::PPN_FACTOR)],
            default => [self::DIFFERENT, 'Selisih '.self::rupiah($difference)],
        };

        return $this->row(
            'jumlah_value_nota',
            'Nominal',
            $orderValue > 0 ? self::rupiah($orderValue) : null,
            $shipmentValue > 0 ? self::rupiah($shipmentValue) : null,
            $verdict,
            $note,
        );
    }

    /**
     * Tanggal diterima menurut kurir (tanggal pengiriman) dan menurut Data Pengiriman: hanya info, kecuali barang
     * tercatat diterima sebelum dikirim (tidak mungkin, jadi tetap ditandai beda).
     */
    private function tanggalDiterima(TrackingOrder $order, CsaShipment $shipment): array
    {
        $isDelivered = filled($order->nama_penerima) || filled($order->foto_penerima);
        $row = $this->dateRow('tanggal_diterima', 'Tanggal diterima', $isDelivered ? $order->tanggal_pengiriman : null, $shipment->tanggal_diterima);

        // Tanggal diterima di Data Pengiriman bisa diisi otomatis dari surat jalan ini, jadi samanya bukan bukti
        $row['verdict'] = self::INFO;
        $row['note'] = $shipment->tracking_order_id === $order->id && $shipment->hasSjFilledValue('tanggal_diterima')
            ? 'Tanggal di Data Pengiriman diisi otomatis oleh surat jalan ini.'
            : 'Tanggal penerimaan ditampilkan sebagai informasi tambahan.';

        if ($isDelivered && $order->tanggal_pengiriman !== null && $shipment->tanggal_kirim !== null
            && $order->tanggal_pengiriman->lt($shipment->tanggal_kirim->copy()->startOfDay())) {
            $row['verdict'] = self::DIFFERENT;
            $row['note'] = 'Diterima sebelum tanggal kirim ('.$shipment->tanggal_kirim->format('d/m/Y').')';
        }

        return $row;
    }

    private function dateRow(string $field, string $label, ?CarbonInterface $orderDate, ?CarbonInterface $shipmentDate): array
    {
        $verdict = match (true) {
            $orderDate === null || $shipmentDate === null => self::MISSING,
            $orderDate->isSameDay($shipmentDate) => self::SAME,
            default => self::DIFFERENT,
        };

        return $this->row($field, $label, $orderDate?->format('d/m/Y'), $shipmentDate?->format('d/m/Y'), $verdict);
    }

    /**
     * @return array{field: string, label: string, surat_jalan: ?string, data_pengiriman: ?string, verdict: string, note: ?string}
     */
    private function row(string $field, string $label, ?string $suratJalan, ?string $dataPengiriman, string $verdict, ?string $note = null): array
    {
        return [
            'field' => $field,
            'label' => $label,
            'surat_jalan' => filled($suratJalan) ? $suratJalan : null,
            'data_pengiriman' => filled($dataPengiriman) ? $dataPengiriman : null,
            'verdict' => $verdict,
            'note' => $note,
        ];
    }

    private static function rupiah(float $value): string
    {
        return 'Rp '.number_format($value, 0, ',', '.');
    }
}
