<?php

namespace App\Models;

use App\Services\BadanUsahaResolver;
use App\Services\TrackingOrderShipmentSyncService;
use App\Services\TransferOrderReportParser;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;

class CsaShipment extends Model
{
    use HasFactory;

    private const CACHE_VERSION_KEY = 'csa_shipments:lookup_version';

    /** Kolom yang memengaruhi dropdown filter / cache ringkasan tabel. */
    /** Kolom yang menentukan pasangan surat jalan: berubah = surat jalan No SJ itu dicocokkan ulang. */
    private const PAIRING_FIELDS = ['no_sj', 'badan_usaha_id', 'tujuan_dealer', 'total_nominal_sj', 'tanggal_kirim', 'target_sheet', 'source'];

    private const LOOKUP_FIELDS = [
        'target_sheet',
        'tujuan_dealer',
        'brand',
        'badan_usaha',
        'nama_ekspedisi',
        'ketentuan_biaya_kirim',
        'status_pembayaran',
        'tanggal_kirim',
        'source',
        'csa_import_id',
    ];

    public static bool $inBulkWrite = false;

    /** @var array<string, mixed> */
    private static array $requestMemo = [];

    /** Baris dari upload laporan CSA. */
    public const SOURCE_CSA = 'csa';

    /** Baris yang diinput admin langsung di web (retur, transfer internal, dll.). */
    public const SOURCE_MANUAL = 'manual';

    /** Baris hasil import file spreadsheet "Update Pengiriman" (data lama dari Google Sheet). */
    public const SOURCE_SPREADSHEET = 'spreadsheet';

    /** Baris dari upload laporan realisasi TO (transfer gudang pusat ke depo). */
    public const SOURCE_TO = 'to';

    /** Baris otomatis dari pencatatan Surat Jalan kurir sebelum data CSA di-upload. */
    public const SOURCE_SURAT_JALAN = 'surat_jalan';

    /**
     * @var array<string, string>
     */
    public const SOURCE_LABELS = [
        self::SOURCE_CSA => 'Upload CSA',
        self::SOURCE_TO => 'Upload TO',
        self::SOURCE_SPREADSHEET => 'Import spreadsheet',
        self::SOURCE_MANUAL => 'Input manual',
        self::SOURCE_SURAT_JALAN => 'Surat Jalan',
    ];

    /** Status pengiriman yang diisi otomatis dari Surat Jalan yang sudah punya penerima. */
    public const STATUS_RECEIVED = 'RECEIVED';

    /** Ditautkan otomatis ke surat jalan: No SJ, badan usaha, dealer, dan harga cocok. */
    public const LINK_AUTO = 'auto';

    /** Ditautkan admin ke surat jalan. */
    public const LINK_ADMIN = 'admin';

    /**
     * Nomor TO selalu nomor transaksi 10 digit + kaki ISSUE/RECEIVE (2610000224-01), termasuk TO lama
     * yang dicatat di spreadsheet; nomor SJ penjualan tanpa akhiran.
     */
    public const TO_NUMBER_LIKE = '__________-__';

    /**
     * Kolom yang selalu mengikuti laporan CSA terbaru saat SJ yang sama di-upload ulang.
     *
     * @var list<string>
     */
    public const CSA_FIELDS = [
        'no_trans', 'no_so', 'tanggal_order', 'tanggal_kirim', 'kode_gudang', 'nama_gudang', 'target_sheet',
        'tujuan_dealer', 'alamat_kirim', 'nama_kota', 'brand', 'reff_note', 'total_nominal_sj', 'qty_unit', 'ket_isi_unit',
    ];

    /**
     * Kolom isian admin yang juga bisa datang dari laporan CSA/TO: hanya diisi dari upload kalau masih kosong.
     *
     * @var list<string>
     */
    public const FILL_IF_EMPTY_FIELDS = [
        'qty_koli', 'berat', 'ketentuan_biaya_kirim', 'nama_ekspedisi', 'no_resi_awb', 'biaya_kirim',
        'status_pembayaran', 'status_pengiriman', 'tanggal_diterima',
    ];

