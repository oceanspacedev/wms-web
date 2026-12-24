<?php

namespace App\Services;

use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Services\NotaOcr\NotaExtraction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Membandingkan isian kurir dengan bacaan foto nota, kolom demi kolom, lalu memutuskan nasib tiap kolom yang
 * berbeda: isi foto dipakai (APPLY), isian kurir dipertahankan (KEEP), atau perlu dicek admin (REVIEW).
 * Kelas ini hanya memutuskan. Membaca foto, menyimpan riwayat, dan mengubah surat jalan dikerjakan
 * TrackingOrderNotaVerificationService.
 */
class TrackingOrderNotaComparator
{
    /**
     * Kolom surat jalan yang bisa diperbaiki dari foto nota.
     *
     * @var array<string, string>
     */
    private const FIELD_LABELS = [
        'badan_usaha_id' => 'Badan Usaha',
        'no_sj' => 'Nomor Surat Jalan',
        'tanggal_nota' => 'Tanggal Nota',
        'nama_dealer' => 'Nama Dealer',
        'alamat_dealer' => 'Alamat Dealer',
        'jumlah_value_nota' => 'Jumlah Value Nota',
    ];

    /** Kolom angka/kode: bacaan "medium" baru dipakai kalau didukung data pengiriman. */
    private const STRICT_FIELDS = ['no_sj', 'tanggal_nota', 'jumlah_value_nota'];

    private const REASON_SAME = 'Sudah sama dengan foto';

    private const REASON_KEPT = 'Angka di foto kurang jelas; isian kurir termasuk bacaan yang mungkin, jadi dipertahankan';

    private const REASON_KEPT_PATTERN = 'Angka di foto kabur; nomor isian kurir sesuai pola bulan SJ (YYMM) dan hampir sama dengan foto, jadi dipertahankan';

    private const REASON_KEPT_SHIPMENT = 'Foto kurang jelas; isian kurir sama dengan data pengiriman, jadi dipertahankan';

    private const REASON_KEPT_DATE = 'Tanggal di foto kabur; isian kurir sesuai tanggal pengiriman, jadi dipertahankan';

    private const REASON_PERSON_CORRECTED = 'Sudah diperbaiki orang (lihat Riwayat Perubahan) dan beda dengan foto; tidak ditimpa AI, perlu dicek';

    /** Hasil keputusan per kolom: isi foto dipakai. */
    public const APPLY = 'apply';

    /** Isian kurir dipertahankan dan dianggap beres. */
    public const KEEP = 'keep';

    /** Beda dengan foto tapi tidak cukup yakin: tidak diubah, perlu dicek admin. */
    public const REVIEW = 'review';

    /** Tanggal nota paling lama sekian hari sebelum tanggal kirim (97% data lama). */
    private const MAX_NOTA_AGE_DAYS = 31;

    /** Digit No SJ yang boleh beda dengan bacaan foto yang kabur agar isian kurir tetap dipercaya. */
    private const MAX_BLURRED_DIGITS = 2;

    public function __construct(
        private BadanUsahaResolver $badanUsahaResolver,
        private DealerMatcher $dealerMatcher,
    ) {}

