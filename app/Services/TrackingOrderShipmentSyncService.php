<?php

namespace App\Services;

use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\DealerAlias;
use App\Models\TrackingOrder;
use App\Models\User;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Relasi Surat Jalan (TrackingOrder) ↔ Data Pengiriman (CsaShipment), disimpan di csa_shipments.tracking_order_id.
 *
 * Tautan otomatis hanya dibuat bila keempat kunci cocok: No SJ, badan usaha, nama dealer (mirip ≥ 80%), dan harga
 * (selisih maks. 1%; baris CSA dicatat tanpa PPN, jadi nominalnya × 1,11). Baris kembar pengiriman yang sama
 * (No SJ, badan usaha, dan tanggal kirim sama, dealer mirip, nominal 0) ikut ditautkan. Selain itu admin yang
 * menautkan atau melepas; setelah admin turun tangan, pasangan surat jalan itu dikunci dari sinkron otomatis.
 *
 * Baris yang tertaut dilengkapi kolom bukti terima yang masih kosong (alamat kirim, kota, ekspedisi INTERNAL, status
 * pengiriman, tanggal diterima). Tautan dilepas: isian yang persis berasal dari surat jalan itu dikosongkan lagi.
 */
class TrackingOrderShipmentSyncService
{
    /** Laporan CSA mencatat nominal tanpa PPN 11%; nota dan spreadsheet sudah termasuk PPN. */
    public const PPN_FACTOR = 1.11;

    /**
     * Satu surat jalan disimpan: tautan otomatisnya dinilai ulang. Kunci (No SJ/badan usaha) diubah orang:
     * tautan lama yang tidak lagi sesuai dilepas dan kunci admin dibuka supaya dicocokkan dari kunci baru.
     */
    public function syncOrder(TrackingOrder $order, bool $keyChanged = false): bool
    {
        $numbers = array_values(array_unique(array_filter([$order->no_sj, $order->getRawOriginal('no_sj')], 'filled')));
        CsaShipment::bulkWrite(fn () => $this->relink($numbers, changedOrderId: $keyChanged ? $order->id : null));
        $order->refresh();

        return $order->linkedShipments()->exists();
    }

    /**
     * @return array{linked: int, unlinked: int, guessed: int}
     */
    public function syncAll(?string $cabangScope = null): array
    {
        $stats = ['linked' => 0, 'unlinked' => 0, 'guessed' => 0];

        CsaShipment::bulkWrite(function () use (&$stats, $cabangScope): void {
            TrackingOrder::query()
                ->select('no_sj')->distinct()->where('no_sj', '!=', '')
                ->when(filled($cabangScope), fn ($query) => $query->whereIn('no_sj', CsaShipment::query()->select('no_sj')->where('target_sheet', $cabangScope)))
                ->chunkById(200, function (Collection $numbers) use (&$stats, $cabangScope): void {
                    foreach ($this->relink($numbers->pluck('no_sj')->all(), $cabangScope) as $key => $count) {
                        $stats[$key] += $count;
                    }
                }, 'no_sj');
        });

        return $stats;
    }

    /**
     * @param  list<?string>  $sjNumbers
     */
    public function syncNoSj(array $sjNumbers): void
    {
        $numbers = array_values(array_unique(array_filter(array_map(fn ($sj): string => trim((string) $sj), $sjNumbers), 'filled')));
        if ($numbers !== []) {
            CsaShipment::bulkWrite(function () use ($numbers): void {
                foreach (array_chunk($numbers, 200) as $chunk) {
                    $this->relink($chunk);
                }
            });
        }
    }

