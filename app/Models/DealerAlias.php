<?php

namespace App\Models;

use App\Services\DealerAliasRegistry;
use App\Services\DealerMatcher;
use App\Services\TrackingOrderShipmentSyncService;
use Database\Factories\DealerAliasFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Nama dealer di nota kurir ↔ nama dealer di laporan yang menunjuk dealer yang sama walau namanya lain sama sekali
 * ("CV MITRA MANDIRI SUKSES" ↔ "SMART CELL"). Hanya menggantikan syarat nama dealer saat mencocokkan surat jalan;
 * No SJ, badan usaha, dan harga tetap wajib cocok. Sisi laporan dicocokkan persis, sisi kurir boleh beda ejaan.
 */
class DealerAlias extends Model
{
    /** @use HasFactory<DealerAliasFactory> */
    use HasFactory;

    public const SOURCE_LINK = 'link';

    public const SOURCE_SUGGESTION = 'suggestion';

    public const SOURCE_MANUAL = 'manual';

    /**
     * @var array<string, string>
     */
    public const SOURCE_LABELS = [
        self::SOURCE_LINK => 'Tautan admin',
        self::SOURCE_SUGGESTION => 'Saran data',
        self::SOURCE_MANUAL => 'Manual',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'courier_dealer',
        'report_dealer',
        'source',
        'created_by',
    ];

    protected static function booted(): void
    {
        static::saving(function (DealerAlias $alias): void {
            $alias->courier_dealer = self::normalize($alias->courier_dealer);
            $alias->report_dealer = self::normalize($alias->report_dealer);
        });

        // Alias baru/berubah/dihapus: surat jalan yang No SJ-nya punya baris dealer laporan itu dicocokkan ulang
        static::saved(function (DealerAlias $alias): void {
            app(DealerAliasRegistry::class)->flush();
            self::relink([$alias->report_dealer, $alias->getOriginal('report_dealer')]);
        });

        static::deleted(function (DealerAlias $alias): void {
            app(DealerAliasRegistry::class)->flush();
            self::relink([$alias->report_dealer]);
        });
    }

    /**
     * Catat alias dari dua nama yang ejaannya memang beda. Nama yang isinya hanya kata umum ("TOKO", "CELL") tidak
     * pernah dicatat karena tidak menunjuk dealer mana pun.
     */
    public static function remember(?string $courierDealer, ?string $reportDealer, string $source, ?User $by = null): ?self
    {
        if (! DealerMatcher::isDistinctive($courierDealer)
            || ! DealerMatcher::isDistinctive($reportDealer)
            || DealerMatcher::isSameSpelling($courierDealer, $reportDealer)) {
            return null;
        }

        return self::query()->firstOrCreate(
            ['courier_dealer' => self::normalize($courierDealer), 'report_dealer' => self::normalize($reportDealer)],
            ['source' => $source, 'created_by' => $by?->id],
        );
    }

    public static function normalize(?string $name): string
    {
        return Str::upper(Str::squish((string) $name));
    }

    /**
     * @param  list<?string>  $reportDealers
     */
    private static function relink(array $reportDealers): void
    {
        $names = array_values(array_unique(array_filter($reportDealers)));
        if ($names === []) {
            return;
        }

        $sjNumbers = CsaShipment::query()
            ->ledger()
            ->where(function ($query) use ($names): void {
                foreach ($names as $name) {
                    $query->orWhereRaw('upper(trim(tujuan_dealer)) = ?', [$name]);
                }
            })
            ->distinct()
            ->pluck('no_sj')
            ->all();

        app(TrackingOrderShipmentSyncService::class)->syncNoSj($sjNumbers);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
