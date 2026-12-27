<?php

namespace App\Models;

use App\Models\Concerns\Correctable;
use App\Models\Concerns\HasOwner;
use App\Services\TrackingOrderShipmentSyncService;
use App\Support\CorrectionField;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;

class TrackingOrder extends Model
{
    use Correctable, HasFactory, HasOwner;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'no_sj',
        'badan_usaha_id',
        'badan_usaha_source',
        'nama_dealer',
        'alamat_dealer',
        'jumlah_value_nota',
        'tanggal_nota',
        'tanggal_pengiriman',
        'nama_pengirim',
        'depo_id',
        'nama_penerima',
        'foto_nota_sj',
        'foto_penerima',
        'address',
        'latitude',
        'longitude',
        'notes',
        'nota_verification_status',
        'nota_verified_at',
    ];

    /**
     * Status pasangan surat jalan dengan Data Pengiriman. Tidak disimpan: selalu dihitung dari data saat ini
     * (scope withMatchStatus / matchStatus) supaya tidak basi saat Data Pengiriman berubah lewat jalur mana pun.
     */
    public const MATCH_MATCHED = 'matched';

    /**
     * No SJ ada di Data Pengiriman tapi belum tertaut: badan usaha, dealer, atau harganya tidak cocok. Admin
     * membandingkan dengan foto nota lalu menautkan, memperbaiki No SJ, atau menandai Bukan CSA.
     */
    public const MATCH_NEEDS_CHECK = 'needs_check';

    /** No SJ tidak ada, padahal laporan CSA untuk tanggal pengirimannya sudah di-upload. */
    public const MATCH_NOT_FOUND = 'not_found';

    /** No SJ belum ada dan laporan CSA untuk tanggal pengirimannya memang belum di-upload. */
    public const MATCH_WAITING = 'waiting';

    /** Admin menyatakan surat jalan ini memang tidak ada di laporan CSA (nota manual, dll.). */
    public const MATCH_NON_CSA = 'non_csa';

    /** Perlu ditindak admin: menunggu tidak akan menyelesaikannya. */
    public const MATCH_NEEDS_ACTION = [self::MATCH_NEEDS_CHECK, self::MATCH_NOT_FOUND];

    /**
     * @var array<string, string>
     */
    public const MATCH_LABELS = [
        self::MATCH_MATCHED => 'Berpasangan',
        self::MATCH_NEEDS_CHECK => 'Perlu dicek',
        self::MATCH_NOT_FOUND => 'Tidak ditemukan',
        self::MATCH_WAITING => 'Menunggu data',
        self::MATCH_NON_CSA => 'Bukan CSA',
    ];

    /**
     * @var array<string, string>
     */
    public const MATCH_COLORS = [
        self::MATCH_MATCHED => 'success',
        self::MATCH_NEEDS_CHECK => 'warning',
        self::MATCH_NOT_FOUND => 'danger',
        self::MATCH_WAITING => 'gray',
        self::MATCH_NON_CSA => 'info',
    ];

    /**
     * @var array<string, string>
     */
    public const MATCH_DESCRIPTIONS = [
        self::MATCH_MATCHED => 'Tertaut ke Data Pengiriman: No SJ, badan usaha, dealer, dan harga cocok, atau ditautkan admin.',
        self::MATCH_NEEDS_CHECK => 'Nomor SJ ditemukan. Ada beberapa calon pasangan, data pembanding berbeda, atau tautan pernah dilepas. Periksa badan usaha, dealer, nominal, dan bukti terima sebelum menautkan.',
        self::MATCH_NOT_FOUND => 'Laporan CSA untuk tanggal pengiriman ini sudah di-upload, tapi No SJ-nya tidak ada. Kemungkinan salah ketik atau nota di luar CSA.',
        self::MATCH_WAITING => 'Laporan CSA untuk tanggal pengiriman ini belum di-upload.',
        self::MATCH_NON_CSA => 'Nota ini memang tidak ada di laporan CSA (ditandai admin, atau nota non-penjualan 036xxx).',
    ];

    protected static function booted(): void
    {
        // Depo otomatis dari akun kurir yang mencatat SJ (dari aplikasi maupun panel)
        static::creating(function (TrackingOrder $order): void {
            if ($order->depo_id === null && $order->user_id !== null) {
                $order->depo_id = User::query()->whereKey($order->user_id)->value('depo_id');
            }
        });

        static::saving(function (TrackingOrder $order): void {
            // Kolomnya tidak menerima kosong: nilai nota yang dikosongkan disimpan sebagai 0
            if ($order->isDirty('jumlah_value_nota') && $order->jumlah_value_nota === null) {
                $order->jumlah_value_nota = 0;
            }

            // Ketikan asli kurir disimpan sekali saat dicatat, sebelum dirapikan; perbaikan berikutnya tidak menimpanya
            if (! $order->exists && blank($order->no_sj_input)) {
                $order->no_sj_input = $order->no_sj;
            }

            if ($order->isDirty('no_sj')) {
                $order->no_sj = self::normalizeNoSj($order->no_sj);

                // Nota non-penjualan (036xxx) tidak pernah ada di laporan CSA: langsung Bukan CSA
                if ($order->bukan_csa_at === null && self::isNonSalesNoSj($order->no_sj)) {
                    $order->bukan_csa_at = now();
                }
            }

            // Tebakan lama berasal dari No SJ lama: dibuang, sinkron menebak ulang dari pasangan No SJ yang baru.
            // Badan usaha yang dipilih orang atau dibaca dari foto nota tidak ikut dibuang
            if ($order->exists && $order->isDirty('no_sj') && ! $order->isDirty('badan_usaha_id') && $order->badan_usaha_source === BadanUsaha::SOURCE_CSA_MATCH) {
                $order->badan_usaha_id = null;
            }

            if ($order->badan_usaha_id === null) {
                $order->badan_usaha_source = null;
            } elseif ($order->badan_usaha_source === null) {
                // Diisi tanpa menyebut asalnya: catat sebagai isian admin. Yang tahu asalnya mengisi badan_usaha_source sendiri
                $order->badan_usaha_source = BadanUsaha::SOURCE_ADMIN;
            }

            if ($order->isDirty('badan_usaha_id')) {
                $order->unsetRelation('badanUsaha');
            }
        });

        // Tautan ke Data Pengiriman dinilai ulang; kunci diubah orang (bukan tebakan sinkron) melepas tautan lamanya
        static::saved(function (TrackingOrder $order): void {
            // Saat insert wasChanged() kosong; wasRecentlyCreated tidak dipakai karena tetap true seumur instance
            $keyChanged = $order->wasChanged(['no_sj', 'badan_usaha_id']);

            app(TrackingOrderShipmentSyncService::class)->syncOrder($order, $keyChanged);
        });
    }

    /**
     * Bersihkan tautan dan cocokkan ulang surat jalan lain dalam transaksi yang sama dengan penghapusan.
     */
    protected function performDeleteOnModel(): void
    {
        $this->getConnection()->transaction(function (): void {
            $this->refreshForUpdate();
            $sync = app(TrackingOrderShipmentSyncService::class);
            $sync->detachForDeletion($this);
            parent::performDeleteOnModel();
            $sync->syncNoSj([$this->no_sj]);
        });
    }

    /**
     * Kolom yang boleh diperbaiki pencatat. Kolom panel saja tidak bisa diubah dari aplikasi.
     *
     * @return array<string, CorrectionField>
     */
    public static function correctionFields(): array
    {
        $photo = ['image', 'mimes:jpeg,png,jpg,webp,heic', 'max:12288'];

        return CorrectionField::keyed([
            new CorrectionField('no_sj', 'No. SJ', needsApproval: true, required: true, rules: ['string', 'max:100'], normalizeUsing: self::normalizeNoSj(...)),
            new CorrectionField('badan_usaha_id', 'Badan Usaha', CorrectionField::BADAN_USAHA, needsApproval: true, rules: ['integer', Rule::exists('badan_usahas', 'id')->where('is_active', true)]),
            new CorrectionField('nama_dealer', 'Nama Dealer', needsApproval: true, required: true, rules: ['string', 'max:255']),
            new CorrectionField('alamat_dealer', 'Alamat Dealer', rules: ['string', 'max:1000']),
            new CorrectionField('jumlah_value_nota', 'Nilai Nota', CorrectionField::MONEY, needsApproval: true, rules: ['numeric', 'min:0'], emptyValue: 0.0),
            new CorrectionField('tanggal_nota', 'Tanggal Nota', CorrectionField::DATE, needsApproval: true, rules: ['date']),
            new CorrectionField('tanggal_pengiriman', 'Tanggal Pengiriman', CorrectionField::DATE, needsApproval: true, rules: ['date']),
            new CorrectionField('nama_penerima', 'Nama Penerima', needsApproval: true, required: true, rules: ['string', 'max:255']),
            new CorrectionField('notes', 'Catatan Kurir', rules: ['string', 'max:1000']),
            new CorrectionField('foto_nota_sj', 'Foto Nota', CorrectionField::PHOTO, needsApproval: true, required: true, rules: $photo, directory: 'tracking-orders/nota'),
            new CorrectionField('foto_penerima', 'Foto Penerima', CorrectionField::PHOTO, needsApproval: true, required: true, rules: $photo, directory: 'tracking-orders/penerima'),
            new CorrectionField('nama_pengirim', 'Nama Pengirim', needsApproval: true, panelOnly: true),
            new CorrectionField('depo_id', 'Depo', CorrectionField::DEPO, needsApproval: true, panelOnly: true),
            new CorrectionField('address', 'Alamat Serah Terima', needsApproval: true, panelOnly: true),
            new CorrectionField('latitude', 'Latitude', CorrectionField::COORDINATE, needsApproval: true, panelOnly: true),
            new CorrectionField('longitude', 'Longitude', CorrectionField::COORDINATE, needsApproval: true, panelOnly: true),
        ]);
    }

    public function correctionLabel(): string
    {
        return "SJ {$this->no_sj}";
    }

    public function correctionFileIdentifier(): ?string
    {
        return $this->no_sj;
    }

    /**
     * Badan usaha yang dibetulkan orang tercatat dari aplikasi atau admin; foto nota baru dibaca ulang AI.
     * Tautan Data Pengiriman dinilai ulang oleh event simpan model.
     *
     * @param  array<string, mixed>  $values
     */
    public function applyCorrection(array $values, string $channel): void
    {
        $this->forceFill($values);

        if (array_key_exists('badan_usaha_id', $values)) {
            $this->badan_usaha_source = match (true) {
                $values['badan_usaha_id'] === null => null,
                $channel === Correction::CHANNEL_APP => BadanUsaha::SOURCE_APP,
                default => BadanUsaha::SOURCE_ADMIN,
            };
        }

        if (array_key_exists('foto_nota_sj', $values)) {
            $this->nota_verified_at = null;
            $this->nota_verification_status = null;
        }

        $this->save();
    }

    /**
     * Depo kurir saat SJ dicatat.
     *
     * @return BelongsTo<Depo, $this>
     */
    public function depo(): BelongsTo
    {
        return $this->belongsTo(Depo::class);
    }

    /**
     * Badan usaha penerbit surat jalan; No SJ hanya unik di dalam satu badan usaha.
     *
     * @return BelongsTo<BadanUsaha, $this>
     */
    public function badanUsaha(): BelongsTo
    {
        return $this->belongsTo(BadanUsaha::class);
    }

    /**
     * Riwayat perbaikan dari foto nota, terbaru dulu.
     *
     * @return HasMany<TrackingOrderRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(TrackingOrderRevision::class)->latest('id');
    }

    /**
     * No SJ penjualan selalu 10 digit; awalan "SJ" dan tanda baca di ujung yang diketik kurir dibuang supaya
     * cocok persis dengan Data Pengiriman ("SJ-2610006866" dan ",2611000084" menjadi 10 digitnya).
     * Nomor berformat lain (nota manual, nomor TO) dibiarkan apa adanya.
     */
    public static function normalizeNoSj(?string $value): string
    {
        $clean = trim((string) $value);

        return preg_match('/^[\s,.\-]*(?:SJ)?[\s\-\/.]*(\d{10})[\s,.]*$/i', $clean, $matches) === 1
            ? $matches[1]
            : $clean;
    }

    /**
     * Nota non-penjualan: nomor 6 digit diawali 0 (036xxx). Tidak pernah ada di laporan CSA.
     */
    public static function isNonSalesNoSj(?string $noSj): bool
    {
        return preg_match('/^0\d{5}$/', trim((string) $noSj)) === 1;
    }

    /**
     * Kunci calon pasangan: baris Data Pengiriman (dengan No SJ yang sama) yang belum punya badan usaha, atau badan
     * usahanya sama dengan surat jalan. Pasangan sahnya tersimpan di linkedShipments().
     */
    public static function isPairOf(?int $orderBadanUsahaId, mixed $shipmentBadanUsahaId): bool
    {
        return $shipmentBadanUsahaId === null
            || ($orderBadanUsahaId !== null && (int) $shipmentBadanUsahaId === $orderBadanUsahaId);
    }

    /**
     * Baris Data Pengiriman yang tertaut ke surat jalan ini (otomatis atau oleh admin).
     *
     * @return HasMany<CsaShipment, $this>
     */
    public function linkedShipments(): HasMany
    {
        return $this->hasMany(CsaShipment::class);
    }

    /**
     * Baris resmi Data Pengiriman dengan No SJ yang sama (lintas badan usaha), untuk diagnosis status pasangan.
     *
     * @return HasMany<CsaShipment, $this>
     */
    public function sameNoSjShipments(): HasMany
    {
        return $this->hasMany(CsaShipment::class, 'no_sj', 'no_sj')
            ->ledger()
            ->where('csa_shipments.no_sj', '!=', '');
    }

    /**
     * Surat jalan lain (dan dirinya sendiri) dengan No SJ yang sama.
     *
     * @return HasMany<self, $this>
     */
    public function sameNoSjOrders(): HasMany
    {
        return $this->hasMany(self::class, 'no_sj', 'no_sj')
            ->where('tracking_orders.no_sj', '!=', '');
    }

    /**
     * Admin sudah menetapkan pasangan surat jalan ini: sinkron otomatis tidak mengubah tautannya lagi.
     */
    public function lockPair(?User $by = null): void
    {
        $this->forceFill(['pair_locked_at' => now(), 'pair_locked_by' => $by?->id])->saveQuietly();
    }

    /**
     * Tambahkan kolom hitung `match_status` (MATCH_*) ke hasil query.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withMatchStatus(Builder $query): void
    {
        if ($query->getQuery()->columns === null) {
            $query->select('tracking_orders.*');
        }

        [$case, $bindings] = self::matchStatusCase();

        $query->selectRaw("{$case} as match_status", $bindings);
    }

    /**
     * Hanya surat jalan dengan status pasangan tertentu (MATCH_*).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function matchStatus(Builder $query, string ...$statuses): void
    {
        if ($statuses === []) {
            return;
        }

        [$case, $bindings] = self::matchStatusCase();
        $placeholders = implode(', ', array_fill(0, count($statuses), '?'));

        $query->whereRaw("{$case} in ({$placeholders})", [...$bindings, ...$statuses]);
    }

    /**
     * Ekspresi CASE status pasangan [sql, bindings], dipakai untuk kolom dan filter supaya urutan prioritasnya
     * hanya ditulis sekali: berpasangan > bukan CSA > perlu dicek > tidak ditemukan > menunggu.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function matchStatusCase(): array
    {
        $sql = self::matchSql();

        return [
            "(case when {$sql['pair'][0]} then ? when {$sql['non_csa'][0]} then ? when {$sql['same_no_sj'][0]} then ? when {$sql['covered'][0]} then ? else ? end)",
            [
                ...$sql['pair'][1], self::MATCH_MATCHED,
                self::MATCH_NON_CSA,
                ...$sql['same_no_sj'][1], self::MATCH_NEEDS_CHECK,
                ...$sql['covered'][1], self::MATCH_NOT_FOUND,
                self::MATCH_WAITING,
            ],
        ];
    }

    /**
     * Surat jalan yang tertaut ke satu baris Data Pengiriman.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function pairedWith(Builder $query, CsaShipment $shipment): void
    {
        $query->whereKey($shipment->tracking_order_id ?? 0);
    }

    /**
     * Status pasangan surat jalan ini saat ini (MATCH_*), dihitung ulang dari database.
     */
    public function currentMatchStatus(): ?string
    {
        return static::query()->withMatchStatus()->whereKey($this->getKey())->value('match_status');
    }

    /**
     * Tandai (atau batalkan tanda) bahwa surat jalan ini memang tidak ada di laporan CSA.
     */
    public function markNonCsa(bool $isNonCsa, ?User $by = null): void
    {
        $this->forceFill([
            'bukan_csa_at' => $isNonCsa ? now() : null,
            'bukan_csa_by' => $isNonCsa ? $by?->id : null,
        ])->save();
    }

    /**
     * Potongan SQL [sql, bindings] untuk status pasangan:
     * - pair: ada baris Data Pengiriman yang tertaut (relasi tracking_order_id)
     * - same_no_sj: ada baris Data Pengiriman dengan No SJ yang sama tapi belum tertaut ke surat jalan ini
     * - non_csa: admin menandainya Bukan CSA (kalah dari pair: begitu dibuatkan Data Pengiriman, jadi berpasangan)
     * - covered: tanggal pengiriman sebelum tanggal kirim terakhir di laporan CSA, jadi laporannya sudah di-upload.
     *   Patokannya tanggal pengiriman (diisi aplikasi), bukan tanggal nota yang sering salah ketik; tanggal terima
     *   tidak pernah sebelum tanggal kirim, jadi aman. Hari terakhir belum dihitung: laporannya bisa belum lengkap.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private static function matchSql(): array
    {
        $sameNoSj = 'exists (select 1 from csa_shipments where csa_shipments.no_sj = tracking_orders.no_sj and csa_shipments.source <> ?';

        return [
            'pair' => ['exists (select 1 from csa_shipments where csa_shipments.tracking_order_id = tracking_orders.id)', []],
            'same_no_sj' => ["{$sameNoSj})", [CsaShipment::SOURCE_SURAT_JALAN]],
            'non_csa' => ['tracking_orders.bukan_csa_at is not null', []],
            'covered' => [
                'coalesce(date(coalesce(tracking_orders.tanggal_pengiriman, tracking_orders.tanggal_nota, tracking_orders.created_at))'
                .' < (select date(max(csa_shipments.tanggal_kirim)) from csa_shipments where csa_shipments.source = ?), 0) = 1',
                [CsaShipment::SOURCE_CSA],
            ],
        ];
    }

    /**
     * Punya foto nota yang bisa dibaca AI.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withNotaPhoto(Builder $query): void
    {
        $query->whereNotNull('foto_nota_sj')->where('foto_nota_sj', '!=', '');
    }

    /**
     * Antrean verifikasi nota: punya foto nota dan belum pernah dibaca AI.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function awaitingNotaVerification(Builder $query): void
    {
        $query->withNotaPhoto()->whereNull('nota_verified_at');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'depo_id' => 'integer',
            'badan_usaha_id' => 'integer',
            'nota_verified_at' => 'datetime',
            'bukan_csa_at' => 'datetime',
            'bukan_csa_by' => 'integer',
            'pair_locked_at' => 'datetime',
            'pair_locked_by' => 'integer',
            'tanggal_nota' => 'date',
            'tanggal_pengiriman' => 'date',
            'jumlah_value_nota' => 'decimal:2',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    /**
     * SJ yang dikirim pada tanggal tersebut; SJ tanpa tanggal pengiriman ikut tanggal dicatat.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function onDay(Builder $query, string $date): void
    {
        $query->where(function (Builder $q) use ($date): void {
            $q->whereDate('tanggal_pengiriman', $date)
                ->orWhere(function (Builder $sub) use ($date): void {
                    $sub->whereNull('tanggal_pengiriman')
                        ->whereDate('created_at', $date);
                });
        });
    }

    /**
     * SJ dianggap terkirim begitu ada foto atau nama penerima.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function delivered(Builder $query): void
    {
        $query->where(function (Builder $q): void {
            $q->where(function (Builder $sub): void {
                $sub->whereNotNull('foto_penerima')->where('foto_penerima', '!=', '');
            })->orWhere(function (Builder $sub): void {
                $sub->whereNotNull('nama_penerima')->where('nama_penerima', '!=', '');
            });
        });
    }
}
