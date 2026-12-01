<?php

namespace App\Services;

use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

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
     * Penjelasan bila No SJ dipakai oleh lebih dari satu badan usaha di Data Pengiriman.
     *
     * @param  Collection<int, CsaShipment>|null  $sameNoSjShipments
     */
    public static function sharedIssuerExplanation(?string $noSj, ?User $user = null, ?Collection $sameNoSjShipments = null): ?string
    {
        if (blank($noSj)) {
            return null;
        }

        $rows = $sameNoSjShipments ?? CsaShipment::query()
            ->ledger()
            ->where('no_sj', $noSj)
            ->with('badanUsaha:id,kode,nama')
            ->get(['id', 'no_sj', 'badan_usaha', 'badan_usaha_id', 'target_sheet']);

        $issuers = self::issuerNames($rows);
        if (count($issuers) < 2) {
            return null;
        }

        $branch = $user?->cabangScope();
        $hasOutsideBranch = $branch !== null && $rows->contains(fn (CsaShipment $row): bool => $row->target_sheet !== $branch);
        $branchNote = $hasOutsideBranch ? ' (termasuk cabang lain)' : '';

        return "No SJ {$noSj} dipakai di ".count($issuers)." badan usaha{$branchNote}: ".self::joinList($issuers)
            .'. Cocokkan badan usaha, dealer, dan nominal dengan foto nota sebelum menautkan atau mengubah pasangan.';
    }

    /**
     * Alasan spesifik mengapa surat jalan berstatus "Perlu dicek" di menu Surat Jalan.
     *
     * @param  Collection<int, CsaShipment>  $sameNoSjShipments
     * @return array{short: string, text: string}
     */
    public function needsCheckDetails(TrackingOrder $order, Collection $sameNoSjShipments, int $sameNoSjOrdersCount = 1, ?User $user = null): array
    {
        $issuers = self::issuerNames($sameNoSjShipments);
        $branch = $user?->cabangScope();
        $hasOutsideBranch = $branch !== null && $sameNoSjShipments->contains(fn (CsaShipment $row): bool => $row->target_sheet !== $branch);
        $knownBadanUsahaId = $order->badan_usaha_source === BadanUsaha::SOURCE_CSA_MATCH ? null : $order->badan_usaha_id;
        $orderIssuerName = $order->badanUsaha?->nama;

        if (count($issuers) >= 2) {
            $count = count($issuers);
            $branchNote = $hasOutsideBranch ? ' (termasuk cabang lain)' : '';
            $prefix = "No SJ {$order->no_sj} dipakai di {$count} badan usaha{$branchNote}: ".self::joinList($issuers).'.';

            if ($order->pair_locked_at !== null) {
                return [
                    'short' => "No SJ di {$count} badan usaha · dikunci",
                    'text' => "{$prefix} Tautan surat jalan ini pernah dilepas atau dikunci admin sehingga tidak ditautkan otomatis.",
                ];
            }

            if ($knownBadanUsahaId === null) {
                $matchingIssuers = $sameNoSjShipments
                    ->filter(fn (CsaShipment $row): bool => TrackingOrderShipmentSyncService::isFullMatch($order, $row, null))
                    ->pluck('badan_usaha_id')
                    ->filter()
                    ->unique();

                if ($matchingIssuers->count() >= 2) {
                    return [
                        'short' => "No SJ di {$count} badan usaha",
                        'text' => "{$prefix} Badan usaha surat jalan belum diketahui, sementara dealer dan nominal cocok di lebih dari satu badan usaha. Periksa kop foto nota lalu pilih pasangan yang benar.",
                    ];
                }

                if ($sameNoSjOrdersCount > 1 && $matchingIssuers->count() === 1) {
                    return [
                        'short' => "No SJ di {$count} badan usaha",
                        'text' => "{$prefix} Ada {$sameNoSjOrdersCount} surat jalan dengan nomor ini. Periksa foto nota dan bukti terima lalu tautkan pasangan yang benar.",
                    ];
                }

                return [
                    'short' => "No SJ di {$count} badan usaha",
                    'text' => "{$prefix} Badan usaha surat jalan belum diketahui dan data pembanding (dealer/nominal) belum cocok otomatis. Periksa foto nota lalu pilih pasangan yang benar.",
                ];
            }

            $sameIssuerRows = $sameNoSjShipments->where('badan_usaha_id', $knownBadanUsahaId)->values();
            if ($sameIssuerRows->isEmpty()) {
                return [
                    'short' => "No SJ di {$count} badan usaha · beda BU",
                    'text' => "{$prefix} Data Pengiriman untuk {$orderIssuerName} belum ditemukan — kemungkinan laporannya belum di-upload, atau badan usaha / No SJ surat jalan keliru.",
                ];
            }

            $detail = $this->singleIssuerReason($order, $sameIssuerRows, $sameNoSjOrdersCount, $branch);

            return [
                'short' => "No SJ di {$count} badan usaha",
                'text' => "{$prefix} {$detail['text']}",
            ];
        }

        if ($knownBadanUsahaId !== null && $sameNoSjShipments->isNotEmpty()
            && ! $sameNoSjShipments->contains(fn (CsaShipment $row): bool => $row->badan_usaha_id === $knownBadanUsahaId)) {
            if ($sameNoSjShipments->every(fn (CsaShipment $row): bool => $row->badan_usaha_id === null)) {
                return [
                    'short' => 'Badan usaha belum dikenal',
                    'text' => "No SJ {$order->no_sj} ada di Data Pengiriman, tetapi ejaan badan usahanya belum dikenal master. Tambahkan alias di master Badan Usaha atau tautkan manual setelah mengecek foto nota.",
                ];
            }

            $otherNames = $issuers !== [] ? self::joinList($issuers) : 'badan usaha lain';

            return [
                'short' => 'Beda badan usaha',
                'text' => "No SJ {$order->no_sj} di Data Pengiriman baru tercatat atas {$otherNames}, berbeda dengan badan usaha surat jalan ({$orderIssuerName}). Kemungkinan laporan {$orderIssuerName} belum di-upload, atau badan usaha / No SJ surat jalan keliru.",
            ];
        }

        if ($order->pair_locked_at !== null) {
            return [
                'short' => 'Tautan dikunci admin',
                'text' => 'Tautan surat jalan ini pernah dilepas atau dikunci admin sehingga tidak ditautkan otomatis. Tautkan secara manual atau kembalikan ke otomatis.',
            ];
        }

        return $this->singleIssuerReason($order, $sameNoSjShipments, $sameNoSjOrdersCount, $branch);
    }

    /**
     * Alasan spesifik mengapa baris Data Pengiriman perlu dicek atau diperhatikan saat mengatur pasangan SJ.
     *
     * @param  Collection<int, TrackingOrder>  $sameNoSjOrders
     * @param  Collection<int, CsaShipment>  $sameNoSjShipments
     * @return array{short: string, text: string}
     */
    public function shipmentNeedsCheckDetails(CsaShipment $shipment, Collection $sameNoSjOrders, Collection $sameNoSjShipments, ?User $user = null): array
    {
        $issuers = self::issuerNames($sameNoSjShipments);
        $branch = $user?->cabangScope();
        $hasOutsideBranch = $branch !== null && $sameNoSjShipments->contains(fn (CsaShipment $row): bool => $row->target_sheet !== $branch);
        $unpairedOrders = $sameNoSjOrders->filter(fn (TrackingOrder $order): bool => $order->linkedShipments->isEmpty())->values();

        if (count($issuers) >= 2) {
            $count = count($issuers);
            $branchNote = $hasOutsideBranch ? ' (termasuk cabang lain)' : '';
            $prefix = "No SJ {$shipment->no_sj} dipakai di {$count} badan usaha{$branchNote}: ".self::joinList($issuers).'.';

            if ($shipment->tracking_order_id !== null) {
                return [
                    'short' => "No SJ di {$count} badan usaha",
                    'text' => "{$prefix} Pastikan surat jalan yang tertaut memang milik {$shipment->badan_usaha} sebelum menyimpan perubahan.",
                ];
            }

            if ($unpairedOrders->count() > 1) {
                return [
                    'short' => "No SJ di {$count} badan usaha",
                    'text' => "{$prefix} Ada {$unpairedOrders->count()} surat jalan belum tertaut — cocokkan badan usaha, dealer, nominal, dan foto nota sebelum menautkan ke {$shipment->badan_usaha}.",
                ];
            }

            if ($unpairedOrders->count() === 1) {
                return [
                    'short' => "No SJ di {$count} badan usaha",
                    'text' => "{$prefix} Ada surat jalan belum tertaut — cocokkan badan usaha, dealer, nominal, dan foto nota untuk memastikan apakah milik {$shipment->badan_usaha} atau badan usaha lain.",
                ];
            }

            return [
                'short' => "No SJ di {$count} badan usaha",
                'text' => "{$prefix} Cocokkan badan usaha, dealer, dan nominal dengan foto nota sebelum mengubah pasangan.",
            ];
        }

        if ($unpairedOrders->isEmpty()) {
            return [
                'short' => 'Atur pasangan SJ',
                'text' => 'Cocokkan badan usaha, dealer, dan nominal dengan foto nota sebelum mengubah pasangan.',
            ];
        }

        if ($unpairedOrders->count() > 1) {
            return [
                'short' => 'Beberapa SJ bersaing',
                'text' => "Ada {$unpairedOrders->count()} surat jalan dengan No SJ {$shipment->no_sj} yang belum tertaut. Periksa foto nota dan bukti terima untuk memilih yang sesuai baris ini.",
            ];
        }

        /** @var TrackingOrder $order */
        $order = $unpairedOrders->first();
        if ($shipment->badan_usaha_id === null) {
            return [
                'short' => 'Badan usaha belum dikenal',
                'text' => "Ejaan badan usaha \"{$shipment->badan_usaha}\" belum dikenal master sehingga surat jalan No SJ {$shipment->no_sj} tidak ditautkan otomatis.",
            ];
        }

        $knownBadanUsahaId = $order->badan_usaha_source === BadanUsaha::SOURCE_CSA_MATCH ? null : $order->badan_usaha_id;
        if ($knownBadanUsahaId !== null && $knownBadanUsahaId !== $shipment->badan_usaha_id) {
            $orderBu = $order->badanUsaha?->nama ?? 'badan usaha lain';

            return [
                'short' => 'Beda badan usaha',
                'text' => "Surat jalan No SJ {$shipment->no_sj} tercatat atas {$orderBu}, berbeda dengan baris ini ({$shipment->badan_usaha}). Cek foto nota: bila memang milik {$orderBu}, biarkan baris ini tidak tertaut.",
            ];
        }

        if ($order->pair_locked_at !== null) {
            return [
                'short' => 'Tautan dikunci admin',
                'text' => "Tautan surat jalan No SJ {$shipment->no_sj} pernah dilepas atau dikunci admin sehingga tidak ditautkan otomatis. Tautkan secara manual bila memang pasangannya.",
            ];
        }

        [$short, $fieldReason] = $this->fieldMismatchReason($order, $shipment);

        return [
            'short' => $short,
            'text' => "Ada surat jalan No SJ {$shipment->no_sj} yang belum cocok otomatis ({$fieldReason}). Cocokkan dengan foto nota sebelum menautkan.",
        ];
    }

    /**
     * @param  Collection<int, CsaShipment>  $rows
     * @return array{short: string, text: string}
     */
    private function singleIssuerReason(TrackingOrder $order, Collection $rows, int $sameNoSjOrdersCount, ?string $branch): array
    {
        $knownBadanUsahaId = $order->badan_usaha_source === BadanUsaha::SOURCE_CSA_MATCH ? null : $order->badan_usaha_id;

        if ($rows->isEmpty()) {
            return [
                'short' => 'Perlu dicek',
                'text' => TrackingOrder::MATCH_DESCRIPTIONS[TrackingOrder::MATCH_NEEDS_CHECK],
            ];
        }

        if ($rows->every(fn (CsaShipment $row): bool => $row->tracking_order_id !== null && $row->tracking_order_id !== $order->id)) {
            return [
                'short' => 'Sudah tertaut ke SJ lain',
                'text' => "Data Pengiriman No SJ {$order->no_sj} sudah tertaut ke surat jalan lain. Periksa apakah ini pengiriman dari badan usaha lain yang laporannya belum masuk, atau tautan lama yang perlu dipindahkan.",
            ];
        }

        $fullMatches = $rows->filter(fn (CsaShipment $row): bool => TrackingOrderShipmentSyncService::isFullMatch($order, $row, $knownBadanUsahaId))->values();
        if ($fullMatches->isNotEmpty()) {
            if ($fullMatches->contains(fn (CsaShipment $row): bool => $row->tracking_order_id !== null && $row->tracking_order_id !== $order->id)) {
                return [
                    'short' => 'Sudah tertaut ke SJ lain',
                    'text' => "Data Pengiriman No SJ {$order->no_sj} sudah tertaut ke surat jalan lain. Periksa bukti terima dan foto nota bila tautan perlu dipindahkan.",
                ];
            }

            if ($sameNoSjOrdersCount > 1) {
                return [
                    'short' => 'Beberapa SJ bersaing',
                    'text' => "Ada {$sameNoSjOrdersCount} surat jalan dengan No SJ {$order->no_sj} yang memperebutkan Data Pengiriman yang sama. Periksa foto nota dan bukti terima untuk memilih yang benar.",
                ];
            }

            return [
                'short' => 'Lebih dari 1 baris cocok',
                'text' => "Ada lebih dari satu baris Data Pengiriman mandiri dengan No SJ {$order->no_sj} dan kunci yang sama. Periksa lalu tautkan baris yang sesuai.",
            ];
        }

        if ($rows->every(fn (CsaShipment $row): bool => $row->badan_usaha_id === null)) {
            return [
                'short' => 'Badan usaha belum dikenal',
                'text' => "Ejaan badan usaha pada Data Pengiriman No SJ {$order->no_sj} belum dikenal master. Tambahkan alias di master Badan Usaha atau tautkan manual.",
            ];
        }

        $visibleRows = $branch !== null ? $rows->where('target_sheet', $branch)->values() : $rows;
        if ($visibleRows->isEmpty()) {
            return [
                'short' => 'Data di cabang lain',
                'text' => "Data Pengiriman No SJ {$order->no_sj} berada di cabang lain atau data pembandingnya belum cocok otomatis.",
            ];
        }

        // Ambil calon terdekat (paling sedikit selisih kolom kunci) agar penjelasan paling tepat sasaran
        $best = $visibleRows->sortBy(function (CsaShipment $row) use ($order): int {
            $keys = array_filter($this->compare($order, $row), fn (array $item): bool => in_array($item['field'], ['nama_dealer', 'jumlah_value_nota'], true));

            return count(array_filter($keys, fn (array $item): bool => $item['verdict'] === self::DIFFERENT)) * 10
                + count(array_filter($keys, fn (array $item): bool => $item['verdict'] === self::MISSING));
        })->first();

        [$short, $fieldReason] = $this->fieldMismatchReason($order, $best);

        return [
            'short' => $short,
            'text' => "No SJ {$order->no_sj} ditemukan di Data Pengiriman, tetapi tidak cocok otomatis ({$fieldReason}). Periksa foto nota lalu tautkan atau perbaiki No SJ.",
        ];
    }

    /**
     * @return array{0: string, 1: string} [label ringkas, penjelasan selisih]
     */
    private function fieldMismatchReason(TrackingOrder $order, CsaShipment $shipment): array
    {
        $rows = collect($this->compare($order, $shipment))->keyBy('field');
        $diff = [];
        $missing = [];

        foreach (['nama_dealer' => 'Dealer', 'jumlah_value_nota' => 'Nominal'] as $field => $label) {
            $verdict = $rows[$field]['verdict'] ?? null;
            if ($verdict === self::DIFFERENT) {
                $diff[] = $label;
            } elseif ($verdict === self::MISSING) {
                $missing[] = $label;
            }
        }

        if ($diff !== [] && $missing !== []) {
            return [
                implode(' & ', $diff).' berbeda',
                implode(' & ', $diff).' berbeda, '.implode(' & ', $missing).' belum diisi',
            ];
        }

        if ($diff !== []) {
            $joined = implode(' & ', $diff);

            return ["{$joined} berbeda", "{$joined} berbeda"];
        }

        if ($missing !== []) {
            $joined = implode(' & ', $missing);

            return ["{$joined} belum diisi", "{$joined} belum diisi"];
        }

        return ['Perlu dicek', 'data pembanding perlu dikonfirmasi'];
    }

    /**
     * Daftar nama badan usaha unik yang tercatat di Data Pengiriman untuk No SJ yang sama.
     *
     * @param  Collection<int, CsaShipment>  $rows
     * @return list<string>
     */
    private static function issuerNames(Collection $rows): array
    {
        $resolver = app(BadanUsahaResolver::class);
        $names = [];

        foreach ($rows as $row) {
            $key = $row->badan_usaha_id !== null
                ? '#'.$row->badan_usaha_id
                : BadanUsahaResolver::compact($row->badan_usaha);

            if ($key === '') {
                continue;
            }

            $names[$key] ??= $row->badanUsaha?->nama
                ?? ($resolver->canonicalName($row->badan_usaha) ?: trim((string) $row->badan_usaha));
        }

        $unique = array_values(array_unique(array_filter($names)));
        sort($unique);

        return $unique;
    }

    /**
     * @param  list<string>  $items
     */
    private static function joinList(array $items): string
    {
        $count = count($items);
        if ($count <= 1) {
            return $items[0] ?? '';
        }

        if ($count === 2) {
            return "{$items[0]} dan {$items[1]}";
        }

        $last = array_pop($items);

        return implode(', ', $items).', dan '.$last;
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
