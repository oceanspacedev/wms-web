<?php

namespace App\Services;

use App\Models\CsaShipment;
use Illuminate\Support\Str;

/**
 * Pembanding dealer dan nominal surat jalan dengan baris data pengiriman. Nama dealer kurir hampir tidak pernah sama
 * persis dengan laporan (salah ketik, singkatan, nama lain), jadi dibandingkan dengan aturan kemiripan nama; nominal
 * boleh selisih maks. 1%. Dipakai pencocokan relasi Surat Jalan ↔ Data Pengiriman dan verifikasi foto nota.
 */
class DealerMatcher
{
    /** Batas kemiripan ejaan dealer. */
    private const MIN_SCORE = 0.8;

    /**
     * Kata jenis usaha (dengan ragam ejaannya) yang tidak membedakan dealer: "CELL" saja ada di 40% nama dealer,
     * sehingga "RAFLY CELL" dan "GIBRAN CELL" terlihat mirip kalau kata ini ikut dibandingkan.
     */
    private const GENERIC_WORDS = 'CELL|CELLULAR|CELLULER|CELULAR|SELULAR|SELULER|SELLULAR|SELULLAR|PONSEL|PHONE|GADGET|STORE|SHOP|MOBILE|ACC';

    /**
     * Baris data pengiriman ini memang surat jalan dengan dealer dan nominal tersebut. Dipakai juga oleh
     * verifikasi nota untuk mengonfirmasi bacaan No SJ yang kabur: "nomornya ada" saja bukan bukti.
     */
    public function isSameDelivery(?string $dealer, mixed $nominal, CsaShipment $row): bool
    {
        return self::isSameDealer($dealer, $row->tujuan_dealer)
            && TrackingOrderShipmentSyncService::isSamePrice((float) $nominal, $row);
    }

    /**
     * Nama dealer kurir dan nama dealer laporan menunjuk dealer yang sama (ejaan, singkatan, nama lain boleh beda).
     */
    public static function isSameDealer(?string $a, ?string $b): bool
    {
        return self::dealerSimilarity($a, $b) >= self::MIN_SCORE;
    }

    /**
     * Ejaannya mirip (tanpa melihat alias dealer): dasar pencatatan dan pencocokan alias.
     */
    public static function isSameSpelling(?string $a, ?string $b): bool
    {
        return self::spellingSimilarity($a, $b) >= self::MIN_SCORE;
    }

    /**
     * Nama ini menunjuk dealer tertentu, bukan hanya kata umum seperti "TOKO" atau "CELL".
     */
    public static function isDistinctive(?string $name): bool
    {
        return self::nameVariants($name) !== [];
    }

    /**
     * Nominal nota sama dengan nominal laporan (selisih maks. 1%); nominal kosong tidak pernah dianggap sama.
     */
    public static function isSameNominal(float $a, float $b): bool
    {
        return $a > 0 && $b > 0 && abs($a - $b) <= $b * 0.01;
    }

    /**
     * Kemiripan kedua dealer (0..1): 1 bila terdaftar sebagai alias dealer, selain itu kemiripan ejaannya.
     */
    private static function dealerSimilarity(?string $a, ?string $b): float
    {
        $spelling = self::spellingSimilarity($a, $b);

        return $spelling < self::MIN_SCORE && app(DealerAliasRegistry::class)->matches($a, $b) ? 1.0 : $spelling;
    }

    /**
     * Kemiripan ejaan terbaik di antara nama-nama kedua dealer (0..1).
     */
    private static function spellingSimilarity(?string $a, ?string $b): float
    {
        // "PT. JAYAPHONE" dan "PT JAYA PHONE", "AKPONSEL" dan "AK PONSEL": hanya beda spasi
        $compact = self::compactName($a);
        if (mb_strlen($compact) >= 3 && $compact === self::compactName($b) && self::isDistinctive($a) && self::isDistinctive($b)) {
            return 1.0;
        }

        $best = 0.0;

        foreach (self::nameVariants($a) as $left) {
            foreach (self::nameVariants($b) as $right) {
                $best = max($best, self::nameSimilarity($left, $right));
            }
        }

        return $best;
    }

    /**
     * Nama utuh dan tiap nama lain yang ditulis di belakang "/", " - ", atau dalam kurung, karena laporan sering
     * menulis dua nama sekaligus: "PT ARTHA MULIA ENERGI/AK PHONE", "PURI CITY CELL / LISNAWATI",
     * "KOP SIMPAN PINJAM SINAR MERAK (KOSPIN SMS)". Kurir biasanya hanya menulis salah satunya.
     *
     * @return list<string>
     */
    private static function nameVariants(?string $name): array
    {
        $parts = preg_split('/\s-\s|[\/()]/', (string) $name) ?: [];

        return array_values(array_unique(array_filter(array_map(self::distinctiveName(...), [(string) $name, ...$parts]))));
    }

    private static function nameSimilarity(string $left, string $right): float
    {
        // "TUPAREV" untuk "TUPAREV CIREBON": kurir menulis nama pokoknya saja. Hanya awalan per kata yang dihitung,
        // supaya "JAYA" tidak cocok ke "SUMBER JAYA ABADI" dan "KING" tidak cocok ke "KINGCOM"
        [$short, $long] = mb_strlen($left) <= mb_strlen($right) ? [$left, $right] : [$right, $left];
        if (mb_strlen($short) >= 2 && str_starts_with($long.' ', $short.' ')) {
            return 1.0;
        }

        similar_text($left, $right, $percent);

        return $percent / 100;
    }

    /**
     * Nama dealer tanpa tanda baca, bentuk badan usaha, dan spasi. Kata jenis usaha tetap ikut karena ditulis
     * menempel ("AKPONSEL"), jadi hanya dipakai untuk menyamakan nama yang beda spasi saja.
     */
    private static function compactName(?string $name): string
    {
        $words = (string) preg_replace('/[^A-Z0-9 ]+/', ' ', mb_strtoupper((string) $name));

        return str_replace(' ', '', (string) preg_replace('/\b(PT|CV|TOKO|TK|UD)\b/', ' ', $words));
    }

    /**
     * Nama dealer tanpa tanda baca, bentuk badan usaha (PT/CV/TOKO), dan kata jenis usaha. Kosong bila yang
     * tersisa hanya kata jenis usaha ("TOKO PONSEL"): nama seperti itu tidak bisa membuktikan dealer mana pun.
     */
    private static function distinctiveName(?string $name): string
    {
        $upper = mb_strtoupper((string) $name);
        $withoutPunctuation = (string) preg_replace('/[^A-Z0-9 ]+/', ' ', $upper);
        $withoutEntity = (string) preg_replace('/\b(PT|CV|TOKO|TK|UD)\b/', ' ', $withoutPunctuation);

        return Str::squish((string) preg_replace('/\b('.self::GENERIC_WORDS.')\b/', ' ', $withoutEntity));
    }
}