    /**
     * Admin menautkan baris ke surat jalan ini (memindahkannya dari surat jalan lain bila perlu). Badan usaha surat
     * jalan mengikuti baris yang dipilih selama tidak menimpa data asli dari aplikasi/foto nota, dan pasangannya
     * dikunci dari sinkron otomatis.
     *
     * @param  Collection<int, CsaShipment>  $shipments
     * @param  array<int, ?int>  $expectedOwners  shipment_id => tracking_order_id yang terakhir dilihat operator
     */
    public function link(
        TrackingOrder $order,
        Collection $shipments,
        ?User $by = null,
        bool $rememberDealer = false,
        array $expectedOwners = [],
        bool $replaceOtherBadanUsaha = false,
    ): void {
        $this->changePair($order, function (TrackingOrder $locked) use ($shipments, $by, $rememberDealer, $expectedOwners, $replaceOtherBadanUsaha): array {
            $ids = $shipments->pluck('id')->unique()->values()->all();
            $selected = CsaShipment::query()->ledger()->visibleTo($by)
                ->whereKey($ids)->where('no_sj', $locked->no_sj)->orderBy('id')->lockForUpdate()->get();

            if ($selected->isEmpty() || $selected->count() !== count($ids)) {
                throw ValidationException::withMessages(['shipment_ids' => 'Pilihan pengiriman sudah berubah. Buka kembali daftar pasangan.']);
            }

            foreach ($selected as $shipment) {
                if (array_key_exists($shipment->id, $expectedOwners) && $shipment->tracking_order_id !== $expectedOwners[$shipment->id]) {
                    throw ValidationException::withMessages(['shipment_ids' => 'Pasangan sudah berubah. Buka kembali daftar pasangan.']);
                }
            }

            $selectedCompanies = $selected->pluck('badan_usaha_id')->filter()->unique()->values();
            if ($selectedCompanies->count() > 1) {
                throw ValidationException::withMessages(['shipment_ids' => 'Pilih pengiriman dari satu badan usaha. Lepas pasangan yang keliru terlebih dahulu.']);
            }

            $affectedNumbers = [$locked->no_sj, ...$selected->pluck('no_sj')->all()];
            $existingLinked = $locked->linkedShipments()->orderBy('id')->lockForUpdate()->get();
            $targetCompany = $selectedCompanies->first();

            $conflictingLinked = $targetCompany === null
                ? collect()
                : $existingLinked->filter(fn (CsaShipment $row): bool => ! in_array($row->id, $ids, true)
                    && $row->badan_usaha_id !== null
                    && $row->badan_usaha_id !== $targetCompany);

            if ($conflictingLinked->isNotEmpty()) {
                if (! $replaceOtherBadanUsaha) {
                    throw ValidationException::withMessages(['shipment_ids' => 'Pilih pengiriman dari satu badan usaha. Lepas pasangan yang keliru terlebih dahulu.']);
                }

                $branch = $by?->cabangScope();
                if ($branch !== null && $conflictingLinked->contains(fn (CsaShipment $row): bool => $row->target_sheet !== $branch)) {
                    throw ValidationException::withMessages(['shipment_ids' => 'Pasangan badan usaha lain di cabang lain perlu ditangani oleh admin pusat.']);
                }

                foreach ($conflictingLinked as $row) {
                    $affectedNumbers[] = $row->no_sj;
                    $this->detach($locked, $row);
                }
            }

            $previousOrders = [];
            foreach ($selected as $shipment) {
                if ($shipment->tracking_order_id !== null && $shipment->tracking_order_id !== $locked->id) {
                    $previous = $previousOrders[$shipment->tracking_order_id]
                        ??= TrackingOrder::query()->lockForUpdate()->find($shipment->tracking_order_id);

                    if ($previous !== null) {
                        if ($by !== null && ! $previous->isVisibleTo($by)) {
                            throw ValidationException::withMessages(['shipment_ids' => 'Pasangan ini perlu ditangani oleh admin yang berwenang atas kedua surat jalan.']);
                        }
                        $affectedNumbers[] = $previous->no_sj;
                        $this->detach($previous, $shipment);
                    }
                }

                $shipment->forceFill([
                    'tracking_order_id' => $locked->id,
                    'link_source' => CsaShipment::LINK_ADMIN,
                    'linked_at' => now(),
                    'linked_by' => $by?->id,
                ])->save();
            }

            foreach ($previousOrders as $previous) {
                $this->clearGuessedBadanUsahaIfUnlinked($previous);
            }

            // Badan usaha surat jalan mengikuti pilihan admin bila sebelumnya kosong, tebakan otomatis, atau isian admin;
            // data asli dari aplikasi kurir (app) dan bacaan foto nota (ocr) tidak ditimpa diam-diam.
            $canUpdateBadanUsaha = $locked->badan_usaha_id === null
                || in_array($locked->badan_usaha_source, [null, BadanUsaha::SOURCE_CSA_MATCH, BadanUsaha::SOURCE_ADMIN], true);
            if ($targetCompany !== null && $canUpdateBadanUsaha) {
                $locked->forceFill(['badan_usaha_id' => $targetCompany, 'badan_usaha_source' => BadanUsaha::SOURCE_ADMIN]);
                $locked->unsetRelation('badanUsaha');
            }

            $locked->forceFill(['bukan_csa_at' => null, 'bukan_csa_by' => null]);
            $locked->lockPair($by);

            if ($rememberDealer) {
                foreach ($selected->pluck('tujuan_dealer')->unique() as $reportDealer) {
                    DealerAlias::remember($locked->nama_dealer, $reportDealer, DealerAlias::SOURCE_LINK, $by);
                }
            }

            return $affectedNumbers;
        });
    }