    /**
     * Bandingkan isian kurir dengan bacaan foto, kolom demi kolom. Tiap kolom yang terbaca menghasilkan satu
     * keputusan (APPLY, KEEP, atau REVIEW) beserta catatan perubahannya untuk riwayat.
     *
     * @param  list<string>  $personCorrected  kolom yang sudah diperbaiki orang: tidak pernah APPLY, paling jauh REVIEW
     * @return array<string, array{outcome: string, change: array{field: string, label: string, old: mixed, new: mixed, old_display: string, new_display: string, read: ?string, confidence: string, applied: bool, reason: string}}>
     */
    public function compare(TrackingOrder $order, NotaExtraction $extraction, array $personCorrected = []): array
    {
        $shipments = $this->shipmentsFor($order, $extraction);
        // Pasangan di Data Pengiriman dicari dengan No SJ & badan usaha yang berlaku setelah perbaikan kolom itu
        $pairKey = ['no_sj' => (string) $order->no_sj, 'badan_usaha_id' => $order->badan_usaha_id];
        $outcomes = [];

        foreach ($this->readValues($extraction) as $field => [$read, $value, $confidence]) {
            if ($value === null) {
                continue;
            }

            $current = $this->currentValue($order, $field);
            $eligible = $pairKey['badan_usaha_id'] === null ? $shipments : $shipments->where('badan_usaha_id', $pairKey['badan_usaha_id']);
            $pair = $this->pairRows($eligible, $pairKey)->filter(fn (object $row): bool => DealerMatcher::isSameDealer($order->nama_dealer, $row->tujuan_dealer)
                || DealerMatcher::isSameDealer($extraction->value('nama_dealer'), $row->tujuan_dealer));

            [$outcome, $reason, $value] = $this->sameValue($field, $current, $value)
                ? [self::KEEP, self::REASON_SAME, $value]
                : $this->decide($order, $field, $current, $value, $confidence, $extraction, $eligible, $pair);

            if ($outcome === self::APPLY && in_array($field, $personCorrected, true)) {
                [$outcome, $reason] = [self::REVIEW, self::REASON_PERSON_CORRECTED];
            }

            $outcomes[$field] = [
                'outcome' => $outcome,
                'change' => $this->change($field, $current, $value, $read, $confidence, $outcome === self::APPLY, $reason, $this->shipmentDisplay($field, $pair)),
            ];

            if ($outcome === self::APPLY && array_key_exists($field, $pairKey)) {
                $pairKey[$field] = $value;
            }
        }

        return $outcomes;
    }

    /**
     * Kolom yang beda dengan foto. Urutannya: (1) Data Pengiriman pasangannya sebagai saksi ketiga untuk tanggal
     * dan nominal, (2) aturan khusus kolomnya (No SJ, tanggal nota, nominal), (3) aturan umum berdasarkan
     * keyakinan bacaan.
     *
     * @param  Collection<int, object{total_nominal_sj: mixed, tanggal_order: ?string}>  $pair  baris Data Pengiriman pasangan surat jalan ini
     * @param  Collection<int, object{no_sj: string, badan_usaha: ?string, tujuan_dealer: ?string, total_nominal_sj: mixed, tanggal_order: ?string}>  $shipments
     * @return array{0: string, 1: string, 2: mixed} [APPLY|KEEP|REVIEW, alasan, nilai yang dipakai]
     */
    private function decide(TrackingOrder $order, string $field, mixed $current, mixed $value, string $confidence, NotaExtraction $extraction, Collection $shipments, Collection $pair): array
    {
        $special = match ($field) {
            'no_sj' => $this->decideNoSj($order, (string) $current, (string) $value, $confidence, $extraction, $shipments),
            'tanggal_nota' => $this->decideByShipment($field, $current, $value, $confidence, $pair)
                ?? $this->decideTanggalNota($order, $current, $value, $confidence, $pair),
            'jumlah_value_nota' => $this->decideByShipment($field, $current, $value, $confidence, $pair)
                ?? $this->decideJumlahValue($current, $value, $confidence),
            default => null,
        };

        return $special ?? $this->decideByConfidence($field, $value, $confidence, $pair);
    }

