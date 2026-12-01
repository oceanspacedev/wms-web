<?php

namespace App\Models;

use App\Services\BadanUsahaResolver;
use App\Services\TrackingOrderShipmentSyncService;
use Database\Factories\BadanUsahaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Badan usaha penerbit surat jalan. Nomor SJ diurutkan per badan usaha, jadi No SJ yang sama
 * bisa sah di dua badan usaha berbeda: pencocokan surat jalan ke data pengiriman wajib memakai keduanya.
 */
class BadanUsaha extends Model
{
    /** @use HasFactory<BadanUsahaFactory> */
    use HasFactory;

    /** Badan usaha dipilih kurir di aplikasi. */
    public const SOURCE_APP = 'app';

    /** Badan usaha diisi/dikoreksi admin di panel. */
    public const SOURCE_ADMIN = 'admin';

    /** Badan usaha ditebak dari data pengiriman dengan No SJ yang sama. */
    public const SOURCE_CSA_MATCH = 'csa_match';

    /** Badan usaha dibaca dari kop foto nota. */
    public const SOURCE_OCR = 'ocr';

    /**
     * @var array<string, string>
     */
    public const SOURCE_LABELS = [
        self::SOURCE_APP => 'Aplikasi',
        self::SOURCE_ADMIN => 'Admin',
        self::SOURCE_CSA_MATCH => 'Cocok data pengiriman',
        self::SOURCE_OCR => 'Foto nota',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kode',
        'nama',
        'aliases',
        'is_active',
    ];

    protected static function booted(): void
    {
        static::saving(function (BadanUsaha $badanUsaha): void {
            $badanUsaha->kode = Str::upper(Str::squish((string) $badanUsaha->kode));
            $badanUsaha->nama = Str::upper(Str::squish((string) $badanUsaha->nama));
            $badanUsaha->aliases = collect($badanUsaha->aliases ?? [])
                ->map(fn ($alias): string => Str::upper(Str::squish((string) $alias)))
                ->filter()
                ->unique()
                ->values()
                ->all();
        });

        // Badan usaha yang sudah dipakai surat jalan tidak boleh dihapus; nonaktifkan saja
        static::deleting(fn (BadanUsaha $badanUsaha): bool => ! $badanUsaha->trackingOrders()->exists());

        // Ejaan berubah: ID badan usaha di Data Pengiriman diterjemahkan ulang dan cache filter/dropdown dibuang
        static::saved(function (BadanUsaha $badanUsaha): void {
            app(BadanUsahaResolver::class)->flush();

            // Ejaan baru dikenali: surat jalan dengan No SJ baris yang berubah dicocokkan dan ditebak ulang
            if ($badanUsaha->wasRecentlyCreated || $badanUsaha->wasChanged(['kode', 'nama', 'aliases'])) {
                app(TrackingOrderShipmentSyncService::class)->syncNoSj(CsaShipment::syncBadanUsahaIds());
            }

            CsaShipment::flushLookupCache();
        });
        static::deleted(function (): void {
            app(BadanUsahaResolver::class)->flush();
            CsaShipment::flushLookupCache();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<TrackingOrder, $this>
     */
    public function trackingOrders(): HasMany
    {
        return $this->hasMany(TrackingOrder::class);
    }
}