    /**
     * Admin melepas baris dari surat jalan ini: isian dari surat jalan ini dikosongkan dan pasangannya dikunci,
     * supaya sinkron otomatis tidak menautkannya lagi.
     *
     * @param  Collection<int, CsaShipment>  $shipments
     */
    public function unlink(TrackingOrder $order, Collection $shipments, ?User $by = null): void
    {
        $this->changePair($order, function (TrackingOrder $locked) use ($shipments, $by): array {
            $ids = $shipments->pluck('id')->unique()->values()->all();
            $selected = $locked->linkedShipments()->visibleTo($by)->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            if ($selected->isEmpty() || $selected->count() !== count($ids)) {
                throw ValidationException::withMessages(['shipment_ids' => 'Pasangan sudah berubah. Buka kembali daftar pasangan.']);
            }

            foreach ($selected as $shipment) {
                $this->detach($locked, $shipment);
            }

            $this->clearGuessedBadanUsahaIfUnlinked($locked);
            $locked->lockPair($by);

            return $selected->pluck('no_sj')->all();
        });
    }

    /**
     * Admin mengembalikan surat jalan ke pencocokan otomatis: kunci dibuka, tautan admin dilepas, lalu dicocokkan ulang.
     */
    public function unlock(TrackingOrder $order, ?User $by = null): void
    {
        $this->changePair($order, function (TrackingOrder $locked) use ($by): array {
            $rows = $locked->linkedShipments()->orderBy('id')->lockForUpdate()->get();
            $branch = $by?->cabangScope();
            if ($branch !== null && $rows->contains(fn (CsaShipment $row): bool => $row->target_sheet !== $branch)) {
                throw ValidationException::withMessages(['shipment_ids' => 'Pasangan lintas cabang perlu ditangani oleh admin pusat.']);
            }

            foreach ($rows as $shipment) {
                $this->detach($locked, $shipment);
            }

            $this->clearGuessedBadanUsahaIfUnlinked($locked);
            $locked->forceFill(['pair_locked_at' => null, 'pair_locked_by' => null])->saveQuietly();

            return $rows->pluck('no_sj')->all();
        });
    }

    /** @param Closure(TrackingOrder): (list<?string>|null) $change */
    private function changePair(TrackingOrder $order, Closure $change): void
    {
        CsaShipment::bulkWrite(fn () => DB::transaction(function () use ($order, $change): void {
            $locked = TrackingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $numbers = $change($locked) ?? [];
            $this->syncNoSj([$locked->no_sj, ...$numbers]);
        }, 3));

        $order->refresh();
    }

    /**
     * Pasangan otomatis sah: No SJ dan badan usaha sama, dealer mirip, dan harga sama.
     */
    public static function isFullMatch(TrackingOrder $order, CsaShipment $shipment, ?int $badanUsahaId): bool
    {
        return $shipment->source !== CsaShipment::SOURCE_SURAT_JALAN
            && self::sjKey($shipment->no_sj) === self::sjKey($order->no_sj)
            && $shipment->badan_usaha_id !== null
            && ($badanUsahaId === null || $shipment->badan_usaha_id === $badanUsahaId)
            && DealerMatcher::isSameDealer($order->nama_dealer, $shipment->tujuan_dealer)
            && self::isSamePrice((float) $order->jumlah_value_nota, $shipment);
    }

    /**
     * Nominal nota sama dengan nominal baris: langsung, atau × 1,11 untuk baris laporan CSA (tanpa PPN).
     */
    public static function isSamePrice(float $nota, CsaShipment $shipment): bool
    {
        $nominal = (float) $shipment->total_nominal_sj;

        return DealerMatcher::isSameNominal($nota, $nominal)
            || ($shipment->source === CsaShipment::SOURCE_CSA && DealerMatcher::isSameNominal($nota, $nominal * self::PPN_FACTOR));
    }