    /**
     * Tiga saksi (isian kurir, bacaan foto, Data Pengiriman): dua yang cocok menang. Foto yang terbaca jelas tapi
     * kalah suara tidak ditimpa diam-diam, melainkan ditandai perlu dicek.
     *
     * @param  Collection<int, object{total_nominal_sj: mixed, tanggal_order: ?string}>  $pair
     * @return array{0: string, 1: string, 2: mixed}|null
     */
    private function decideByShipment(string $field, mixed $current, mixed $value, string $confidence, Collection $pair): ?array
    {
        if ($this->isCorroborated($field, $value, $pair)) {
            if ($this->isCorroborated($field, $current, $pair)) {
                return [self::REVIEW, 'Data pengiriman mendukung kedua nilai. Periksa foto nota.', $value];
            }

            return [self::APPLY, 'Bacaan foto dikonfirmasi data pengiriman', $value];
        }

        if (! $this->isCorroborated($field, $current, $pair)) {
            return null;
        }

        return $confidence === NotaExtraction::CONFIDENCE_HIGH
            ? [self::REVIEW, 'Foto terbaca jelas, tapi isian kurir sama dengan data pengiriman: perlu dicek manual', $value]
            : [self::KEEP, self::REASON_KEPT_SHIPMENT, $value];
    }

    /**
     * Baris Data Pengiriman pasangan surat jalan: No SJ sama dan lolos aturan TrackingOrder::isPairOf().
     *
     * @param  Collection<int, object{no_sj: string, badan_usaha_id: mixed}>  $shipments
     * @param  array{no_sj: string, badan_usaha_id: ?int}  $key
     * @return Collection<int, object{no_sj: string, badan_usaha_id: mixed, total_nominal_sj: mixed, tanggal_order: ?string}>
     */
    private function pairRows(Collection $shipments, array $key): Collection
    {
        $noSj = self::withoutSjPrefix($key['no_sj']);

        return $shipments
            ->filter(fn (object $row): bool => self::withoutSjPrefix((string) $row->no_sj) === $noSj
                && TrackingOrder::isPairOf($key['badan_usaha_id'] === null ? null : (int) $key['badan_usaha_id'], $row->badan_usaha_id))
            ->values();
    }

    /**
     * Nilai kolom ini menurut Data Pengiriman pasangannya, untuk ditampilkan di detail riwayat.
     *
     * @param  Collection<int, object{total_nominal_sj: mixed, tanggal_order: ?string}>  $pair
     */
    private function shipmentDisplay(string $field, Collection $pair): ?string
    {
        $values = match ($field) {
            'jumlah_value_nota' => $pair->pluck('total_nominal_sj')->map(fn ($total): float => (float) $total)->filter(fn (float $total): bool => $total > 0),
            'tanggal_nota' => $pair->pluck('tanggal_order')->filter()->map(fn ($date): string => substr((string) $date, 0, 10)),
            default => collect(),
        };

        return $values->isEmpty() ? null : $values->unique()->map(fn ($value): string => $this->display($field, $value))->implode(' / ');
    }

