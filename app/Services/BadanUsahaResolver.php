<?php

namespace App\Services;

use App\Models\BadanUsaha;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;

/**
 * Menerjemahkan teks badan usaha yang ditulis bebas ("PT Media Selular Indonesia", "CV . TOP",
 * "PT. MEDIA SELULLER INDONESIA") ke master Badan Usaha lewat potongan ejaan (alias) di master.
 */
#[Scoped]
class BadanUsahaResolver
{
    /** Isi kolom yang bukan nama badan usaha (judul kolom terbawa, baris kosong). */
    private const IGNORED = ['BADAN USAHA', 'TIDAK ADA PENGIRIMAN', '-'];

    /** @var Collection<int, BadanUsaha>|null */
    private ?Collection $all = null;

    /** @var array<string, ?BadanUsaha> */
    private array $memo = [];

    public function resolve(?string $raw): ?BadanUsaha
    {
        $compact = self::compact($raw);

        if ($compact === '' || in_array($compact, self::IGNORED, true)) {
            return null;
        }

        if (array_key_exists($compact, $this->memo)) {
            return $this->memo[$compact];
        }

        $squashed = str_replace(' ', '', $compact);
        $best = null;
        $bestLength = 0;

        foreach ($this->all() as $badanUsaha) {
            $candidates = [self::compact($badanUsaha->nama), self::compact($badanUsaha->kode), ...array_map(self::compact(...), $badanUsaha->aliases ?? [])];

            foreach (array_filter($candidates) as $alias) {
                $isMatch = $alias === $compact
                    || (mb_strlen($alias) >= 5 && (str_contains($compact, $alias) || str_contains($squashed, str_replace(' ', '', $alias))));

                // Potongan ejaan terpanjang menang, supaya "COMPLETE SOLUSI NUSANTARA" tidak terbaca "COMPLETE SELULAR"
                if ($isMatch && mb_strlen($alias) > $bestLength) {
                    $best = $badanUsaha;
                    $bestLength = mb_strlen($alias);
                }
            }
        }

        return $this->memo[$compact] = $best;
    }

    public function resolveId(?string $raw): ?int
    {
        return $this->resolve($raw)?->id;
    }

    /**
     * Nama baku untuk ditampilkan; teks yang tidak dikenal dikembalikan apa adanya (huruf besar).
     */
    public function canonicalName(?string $raw): string
    {
        $compact = self::compact($raw);

        if ($compact === '' || in_array($compact, self::IGNORED, true)) {
            return '';
        }

        return $this->resolve($raw)?->nama
            ?? mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', str_replace('"&"', '', (string) $raw))));
    }

    /**
     * @return Collection<int, BadanUsaha>
     */
    public function all(): Collection
    {
        return $this->all ??= BadanUsaha::query()->orderBy('nama')->get();
    }

    public function flush(): void
    {
        $this->all = null;
        $this->memo = [];
    }

    /**
     * "PT.MEDIA  selular, Indonesia" menjadi "PT MEDIA SELULAR INDONESIA".
     */
    public static function compact(?string $raw): string
    {
        $upper = mb_strtoupper(str_replace('"&"', '', (string) $raw));

        return trim((string) preg_replace('/\s+/', ' ', str_replace(['.', ','], ' ', $upper)));
    }
}