    /** Satu penjualan yang juga tercatat di spreadsheet cabang. */
    public static function isSpreadsheetCopy(CsaShipment $sale, CsaShipment $sheet): bool
    {
        if ($sale->source !== CsaShipment::SOURCE_CSA || $sheet->source !== CsaShipment::SOURCE_SPREADSHEET
            || $sale->badan_usaha_id === null || $sale->badan_usaha_id !== $sheet->badan_usaha_id
            || self::sjKey($sale->no_sj) !== self::sjKey($sheet->no_sj)
            || $sale->target_sheet !== $sheet->target_sheet
            || $sale->tanggal_kirim === null || $sheet->tanggal_kirim === null || ! $sale->tanggal_kirim->isSameDay($sheet->tanggal_kirim)
            || ! DealerMatcher::isSameDealer($sheet->tujuan_dealer, $sale->tujuan_dealer)) {
            return false;
        }

        $amount = (float) $sheet->total_nominal_sj;
        $net = (float) $sale->total_nominal_sj;
        $gross = $net * self::PPN_FACTOR;

        return $amount === 0.0 || round($amount) === round($net) || abs($amount - $gross) <= max(2, $gross * 0.005);
    }

    /**
     * Baca semua surat jalan untuk setiap nomor, termasuk yang masuk lebih dulu atau ada di cabang lain.
     * Kunci baris sampai keputusan tersimpan supaya impor tidak menimpa pilihan admin yang bersamaan.
     *
     * @param  list<string>  $numbers
     * @return array{linked: int, unlinked: int, guessed: int}
     */
    private function relink(array $numbers, ?string $cabangScope = null, ?int $changedOrderId = null): array
    {
        return DB::transaction(function () use ($numbers, $cabangScope, $changedOrderId): array {
            $orders = TrackingOrder::query()->whereIn('no_sj', $numbers)
                ->when($changedOrderId !== null, fn ($query) => $query->orWhere('id', $changedOrderId))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $rows = CsaShipment::query()
                ->whereIn('no_sj', $numbers)->orWhereIntegerInRaw('tracking_order_id', $orders->modelKeys())
                ->orderBy('id')->lockForUpdate()->get();

            $missingOrderIds = $rows->pluck('tracking_order_id')
                ->filter()
                ->reject(fn (mixed $id): bool => $orders->has($id))
                ->unique()
                ->values()
                ->all();

            if ($missingOrderIds !== []) {
                TrackingOrder::query()->whereKey($missingOrderIds)->orderBy('id')->lockForUpdate()->get()
                    ->each(fn (TrackingOrder $order) => $orders->put($order->id, $order));
            }

            $changedOrder = $orders->get($changedOrderId);
            if ($changedOrder !== null) {
                $this->releaseStaleLinks($changedOrder, $rows->where('tracking_order_id', $changedOrderId));
            }

            return $this->reconcile($orders, $rows, $cabangScope);
        }, 3);
    }