    /**
     * Nomor 10 digit sudah dirapikan model saat disimpan (TrackingOrder::normalizeNoSj), jadi aturan "format
     * dirapikan" di sini hanya kena untuk nomor berformat lain.
     *
     * @param  Collection<int, object{no_sj: string, tujuan_dealer: ?string, total_nominal_sj: mixed}>  $shipments
     * @return array{0: string, 1: string, 2: mixed}|null
     */
    private function decideNoSj(TrackingOrder $order, string $current, string $value, string $confidence, NotaExtraction $extraction, Collection $shipments): ?array
    {
        $currentDigits = self::withoutSjPrefix($current);
        $readDigits = self::withoutSjPrefix($value);

        // "SJ-20262810-01" diketik untuk "20262810-01": angkanya sama, hanya format yang dirapikan
        if ($currentDigits !== '' && $currentDigits === $readDigits) {
            return [self::APPLY, 'Format nomor dirapikan sesuai nota', $value];
        }

        if ($confidence === NotaExtraction::CONFIDENCE_HIGH) {
            return null;
        }

        $readings = array_map(self::withoutSjPrefix(...), [$value, ...$extraction->noSjAlternatives]);
        $isFormatted = $currentDigits !== $current;

        // Angka kabur dan isian kurir termasuk salah satu bacaan yang mungkin: angka kurir dipertahankan,
        // hanya awalan yang tidak tercetak di nota ("SJ-") yang dibuang
        if ($currentDigits !== '' && in_array($currentDigits, $readings, true)) {
            return $isFormatted
                ? [self::APPLY, 'Angka di foto kurang jelas; angka isian kurir dipertahankan, formatnya dirapikan sesuai nota', $currentDigits]
                : [self::KEEP, self::REASON_KEPT, $value];
        }

        // Nomor SJ 10 digit diawali tahun+bulan nota (2611... = Nov 2026). Isian kurir yang polanya cocok
        // dan hanya beda 1-2 digit dari bacaan foto yang kabur lebih bisa dipercaya daripada foto
        if ($this->hasExpectedSjPrefix($order, $currentDigits) && $this->closestDistance($currentDigits, $readings) <= self::MAX_BLURRED_DIGITS) {
            return $isFormatted
                ? [self::APPLY, self::REASON_KEPT_PATTERN.'; formatnya dirapikan sesuai nota', $currentDigits]
                : [self::KEEP, self::REASON_KEPT_PATTERN, $value];
        }

        // "SJ -26110060107" (satu digit dobel): isian kurir tidak berpola nomor SJ, bacaan foto berpola dan
        // hanya beda satu ketikan, jadi bacaan foto yang dipakai
        if (! $this->hasExpectedSjPrefix($order, $currentDigits) && $this->hasExpectedSjPrefix($order, $readDigits) && levenshtein($currentDigits, $readDigits) <= 1) {
            return [self::APPLY, 'Isian kurir salah ketik (tidak sesuai pola nomor SJ); bacaan foto sesuai pola bulan SJ (YYMM)', $readDigits];
        }

        // Salah satu bacaan yang mungkin ada di data pengiriman, dan barisnya memang surat jalan ini. No SJ berurutan
        // rapat, jadi hampir semua salah baca satu digit "ada" di data pengiriman: nomornya ada saja bukan bukti
        $known = $shipments->filter(fn (object $row): bool => in_array(self::withoutSjPrefix((string) $row->no_sj), $readings, true)
            && $this->rowMatchesNota($order, $extraction, $row))
            ->unique(fn (object $row): string => $row->badan_usaha_id.'|'.$row->no_sj);

        return $known->count() === 1 ? [self::APPLY, 'Bacaan foto dikonfirmasi data pengiriman', (string) $known->first()->no_sj] : null;
    }

    /**
     * Verifikasi nomor yang kabur memakai dealer dan nominal dari satu sumber yang sama.
     */
    private function rowMatchesNota(TrackingOrder $order, NotaExtraction $extraction, CsaShipment $row): bool
    {
        return $this->dealerMatcher->isSameDelivery($order->nama_dealer, $order->jumlah_value_nota, $row)
            || $this->dealerMatcher->isSameDelivery($extraction->value('nama_dealer'), self::normalizeAmount($extraction->value('total_nominal')), $row);
    }