    /**
     * Kolom bukti terima yang dapat dilengkapi otomatis dari surat jalan pasangannya, beserta labelnya.
     *
     * @var array<string, string>
     */
    public const SJ_FILL_COLUMN_LABELS = [
        'alamat_kirim' => 'alamat kirim',
        'nama_kota' => 'kota',
        'nama_ekspedisi' => 'ekspedisi',
        'status_pengiriman' => 'status pengiriman',
        'tanggal_diterima' => 'tanggal diterima',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'csa_import_id',
        'source',
        'no_sj',
        'no_trans',
        'no_so',
        'tanggal_order',
        'tanggal_kirim',
        'badan_usaha',
        'kode_gudang',
        'nama_gudang',
        'target_sheet',
        'tujuan_dealer',
        'alamat_kirim',
        'nama_kota',
        'brand',
        'reff_note',
        'total_nominal_sj',
        'qty_unit',
        'qty_koli',
        'berat',
        'ketentuan_biaya_kirim',
        'nama_ekspedisi',
        'no_resi_awb',
        'biaya_kirim',
        'status_pembayaran',
        'status_pengiriman',
        'tanggal_diterima',
        'ket_isi_unit',
        'is_synced',
        'already_in_sheet',
        'synced_at',
        'sync_error',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'tanggal_order' => 'date',
        'tanggal_kirim' => 'date',
        'tanggal_diterima' => 'date',
        'total_nominal_sj' => 'decimal:2',
        'biaya_kirim' => 'decimal:2',
        'qty_unit' => 'integer',
        'qty_koli' => 'integer',
        'berat' => 'decimal:2',
        'badan_usaha_id' => 'integer',
        'tracking_order_id' => 'integer',
        'linked_at' => 'datetime',
        'linked_by' => 'integer',
        'sj_filled_values' => 'array',
        'is_synced' => 'boolean',
        'already_in_sheet' => 'boolean',
        'synced_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (CsaShipment $shipment): void {
            // Perubahan terpisah di Data Pengiriman mengambil alih kepemilikan kolom tersebut.
            if ($shipment->exists && ! $shipment->isDirty('sj_filled_values')) {
                $shipment->releaseSjFilledValues(array_keys($shipment->getDirty()));
            }

            // Kolom angka wajib di database; dikosongkan di form berarti 0 (belum diisi)
            foreach (['total_nominal_sj', 'qty_unit', 'qty_koli', 'berat'] as $column) {
                if ($shipment->{$column} === null || $shipment->{$column} === '') {
                    $shipment->{$column} = 0;
                }
            }

            // ID badan usaha selalu mengikuti teks badan_usaha (ejaan bebas dari laporan/spreadsheet/admin)
            if (! $shipment->exists || $shipment->isDirty('badan_usaha')) {
                $shipment->badan_usaha_id = app(BadanUsahaResolver::class)->resolveId($shipment->badan_usaha);
            }
        });

        static::saved(function (CsaShipment $shipment): void {
            if (self::$inBulkWrite) {
                return;
            }

            if ($shipment->wasRecentlyCreated || $shipment->wasChanged(self::LOOKUP_FIELDS)) {
                self::flushLookupCache();
            }

            // Baris diedit/ditambah satu per satu (form, aksi): surat jalan No SJ itu dicocokkan ulang. Proses massal
            // (upload, sinkron penuh) berjalan di dalam bulkWrite dan menyinkronkan sendiri di akhir
            if ($shipment->wasRecentlyCreated || $shipment->wasChanged(self::PAIRING_FIELDS)) {
                app(TrackingOrderShipmentSyncService::class)->syncNoSj(
                    [$shipment->no_sj, $shipment->getOriginal('no_sj')],
                );
            }
        });

        static::deleted(function (CsaShipment $shipment): void {
            if (! self::$inBulkWrite) {
                self::flushLookupCache();
                app(TrackingOrderShipmentSyncService::class)->syncNoSj([$shipment->no_sj]);
            }
        });
    }

    /**
     * Badan usaha master hasil terjemahan kolom teks badan_usaha.
     *
     * @return BelongsTo<BadanUsaha, $this>
     */
    public function badanUsaha(): BelongsTo
    {
        return $this->belongsTo(BadanUsaha::class);
    }

    /**
     * Surat jalan yang tertaut ke baris ini (bukti terimanya).
     *
     * @return BelongsTo<TrackingOrder, $this>
     */
    public function trackingOrder(): BelongsTo
    {
        return $this->belongsTo(TrackingOrder::class);
    }

    /**
     * Surat jalan dengan No SJ yang sama (bisa dari badan usaha lain).
     *
     * @return HasMany<TrackingOrder, $this>
     */
    public function ordersWithSameNumber(): HasMany
    {
        return $this->hasMany(TrackingOrder::class, 'no_sj', 'no_sj')
            ->where('tracking_orders.no_sj', '!=', '');
    }

    /**
     * Baris resmi Data Pengiriman dengan No SJ yang sama (termasuk badan usaha lain).
     *
     * @return HasMany<self, $this>
     */
    public function sameNoSjShipments(): HasMany
    {
        return $this->hasMany(self::class, 'no_sj', 'no_sj')
            ->ledger()
            ->where('csa_shipments.no_sj', '!=', '');
    }

    public function hasSjFilledValue(string $column): bool
    {
        $written = $this->sj_filled_values[$column] ?? null;
        $current = $this->getAttribute($column);

        return $written !== null && $written === ($current instanceof CarbonInterface ? $current->toDateString() : $current);
    }

    /**
     * Daftar label kolom pada baris ini yang isiannya saat ini berasal dari surat jalan pasangannya.
     *
     * @return list<string>
     */
    public function sjFilledColumnLabels(): array
    {
        $owned = array_filter(array_keys(self::SJ_FILL_COLUMN_LABELS), $this->hasSjFilledValue(...));

        return array_values(array_map(fn (string $column): string => self::SJ_FILL_COLUMN_LABELS[$column], $owned));
    }

    /** @param list<string> $columns */
    public function releaseSjFilledValues(array $columns): void
    {
        $written = $this->sj_filled_values ?? [];
        $remaining = array_diff_key($written, array_flip($columns));

        if ($remaining !== $written) {
            $this->sj_filled_values = $remaining === [] ? null : $remaining;
        }
    }

    /**
     * Baris resmi Data Pengiriman yang bisa menjadi pasangan surat jalan: semua sumber kecuali baris lama yang dulu
     * dibuat otomatis dari surat jalan itu sendiri.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function ledger(Builder $query): void
    {
        $query->where('source', '!=', self::SOURCE_SURAT_JALAN);
    }

    /**
     * Terjemahkan ulang teks badan_usaha ke ID master: dipakai migrasi (backfill) dan setiap ejaan di master
     * Badan Usaha berubah. Satu UPDATE per ejaan, bukan per baris.
     *
     * @return list<string> No SJ baris yang ID badan usahanya berubah
     */
    public static function syncBadanUsahaIds(): array
    {
        $resolver = app(BadanUsahaResolver::class);
        $changedSjNumbers = [];

        $spellings = DB::table('csa_shipments')
            ->whereNotNull('badan_usaha')
            ->distinct()
            ->pluck('badan_usaha');

        foreach ($spellings as $spelling) {
            $id = $resolver->resolveId($spelling);

            $outdated = DB::table('csa_shipments')
                ->where('badan_usaha', $spelling)
                ->where(fn ($query) => $id === null
                    ? $query->whereNotNull('badan_usaha_id')
                    : $query->whereNull('badan_usaha_id')->orWhere('badan_usaha_id', '!=', $id));

            array_push($changedSjNumbers, ...(clone $outdated)->whereNotNull('no_sj')->distinct()->pluck('no_sj')->all());
            $outdated->update(['badan_usaha_id' => $id]);
        }

        return array_values(array_unique($changedSjNumbers));
    }

    /**
     * Cache query lookup ringan (dropdown filter, daftar cabang, upload terbaru) dengan invalidasi versi otomatis.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $resolver
     * @return TValue
     */
    public static function cached(string $key, Closure $resolver): mixed
    {
        $version = once(fn (): int => (int) Cache::get(self::CACHE_VERSION_KEY, 1));
        $fullKey = "csa_shipments:v{$version}:{$key}";

        if (array_key_exists($fullKey, self::$requestMemo)) {
            return self::$requestMemo[$fullKey];
        }

        if (count(self::$requestMemo) > 200) {
            self::$requestMemo = [];
        }

        return self::$requestMemo[$fullKey] = Cache::remember($fullKey, now()->addMinutes(15), $resolver);
    }

    public static function flushLookupCache(): void
    {
        self::$requestMemo = [];
        Cache::add(self::CACHE_VERSION_KEY, 1);
        Cache::increment(self::CACHE_VERSION_KEY);
        Once::flush();
    }

    /**
     * Proses massal (import, sinkron penuh): tahan invalidasi cache dan pencocokan ulang surat jalan per baris; cache
     * disegarkan sekali di akhir dan proses itu menyinkronkan surat jalannya sendiri.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function bulkWrite(Closure $callback): mixed
    {
        $previous = self::$inBulkWrite;
        self::$inBulkWrite = true;

        try {
            return $callback();
        } finally {
            self::$inBulkWrite = $previous;
            if (! $previous) {
                self::flushLookupCache();
            }
        }
    }

    /**
     * Admin cabang hanya melihat cabangnya; pengguna tanpa cabang melihat semua.
     *
     * @param  Builder<CsaShipment>  $query
     * @return Builder<CsaShipment>
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        $cabang = $user?->cabangScope();

        return $cabang ? $query->where('target_sheet', $cabang) : $query;
    }

    /**
     * @param  Builder<CsaShipment>  $query
     * @return Builder<CsaShipment>
     */
    public function scopeTransferOrders(Builder $query, bool $isTransferOrder = true): Builder
    {
        // coalesce: baris tanpa No SJ tetap terhitung sebagai SJ saat kondisinya dibalik
        $condition = fn (Builder $q): Builder => $q
            ->whereRaw("coalesce(source, '') = ?", [self::SOURCE_TO])
            ->orWhereRaw("coalesce(no_sj, '') like ?", [self::TO_NUMBER_LIKE]);

        return $isTransferOrder
            ? $query->where($condition)
            : $query->whereNot($condition);
    }

    public function isTransferOrder(): bool
    {
        return $this->source === self::SOURCE_TO || preg_match('/^.{10}-.{2}$/', (string) $this->no_sj) === 1;
    }

    /**
     * Baris dari upload laporan (CSA atau TO): datanya mengikuti laporan dan akan muncul lagi di upload berikutnya.
     */
    public function isFromReport(): bool
    {
        return in_array($this->source, [self::SOURCE_CSA, self::SOURCE_TO], true);
    }

    /**
     * Khusus Realisasi TO CS ONLINE (yang laporan ERP-nya tidak memuat kolom Jumlah),
     * Total Nominal SJ tetap boleh diisi/diubah manual oleh admin.
     */
    public function canEditReportNominal(): bool
    {
        if ($this->source !== self::SOURCE_TO) {
            return false;
        }

        return mb_strtoupper(trim((string) $this->target_sheet)) === TransferOrderReportParser::CS_ONLINE_TARGET_SHEET
            || mb_strtoupper(trim((string) $this->badan_usaha)) === TransferOrderReportParser::CS_ONLINE_BADAN_USAHA;
    }

    /**
     * Lead time proses (hari): tanggal order sampai tanggal kirim.
     *
     * @return Attribute<int|null, never>
     */
    protected function leadTimeProses(): Attribute
    {
        return Attribute::get(fn (): ?int => self::daysBetween($this->tanggal_order, $this->tanggal_kirim));
    }

    /**
     * Lead time kirim (hari): tanggal kirim sampai tanggal diterima.
     *
     * @return Attribute<int|null, never>
     */
    protected function leadTimeKirim(): Attribute
    {
        return Attribute::get(fn (): ?int => self::daysBetween($this->tanggal_kirim, $this->tanggal_diterima));
    }

    /**
     * Lead time keseluruhan (hari): tanggal order sampai tanggal diterima.
     *
     * @return Attribute<int|null, never>
     */
    protected function leadTimeKeseluruhan(): Attribute
    {
        return Attribute::get(fn (): ?int => self::daysBetween($this->tanggal_order, $this->tanggal_diterima));
    }

    private static function daysBetween(?CarbonInterface $from, ?CarbonInterface $to): ?int
    {
        if (! $from || ! $to) {
            return null;
        }

        return (int) round($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay(), false));
    }
}