    /**
     * @param  Collection<int, TrackingOrder>  $orders
     * @param  Collection<int, CsaShipment>  $rows
     * @return array{linked: int, unlinked: int, guessed: int}
     */
    private function reconcile(Collection $orders, Collection $rows, ?string $cabangScope): array
    {
        $stats = ['linked' => 0, 'unlinked' => 0, 'guessed' => 0];
        $rowsBySj = $rows->where('source', '!=', CsaShipment::SOURCE_SURAT_JALAN)
            ->groupBy(fn (CsaShipment $row): string => self::sjKey($row->no_sj));
        $proposals = [];
        $claims = [];

        foreach ($orders as $order) {
            if ($order->pair_locked_at !== null || $order->bukan_csa_at !== null) {
                continue;
            }

            $candidates = $rowsBySj->get(self::sjKey($order->no_sj), collect());
            $matches = $this->match($order, $candidates);
            $available = $matches->filter(fn (CsaShipment $row): bool => $row->tracking_order_id === null
                || ($row->link_source === CsaShipment::LINK_AUTO && $orders->has($row->tracking_order_id) && $orders[$row->tracking_order_id]->pair_locked_at === null));
            // Jangan menautkan separuh pasangan kembar bila baris kembarnya sudah dikunci ke surat jalan lain.
            $proposals[$order->id] = $available->count() === $matches->count() ? $available : collect();

            foreach ($proposals[$order->id] as $row) {
                $claims[$row->id] = ($claims[$row->id] ?? 0) + 1;
            }
        }

        $desired = [];
        foreach ($proposals as $orderId => $matches) {
            if ($matches->contains(fn (CsaShipment $row): bool => $claims[$row->id] > 1)
                || ! $matches->contains(fn (CsaShipment $row): bool => (float) $row->total_nominal_sj > 0)) {
                continue;
            }
            foreach ($matches as $row) {
                $desired[$row->id] = $orderId;
            }
        }

        $localRows = filled($cabangScope) ? $rows->where('target_sheet', $cabangScope) : $rows;
        $touched = [];
        $companies = [];
        foreach ($localRows as $row) {
            $owner = $orders->get($row->tracking_order_id);
            if ($owner !== null && ($owner->pair_locked_at !== null || $row->link_source === CsaShipment::LINK_ADMIN)) {
                $this->fillShipment($row, $owner);

                continue;
            }

            $orderId = $desired[$row->id] ?? null;
            if ($owner !== null && $row->link_source === CsaShipment::LINK_AUTO && $owner->id !== $orderId) {
                $this->detach($owner, $row);
                $touched[$owner->id] = true;
                $stats['unlinked']++;
            }

            if ($orderId === null) {
                continue;
            }

            if ($row->tracking_order_id !== $orderId) {
                $row->forceFill([
                    'tracking_order_id' => $orderId,
                    'link_source' => CsaShipment::LINK_AUTO,
                    'linked_at' => now(),
                    'linked_by' => null,
                ])->save();
                $stats['linked']++;
            }

            $touched[$orderId] = true;
            $companies[$orderId] = $row->badan_usaha_id;
            $this->fillShipment($row, $orders[$orderId]);
        }

        foreach ($orders as $order) {
            if ($order->pair_locked_at === null && ($cabangScope === null || isset($touched[$order->id]))) {
                $stats['guessed'] += $this->applyGuessedBadanUsaha($order, $companies[$order->id] ?? null) ? 1 : 0;
            }
        }

        return $stats;
    }

    /**
     * Baris pasangan satu surat jalan. Badan usaha surat jalan belum diketahui (atau hanya
     * tebakan): pasangan penuh harus menunjuk tepat satu badan usaha. Baris kembar yang ikut: badan usaha dan
     * tanggal kirim sama dengan pasangan penuh, dealer mirip, nominal 0 (spreadsheet yang belum diisi harganya).
     *
     * @param  Collection<int, CsaShipment>  $rows  baris dengan No SJ yang sama
     * @return Collection<int, CsaShipment>
     */
    private function match(TrackingOrder $order, Collection $rows): Collection
    {
        $knownBadanUsahaId = $this->knownBadanUsahaId($order);
        $full = $rows->filter(fn (CsaShipment $row): bool => self::isFullMatch($order, $row, $knownBadanUsahaId));
        if ($full->count() > 2 || $full->pluck('badan_usaha_id')->unique()->count() !== 1) {
            return collect();
        }

        $sale = $full->firstWhere('source', CsaShipment::SOURCE_CSA);
        if ($full->count() === 2) {
            $sheet = $full->firstWhere('source', CsaShipment::SOURCE_SPREADSHEET);

            return $sale !== null && $sheet !== null && self::isSpreadsheetCopy($sale, $sheet) ? $full : collect();
        }
        if ($sale === null) {
            return $full;
        }

        $copies = $rows->filter(fn (CsaShipment $row): bool => (float) $row->total_nominal_sj === 0.0
            && self::isSpreadsheetCopy($sale, $row) && DealerMatcher::isSameDealer($order->nama_dealer, $row->tujuan_dealer));

        // Hanya satu baris spreadsheet kosong dapat dikenali sebagai salinan penjualan ini.
        return $copies->count() > 1 ? collect() : $full->merge($copies)->values();
    }

    /**
     * Badan usaha yang dipegang saat mencocokkan: dari kurir, admin, atau foto nota. Tebakan dari data pengiriman
     * tidak dipegang, karena ditebak ulang dari data saat ini.
     */
    private function knownBadanUsahaId(TrackingOrder $order): ?int
    {
        return $order->badan_usaha_source === BadanUsaha::SOURCE_CSA_MATCH ? null : $order->badan_usaha_id;
    }