    /**
     * Tanggal yang kabur dinilai dari kewajarannya terhadap tanggal kirim.
     *
     * @param  Collection<int, object{tanggal_order: ?string}>  $shipments
     * @return array{0: string, 1: string, 2: mixed}|null
     */
    private function decideTanggalNota(TrackingOrder $order, mixed $current, mixed $value, string $confidence, Collection $shipments): ?array
    {
        if ($confidence === NotaExtraction::CONFIDENCE_HIGH) {
            return null;
        }

        $currentFits = $this->fitsDeliveryDate($order, $current);
        $readFits = $this->fitsDeliveryDate($order, $value);

        // Bacaan foto yang kabur tidak wajar, isian kurir wajar terhadap tanggal kirim: isian kurir dipertahankan
        if ($currentFits && ! $readFits) {
            return [self::KEEP, self::REASON_KEPT_DATE, $value];
        }

        // "30/11/2025" diketik untuk nota yang dikirim 30/11/2026: bacaan foto yang masuk akal terhadap tanggal kirim dipakai
        if ($confidence === NotaExtraction::CONFIDENCE_MEDIUM && $readFits && ! $currentFits && ! $this->isCorroborated('tanggal_nota', $value, $shipments)) {
            return [self::APPLY, 'Tanggal di foto agak kabur, tapi sesuai tanggal pengiriman (isian kurir tidak)', $value];
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string, 2: mixed}|null
     */
    private function decideJumlahValue(mixed $current, mixed $value, string $confidence): ?array
    {
        // Rp 89.720 diketik untuk nota Rp 89.720.000: kurir menulis dalam ribuan
        if ($confidence !== NotaExtraction::CONFIDENCE_LOW && (float) $current > 0 && abs((float) $current * 1000 - (float) $value) < 1) {
            return [self::APPLY, 'Isian kurir kurang tiga angka nol (ditulis dalam ribuan)', $value];
        }

        return null;
    }

    /**
     * Aturan umum: bacaan jelas dipakai; bacaan agak kabur dipakai untuk teks, sedangkan angka/kode (STRICT_FIELDS)
     * harus didukung data pengiriman; selebihnya perlu dicek admin.
     *
     * @param  Collection<int, object{total_nominal_sj: mixed, tanggal_order: ?string}>  $shipments
     * @return array{0: string, 1: string, 2: mixed}
     */
    private function decideByConfidence(string $field, mixed $value, string $confidence, Collection $shipments): array
    {
        if ($confidence === NotaExtraction::CONFIDENCE_HIGH) {
            return [self::APPLY, 'Terbaca jelas di foto nota', $value];
        }

        if ($confidence === NotaExtraction::CONFIDENCE_MEDIUM && ! in_array($field, self::STRICT_FIELDS, true)) {
            return [self::APPLY, 'Terbaca di foto nota', $value];
        }

        if ($confidence === NotaExtraction::CONFIDENCE_MEDIUM && $this->isCorroborated($field, $value, $shipments)) {
            return [self::APPLY, 'Bacaan foto dikonfirmasi data pengiriman', $value];
        }

        return [self::REVIEW, 'Beda dengan foto tapi tulisan kurang jelas: perlu dicek manual', $value];
    }

    /**
     * Nilai dari foto yang sudah dinormalkan, per kolom surat jalan.
     *
     * @return array<string, array{0: ?string, 1: mixed, 2: string}> [teks terbaca, nilai normal, keyakinan]
     */
    private function readValues(NotaExtraction $extraction): array
    {
        $alamat = self::squishUpper($extraction->value('alamat_dealer'));
        $kota = self::squishUpper($extraction->value('kota_dealer'));
        if ($alamat !== null && $kota !== null && ! str_contains($alamat, $kota)) {
            $alamat .= ', '.$kota;
        }

        return [
            'badan_usaha_id' => [$extraction->value('badan_usaha'), $this->badanUsahaResolver->resolveId($extraction->value('badan_usaha')), $extraction->confidence('badan_usaha')],
            'no_sj' => [$extraction->value('no_sj'), self::readNoSj($extraction->value('no_sj')), $extraction->confidence('no_sj')],
            'tanggal_nota' => [$extraction->value('tanggal_nota'), self::normalizeDate($extraction->value('tanggal_nota')), $extraction->confidence('tanggal_nota')],
            'nama_dealer' => [$extraction->value('nama_dealer'), self::squishUpper($extraction->value('nama_dealer')), $extraction->confidence('nama_dealer')],
            'alamat_dealer' => [$extraction->value('alamat_dealer'), $alamat, $extraction->confidence('alamat_dealer')],
            'jumlah_value_nota' => [$extraction->value('total_nominal'), self::normalizeAmount($extraction->value('total_nominal')), $extraction->confidence('total_nominal')],
        ];
    }

    /**
     * Baris data pengiriman untuk semua kemungkinan No SJ (isian kurir + bacaan foto + alternatifnya).
     *
     * @return Collection<int, object{no_sj: string, badan_usaha: ?string, tujuan_dealer: ?string, total_nominal_sj: mixed, tanggal_order: ?string}>
     */
    private function shipmentsFor(TrackingOrder $order, NotaExtraction $extraction): Collection
    {
        $candidates = collect([$order->no_sj, $extraction->value('no_sj'), ...$extraction->noSjAlternatives])
            ->filter()
            ->flatMap(fn ($noSj): array => [trim((string) $noSj), self::withoutSjPrefix((string) $noSj)])
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($candidates === []) {
            return collect();
        }

        return CsaShipment::query()
            ->ledger()
            ->whereIn('no_sj', $candidates)
            ->get(['id', 'source', 'no_sj', 'badan_usaha', 'badan_usaha_id', 'tujuan_dealer', 'total_nominal_sj', 'tanggal_order']);
    }

    /**
     * Nominal / tanggal dari foto sama dengan data pengiriman. (No SJ dikonfirmasi di decideNoSj.)
     *
     * @param  Collection<int, object{total_nominal_sj: mixed, tanggal_order: ?string}>  $shipments
     */
    private function isCorroborated(string $field, mixed $value, Collection $shipments): bool
    {
        return match ($field) {
            'jumlah_value_nota' => (float) $value > 0 && $shipments->contains(fn (object $row): bool => abs((float) $row->total_nominal_sj - (float) $value) < 1
                || ($row->source === CsaShipment::SOURCE_CSA && abs((float) $row->total_nominal_sj * TrackingOrderShipmentSyncService::PPN_FACTOR - (float) $value) < 1)),
            'tanggal_nota' => filled($value) && $shipments->contains(fn (object $row): bool => $row->tanggal_order !== null && Str::startsWith((string) $row->tanggal_order, (string) $value)),
            default => false,
        };
    }

    /**
     * Awalan YYMM yang wajar untuk nomor SJ surat jalan ini: bulan kirim atau bulan sebelumnya.
     */
    private function hasExpectedSjPrefix(TrackingOrder $order, string $digits): bool
    {
        if (preg_match('/^\d{10}$/', $digits) !== 1) {
            return false;
        }

        $delivery = CarbonImmutable::parse($order->tanggal_pengiriman ?? $order->created_at ?? now());

        return in_array(substr($digits, 0, 4), [$delivery->format('ym'), $delivery->subMonthNoOverflow()->format('ym')], true);
    }

    /**
     * Jumlah digit beda terkecil antara nomor dan bacaan-bacaan foto yang panjangnya sama.
     *
     * @param  list<string>  $readings
     */
    private function closestDistance(string $digits, array $readings): int
    {
        $distances = array_map(
            fn (string $reading): int => count(array_diff_assoc(str_split($digits), str_split($reading))),
            array_filter($readings, fn (string $reading): bool => strlen($reading) === strlen($digits)),
        );

        return $distances === [] ? PHP_INT_MAX : min($distances);
    }

    private function fitsDeliveryDate(TrackingOrder $order, mixed $date): bool
    {
        if ($order->tanggal_pengiriman === null || blank($date)) {
            return false;
        }

        $nota = CarbonImmutable::parse((string) $date);
        $delivery = CarbonImmutable::parse($order->tanggal_pengiriman);

        return $nota->lessThanOrEqualTo($delivery) && $nota->greaterThanOrEqualTo($delivery->subDays(self::MAX_NOTA_AGE_DAYS));
    }

    /**
     * @return array{field: string, label: string, old: mixed, new: mixed, old_display: string, new_display: string, read: ?string, confidence: string, applied: bool, reason: string}
     */
    private function change(string $field, mixed $old, mixed $new, ?string $read, string $confidence, bool $applied, string $reason, ?string $shipmentDisplay = null): array
    {
        return [
            ...($shipmentDisplay !== null ? ['shipment_display' => $shipmentDisplay] : []),
            'field' => $field,
            'label' => self::FIELD_LABELS[$field],
            'old' => $old,
            'new' => $new,
            'old_display' => $this->display($field, $old),
            'new_display' => $this->display($field, $new),
            'read' => $read,
            'confidence' => $confidence,
            'applied' => $applied,
            'reason' => $reason,
        ];
    }

    /**
     * Nilai kolom surat jalan saat ini dalam bentuk yang bisa dibandingkan (tanggal Y-m-d, nominal sebagai angka).
     */
    public function currentValue(TrackingOrder $order, string $field): mixed
    {
        return match ($field) {
            'tanggal_nota' => $order->tanggal_nota?->toDateString(),
            'jumlah_value_nota' => $order->jumlah_value_nota !== null ? (float) $order->jumlah_value_nota : null,
            'badan_usaha_id' => $order->badan_usaha_id,
            default => $order->{$field},
        };
    }

    /**
     * Dua nilai satu kolom dianggap sama: nominal selisih di bawah Rp 1, teks tanpa beda huruf besar dan spasi.
     */
    public function sameValue(string $field, mixed $current, mixed $new): bool
    {
        return match ($field) {
            'jumlah_value_nota' => $current !== null && $new !== null && abs((float) $current - (float) $new) < 1,
            'nama_dealer', 'alamat_dealer' => self::squishUpper((string) $current) === self::squishUpper((string) $new),
            'badan_usaha_id' => (int) $current === (int) $new && $current !== null,
            default => (string) $current === (string) $new,
        };
    }

    /**
     * Nilai kolom seperti yang ditampilkan di riwayat perbaikan.
     */
    public function display(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return match ($field) {
            'badan_usaha_id' => BadanUsaha::query()->whereKey($value)->value('nama') ?? (string) $value,
            'jumlah_value_nota' => 'Rp '.number_format((float) $value, 0, ',', '.'),
            'tanggal_nota' => CarbonImmutable::parse((string) $value)->format('d/m/Y'),
            default => (string) $value,
        };
    }

    /**
     * Bacaan No SJ dari foto, dirapikan dengan aturan yang sama dengan isian tersimpan supaya bisa dibandingkan.
     */
    private static function readNoSj(?string $value): ?string
    {
        $clean = strtoupper((string) preg_replace('/\s+/', '', (string) $value));

        return $clean === '' ? null : TrackingOrder::normalizeNoSj($clean);
    }

    /**
     * Nomor SJ tanpa awalan "SJ" (panjang berapa pun), untuk membandingkan "SJ-2611006208", "SJ2611006208", dan "2611006208".
     */
    private static function withoutSjPrefix(string $value): string
    {
        return (string) preg_replace('/^SJ[\s\-\/.]*/i', '', strtoupper(trim($value)));
    }

    private static function normalizeDate(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', trim((string) $value));
        } catch (Throwable) {
            return null;
        }

        // Tanggal di luar akal sehat (salah baca tahun) tidak dipakai
        if ($date === null || $date->year < 2020 || $date->isAfter(now()->addDays(7))) {
            return null;
        }

        return $date->toDateString();
    }

    /**
     * Rupiah bulat dari teks nominal. Titik dan koma adalah pemisah ribuan, kecuali di ujung dengan 1-2 angka
     * ("20.244.000,00", "20244000.00"): itu desimal dan dibuang supaya nominal tidak menjadi 100 kali lipat.
     */
    private static function normalizeAmount(?string $value): ?float
    {
        $withoutDecimals = (string) preg_replace('/[.,]\d{1,2}\D*$/', '', trim((string) $value));
        $digits = (string) preg_replace('/\D+/', '', $withoutDecimals);

        return $digits === '' || (int) $digits <= 0 ? null : (float) $digits;
    }

    private static function squishUpper(?string $value): ?string
    {
        $clean = Str::upper(Str::squish((string) $value));

        return $clean === '' ? null : $clean;
    }
}