    /**
     * Buang tebakan badan usaha otomatis bila surat jalan sudah tidak lagi tertaut ke pengiriman mana pun.
     */
    private function clearGuessedBadanUsahaIfUnlinked(TrackingOrder $order): void
    {
        if ($order->badan_usaha_source !== BadanUsaha::SOURCE_CSA_MATCH || $order->linkedShipments()->exists()) {
            return;
        }

        $order->forceFill(['badan_usaha_id' => null, 'badan_usaha_source' => null]);
        $order->unsetRelation('badanUsaha');
        $order->saveQuietly();
    }

    /**
     * Badan usaha surat jalan yang belum diketahui diisi dari pasangannya; tebakan lama yang tidak lagi terbukti dibuang.
     */
    private function applyGuessedBadanUsaha(TrackingOrder $order, ?int $badanUsahaId): bool
    {
        if ($this->knownBadanUsahaId($order) !== null) {
            return false;
        }

        $wasEmpty = $order->badan_usaha_id === null;
        $order->forceFill([
            'badan_usaha_id' => $badanUsahaId,
            'badan_usaha_source' => $badanUsahaId !== null ? BadanUsaha::SOURCE_CSA_MATCH : null,
        ]);

        if ($order->isDirty()) {
            $order->unsetRelation('badanUsaha');
            $order->saveQuietly();
        }

        return $wasEmpty && $badanUsahaId !== null;
    }

    /**
     * Lepaskan isian bukti terima sebelum foreign key dikosongkan saat surat jalan dihapus.
     */
    public function detachForDeletion(TrackingOrder $order): void
    {
        CsaShipment::bulkWrite(function () use ($order): void {
            foreach ($order->linkedShipments()->orderBy('id')->lockForUpdate()->get() as $row) {
                $this->detach($order, $row);
            }
        });
    }

    /**
     * Kunci surat jalan diubah orang: tautan ke baris yang No SJ/badan usahanya tidak lagi sesuai dilepas, dan kunci
     * admin dibuka supaya surat jalan dicocokkan dari kunci barunya.
     *
     * @param  Collection<int, CsaShipment>  $linkedRows
     */
    private function releaseStaleLinks(TrackingOrder $order, Collection $linkedRows): void
    {
        foreach ($linkedRows as $shipment) {
            $isStale = self::sjKey($shipment->no_sj) !== self::sjKey($order->no_sj)
                || ($order->badan_usaha_id !== null && $shipment->badan_usaha_id !== $order->badan_usaha_id);

            if ($isStale) {
                $this->detach($order, $shipment);
            }
        }

        if ($order->pair_locked_at !== null) {
            $order->forceFill(['pair_locked_at' => null, 'pair_locked_by' => null])->saveQuietly();
        }
    }

    /**
     * Lepas hanya isian yang tercatat ditulis oleh surat jalan dan masih dimiliki pasangan ini.
     */
    private function detach(TrackingOrder $order, CsaShipment $shipment): void
    {
        if ($shipment->tracking_order_id !== $order->id) {
            return;
        }

        foreach (array_keys($shipment->sj_filled_values ?? []) as $column) {
            if ($shipment->hasSjFilledValue($column)) {
                $shipment->{$column} = null;
            }
        }

        $shipment->forceFill(['tracking_order_id' => null, 'link_source' => null, 'linked_at' => null, 'linked_by' => null, 'sj_filled_values' => null])->save();
    }

    /**
     * Isi kolom bukti terima yang masih kosong; status & tanggal diterima hanya kalau sudah ada penerimanya.
     */
    private function fillShipment(CsaShipment $shipment, TrackingOrder $order): bool
    {
        $written = [];

        foreach ($this->deliveryValues($order) as $column => $value) {
            $owned = $shipment->hasSjFilledValue($column);
            if (! $owned && (filled($shipment->{$column}) || blank($value))) {
                continue;
            }

            if (filled($value)) {
                $written[$column] = $value;
            }
            $shipment->{$column} = $value;
        }

        if ($written != ($shipment->sj_filled_values ?? [])) {
            $shipment->sj_filled_values = $written === [] ? null : $written;
        }

        return $shipment->isDirty() && $shipment->save();
    }

    /**
     * Database mencocokkan No SJ tanpa membedakan huruf besar/kecil; pengelompokan di PHP mengikutinya.
     */
    public static function sjKey(?string $noSj): string
    {
        return mb_strtoupper(trim((string) $noSj));
    }

    /**
     * Nilai bukti terima yang diisikan surat jalan ini ke Data Pengiriman pasangannya. Dipakai juga untuk mengenali
     * isian yang terlanjur ditulis surat jalan ini ke baris yang ternyata bukan pasangannya.
     *
     * @return array<string, ?string>
     */
    private function deliveryValues(TrackingOrder $order): array
    {
        $isDelivered = filled($order->nama_penerima) || filled($order->foto_penerima);

        return [
            'alamat_kirim' => $this->resolveAlamatKirim($order->alamat_dealer, $order->address),
            'nama_kota' => $this->extractCity($order->address, $order->alamat_dealer),
            'nama_ekspedisi' => 'INTERNAL',
            'status_pengiriman' => $isDelivered ? CsaShipment::STATUS_RECEIVED : null,
            'tanggal_diterima' => $isDelivered ? ($order->tanggal_pengiriman ?? $order->created_at)?->toDateString() : null,
        ];
    }

    private function resolveAlamatKirim(?string $alamatDealer, ?string $address): ?string
    {
        $dealerAddr = filled($alamatDealer) ? trim((string) preg_replace('/\s+/u', ' ', (string) $alamatDealer)) : '';
        $gpsAddr = filled($address) ? trim((string) preg_replace('/\s+/u', ' ', (string) $address)) : '';

        if ($dealerAddr === '' && $gpsAddr === '') {
            return null;
        }

        if ($dealerAddr === '') {
            return $gpsAddr;
        }

        if ($gpsAddr === '') {
            return $dealerAddr;
        }

        $lowerDealer = mb_strtolower($dealerAddr);
        $lowerGps = mb_strtolower($gpsAddr);

        if (str_contains($lowerGps, $lowerDealer)) {
            return $gpsAddr;
        }

        if (str_contains($lowerDealer, $lowerGps)) {
            return $dealerAddr;
        }

        // Bila alamat dealer di nota singkat (mis. "Cisoka", "Plumbon", "BEC"), gabungkan dengan alamat lengkap GPS
        if (mb_strlen($dealerAddr) < 35 || mb_strlen($gpsAddr) > mb_strlen($dealerAddr) + 15) {
            return "{$dealerAddr} — {$gpsAddr}";
        }

        return $dealerAddr;
    }

    private function extractCity(?string ...$texts): ?string
    {
        $provinceStop = 'JAWA|SUMATERA|SUMATRA|KALIMANTAN|SULAWESI|BALI|BANTEN|LAMPUNG|RIAU|KEPULAUAN|ACEH|JAMBI|BENGKULU|MALUKU|PAPUA|NUSA|GORONTALO|DI\s|DKI\s|WEST|EAST|CENTRAL|SOUTH|NORTH|INDONESIA';

        foreach ($texts as $raw) {
            $upper = strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $raw)));
            if ($upper === '') {
                continue;
            }

            if (preg_match('/(?:,\s*|\b)(?:KABUPATEN|KAB\.?)\s+([A-Z][A-Z\s]+?)(?=,|\s+\d{5}|$|\s+(?:'.$provinceStop.'))/', $upper, $m) === 1) {
                return 'KAB. '.trim($m[1]);
            }

            if (preg_match('/(?:,\s*|\b)KOTA\s+(?:ADMINISTRASI\s+|ADM\.?\s+)?([A-Z][A-Z\s]+?)(?=,|\s+\d{5}|$|\s+(?:'.$provinceStop.'))/', $upper, $m) === 1) {
                return trim($m[1]);
            }

            if (preg_match('/(?:,\s*|\b)([A-Z][A-Z\s]{2,}?)\s+CITY(?=,|$)/', $upper, $m) === 1) {
                return trim($m[1]);
            }

            if (preg_match('/(?:,\s*|\b)([A-Z][A-Z\s]{2,}?)\s+REGENCY(?=,|$)/', $upper, $m) === 1) {
                return 'KAB. '.trim($m[1]);
            }
        }

        return null;
    }
}
