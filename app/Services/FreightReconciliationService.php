<?php

namespace App\Services;

use App\Models\CsaShipment;
use App\Models\Expedition;
use App\Models\ExpeditionRateCard;
use App\Models\FreightInvoice;
use App\Models\FreightInvoiceItem;
use App\Support\Rupiah;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class FreightReconciliationService
{
    /**
     * Penulisan kota tujuan di invoice ekspedisi yang berbeda dengan Tarif Kontrak.
     *
     * @var array<string, string>
     */
    private const DESTINATION_ALIASES = [
        'JOGYAKARTA' => 'YOGYAKARTA',
        'JOGJAKARTA' => 'YOGYAKARTA',
        'JOGJA' => 'YOGYAKARTA',
        // Nama lama Makassar yang masih dipakai invoice 21 Express
        'UJUNG PANDANG' => 'MAKASSAR',
        'UJUNGPANDANG' => 'MAKASSAR',
    ];

    /**
     * Nilai placeholder pada kolom resi/SJ yang tidak boleh dipakai sebagai kunci pencocokan Data Pengiriman.
     *
     * @var list<string>
     */
    private const PLACEHOLDER_IDENTIFIERS = [
        '', '-', '0', 'MANUAL', 'DOKUMEN', 'DOKUEMN', 'BATCH 1', 'BATCH 2', 'BATCH1', 'BATCH2', 'N/A', 'NA', 'NULL', 'NAN',
    ];

    public function __construct(private XlsxReader $reader = new XlsxReader) {}

    /**
     * Cek setiap baris invoice ekspedisi terhadap Tarif Kontrak ekspedisi tersebut (yang juga dipakai menu Cek Tarif).
     * Asal pengiriman diambil dari kolom asal di invoice kalau ada, selain itu dari Kota Asal yang dipilih saat upload.
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     */
    public function reconcile(FreightInvoice $invoice, array $rawItems): FreightInvoice
    {
        return DB::transaction(function () use ($invoice, $rawItems) {
            // Persetujuan manual admin tetap berlaku saat audit ulang
            $manualApprovals = $invoice->items()->whereNotNull('manual_approved_at')->get()->keyBy('no_resi_awb');

            // Delete previous items if re-auditing
            $invoice->items()->delete();

            $invoiceOrigins = $invoice->originCities();
            $rateContext = $this->loadRateCardContext($invoice->expedition_id, $rawItems, $invoiceOrigins);
            $rateCards = $rateContext['index'];
            $origins = $rateContext['origins'];
            $resolvedInvoiceOrigins = $this->resolveOrigins($invoiceOrigins, $origins);
            $expedition = $invoice->expedition;

            // Pre-load Data Pengiriman (csa_shipments) dalam batch query untuk pencocokan resi, SJ, & smart fallback
            $shipmentsByResi = $this->loadShipmentsByResi($rawItems);
            $shipmentsBySj = $this->loadShipmentsBySj($rawItems);
            $fallbackShipments = $this->loadFallbackShipments($rawItems, $invoice, $origins);

            // Pre-load previously approved resi numbers to catch duplicate invoicing
            $previousResi = FreightInvoiceItem::where('freight_invoice_id', '!=', $invoice->id)
                ->whereHas('invoice', fn ($q) => $q->whereIn('status', ['approved', 'paid']))
                ->pluck('freight_invoice_id', 'no_resi_awb')
                ->toArray();

            $itemsToInsert = [];
            $now = now();

            foreach ($rawItems as $item) {
                $noResi = $this->reader->normalizeIdentifier((string) ($item['no_resi_awb'] ?? ''));
                $noSj = $this->reader->normalizeIdentifier((string) ($item['no_sj'] ?? ''));
                $billedWeight = (float) ($item['billed_weight'] ?? 1.0);
                $grossWeight = (float) ($item['gross_weight'] ?? 0.0);
                $billedRate = (float) ($item['billed_rate'] ?? 0.0);
                $billedInsurance = (float) ($item['billed_insurance'] ?? 0.0);
                $billedTotal = (float) ($item['billed_total'] ?? 0.0);
                $billedService = strtoupper(trim((string) ($item['service_type'] ?? '')));
                $service = $this->normalizeService($billedService);

                if ($billedTotal <= 0 && $billedRate > 0) {
                    $billedTotal = ($billedWeight * $billedRate) + $billedInsurance;
                } elseif ($billedTotal > 0 && $billedInsurance > 0 && $billedRate > 0 && $billedWeight > 0
                    && abs($billedTotal - ($billedWeight * $billedRate)) < 1.0) {
                    // Pada template tertentu (mis. Sentral Cargo), kolom "Total" hanya berisi ongkir di luar kolom "Asuransi"
                    $billedTotal = round($billedTotal + $billedInsurance, 2);
                } elseif ($billedRate <= 0 && $billedTotal > 0 && $billedWeight > 0) {
                    $billedRate = round(($billedTotal - $billedInsurance) / $billedWeight, 2);
                }

                $auditStatus = 'matched';
                $auditNotes = [];
                // Berat timbang ekspedisi (gross) di invoice
                $actualWeight = $grossWeight > 0 ? $grossWeight : null;
                $expectedTotal = $billedTotal;
                $agreedRate = 0.0;
                $matchedMinKg = 1.0;
                $itemOrigin = $this->resolveOrigin([$item['origin_depo'] ?? ''], $origins);
                $candidateOrigins = $itemOrigin !== null ? [$itemOrigin] : $resolvedInvoiceOrigins;
                $originDepo = $candidateOrigins[0] ?? null;

                // 1. DUPLICATE CHECK & CEK TARIF KONTRAK
                if (! empty($noResi) && isset($previousResi[$noResi])) {
                    $auditStatus = 'duplicate';
                    $auditNotes[] = "Resi sudah pernah ditagihkan pada Faktur #{$previousResi[$noResi]}";
                    $expectedTotal = 0.0;
                } else {
                    $destinations = $this->destinationKeys([
                        $item['destination_district'] ?? '',
                        $item['destination_city'] ?? '',
                    ]);
                    $destinationLabel = $destinations[0] ?? '-';
                    $billedShipping = max(0.0, $billedTotal - $billedInsurance);
                    $rateMatch = $this->findRateCardForOrigins($rateCards, $candidateOrigins, $destinations, $service, $billedWeight, $billedShipping);
                    $rateCard = $rateMatch['card'] ?? null;
                    if ($rateMatch !== null) {
                        $originDepo = $rateMatch['origin'];
                    }

                    if ($rateCard) {
                        $agreedRate = (float) $rateCard->rate_per_kg;
                        $matchedMinKg = max(1.0, (float) $rateCard->min_kg);
                        $hasWeightIssue = false;
                        $chargeWeight = $billedWeight;

                        if ($rateCard->pricing_type === ExpeditionRateCard::PRICING_FLAT) {
                            $contractFlatCost = round($agreedRate, 2);
                            $hasRateIssue = $billedShipping > $contractFlatCost + 0.5;

                            if ($hasRateIssue) {
                                $auditNotes[] = 'Tarif Flat Melebihi Kontrak: Ditagih Rp '.$this->rupiah($billedShipping).' vs Tarif Flat Kontrak Rp '.$this->rupiah($contractFlatCost).' (+Rp '.$this->rupiah($billedShipping - $contractFlatCost).')';
                            } elseif ($billedShipping < $contractFlatCost - 0.5) {
                                $auditNotes[] = 'Lebih murah dari Tarif Flat Kontrak (Rp '.$this->rupiah($contractFlatCost).')';
                            } else {
                                $auditNotes[] = 'Tarif Flat Kontrak: Rp '.$this->rupiah($contractFlatCost);
                            }

                            $auditStatus = $hasRateIssue ? 'discrepancy_rate' : 'matched';

                            if ($auditStatus !== 'matched') {
                                $expectedTotal = min($billedTotal, round($contractFlatCost + $billedInsurance, 2));
                            }
                        } else {
                            if ($grossWeight > 0) {
                                // Berat ditagih = berat timbang dibulatkan ke atas, minimal min. kg di Tarif Kontrak
                                $expectedWeight = max(ceil(round($grossWeight, 2)), (float) $rateCard->min_kg);

                                if ($billedWeight > $expectedWeight + 0.5) {
                                    $hasWeightIssue = true;
                                    $chargeWeight = $expectedWeight;
                                    $auditNotes[] = "Berat Lebih: Ditagih {$this->kg($billedWeight)} kg vs seharusnya {$this->kg($expectedWeight)} kg (timbang {$this->kg($grossWeight)} kg, min. {$this->kg((float) $rateCard->min_kg)} kg)";
                                }
                            }

                            // Bandingkan ongkir dengan minimal tagihan kontrak (mis. paket flat 1–2 kg Rp 7.000 vs min 3 kg Rp 9.900 tetap Sesuai)
                            $contractMinCost = round(max($chargeWeight, $matchedMinKg) * $agreedRate, 2);
                            $hasRateIssue = $billedRate > 0
                                && $billedRate > $agreedRate + 0.5
                                && $billedShipping > $contractMinCost + 0.5;

                            if ($hasRateIssue) {
                                $auditNotes[] = 'Tarif Melebihi Kontrak: Ditagih Rp '.$this->rupiah($billedRate).'/kg vs Tarif Kontrak Rp '.$this->rupiah($agreedRate).'/kg (+Rp '.$this->rupiah($billedRate - $agreedRate).'/kg)';
                            } elseif ($billedRate > 0 && $billedRate < $agreedRate - 0.5) {
                                $auditNotes[] = 'Lebih murah dari Tarif Kontrak (Rp '.$this->rupiah($agreedRate).'/kg)';
                            } elseif ($billedRate > $agreedRate + 0.5 && $billedShipping <= $contractMinCost + 0.5) {
                                $auditNotes[] = "Sesuai: ongkir Rp {$this->rupiah($billedShipping)} tidak melebihi minimal kontrak ({$this->kg(max($chargeWeight, $matchedMinKg))} kg × Rp {$this->rupiah($agreedRate)} = Rp {$this->rupiah($contractMinCost)})";
                            }

                            $auditStatus = match (true) {
                                $hasWeightIssue && $hasRateIssue => 'discrepancy_both',
                                $hasWeightIssue => 'discrepancy_weight',
                                $hasRateIssue => 'discrepancy_rate',
                                default => 'matched',
                            };

                            // Sesuai berarti dibayar penuh; yang bermasalah dihitung ulang dengan Tarif Kontrak
                            if ($auditStatus !== 'matched') {
                                $contractTotal = round($chargeWeight * ($billedRate > 0 ? min($billedRate, $agreedRate) : $agreedRate) + $billedInsurance, 2);
                                $expectedTotal = min($billedTotal, $contractTotal);
                            }
                        }
                    } elseif ($service !== null && $service !== 'DARAT'
                        && ($daratMatch = $this->findRateCardForOrigins($rateCards, $candidateOrigins, $destinations, 'DARAT', $billedWeight, $billedShipping)) !== null) {
                        // Layanan yang ditagih (mis. ECO/UDARA) belum ada tarifnya: bandingkan dengan tarif DARAT rute yang sama
                        $originDepo = $daratMatch['origin'];
                        $darat = $daratMatch['card'];
                        $agreedRate = (float) $darat->rate_per_kg;
                        $matchedMinKg = max(1.0, (float) $darat->min_kg);
                        $daratWeight = max($grossWeight > 0 ? ceil(round($grossWeight, 2)) : $billedWeight, (float) $darat->min_kg);
                        $daratCost = $darat->pricing_type === ExpeditionRateCard::PRICING_FLAT
                            ? round($agreedRate, 2)
                            : round($daratWeight * $agreedRate, 2);

                        if ($billedTotal - $billedInsurance <= $daratCost + 0.5) {
                            $auditStatus = 'matched';
                            $auditNotes[] = "Tarif {$billedService} {$originDepo} → {$destinationLabel} belum ada di Tarif Kontrak; tagihan tidak lebih mahal dari DARAT ({$this->kg($daratWeight)} kg × Rp {$this->rupiah($agreedRate)} = Rp {$this->rupiah($daratCost)})";
                        } else {
                            $auditStatus = 'revisi_darat';
                            $auditNotes[] = "Tarif {$billedService} {$originDepo} → {$destinationLabel} belum ada di Tarif Kontrak; lebih murah pakai DARAT: {$this->kg($daratWeight)} kg × Rp {$this->rupiah($agreedRate)} = Rp {$this->rupiah($daratCost)}";
                            $expectedTotal = min($billedTotal, $daratCost + $billedInsurance);
                        }
                    } else {
                        // Belum bisa dinilai (bukan koreksi): dihitung terpisah sebagai "belum terverifikasi"
                        $auditStatus = 'missing_rate';
                        $routeOrigin = $candidateOrigins !== [] ? implode(' / ', $candidateOrigins) : '(kota asal belum dipilih)';
                        $route = $routeOrigin.' → '.$destinationLabel.($service ? " ({$service})" : '');
                        $auditNotes[] = "Tarif Kontrak untuk rute {$route} belum terdaftar";
                        $expectedTotal = 0.0;
                    }
                }

                // 2. COCOKKAN KE DATA PENGIRIMAN (Update Pengiriman All Depo / csa_shipments)
                $resolvedOrigin = $originDepo ?? (($item['origin_depo'] ?? '') ?: ($invoiceOrigins[0] ?? null));
                $shipmentMatch = $this->matchAndSummarizeShipment(
                    noResi: $noResi,
                    noSj: $noSj,
                    originDepo: $resolvedOrigin,
                    item: $item,
                    expedition: $expedition,
                    shipmentsByResi: $shipmentsByResi,
                    shipmentsBySj: $shipmentsBySj,
                    fallbackShipments: $fallbackShipments,
                );

                $shipmentMatchStatus = 'unmatched';
                $shipmentMatchedBy = $shipmentMatch['matched_by'];
                $shipmentWeight = $shipmentMatch['weight'];

                if ($shipmentMatch['csa_shipment_id'] !== null) {
                    $hasExpeditionIssue = false;
                    $warehouseExp = trim((string) ($shipmentMatch['nama_ekspedisi'] ?? ''));

                    if ($expedition !== null && $warehouseExp !== '' && ! $this->expeditionMatches($expedition, $warehouseExp)) {
                        $hasExpeditionIssue = true;
                    }

                    if ($hasExpeditionIssue) {
                        $shipmentMatchStatus = 'expedition_mismatch';
                        $auditNotes[] = "Beda Ekspedisi: tagihan {$expedition->name} vs data gudang {$warehouseExp}";
                    } elseif ($shipmentWeight !== null && $shipmentWeight > 0) {
                        $expectedWarehouseWeight = max(ceil(round($shipmentWeight, 2)), $matchedMinKg);

                        if ($billedWeight > $expectedWarehouseWeight + 0.5) {
                            $shipmentMatchStatus = 'weight_mismatch';
                            $auditNotes[] = "Berat vs Data Pengiriman: ditagih {$this->kg($billedWeight)} kg vs gudang {$this->kg($shipmentWeight)} kg";
                        } else {
                            $shipmentMatchStatus = 'matched';
                        }
                    } else {
                        $shipmentMatchStatus = 'matched';
                    }

                    if ($shipmentMatchedBy === 'dealer_date' && filled($shipmentMatch['tujuan_dealer'])) {
                        $auditNotes[] = "Cocok via Toko [{$shipmentMatch['tujuan_dealer']}]";
                    }
                }

                $finalNoSj = $shipmentMatch['no_sj'] ?: ($noSj ?: null);
                $finalBadanUsaha = $shipmentMatch['badan_usaha'] ?: (($item['invoice_badan_usaha'] ?? '') ?: null);
                $finalReffNote = $shipmentMatch['reff_note'] ?: (($item['invoice_reff_note'] ?? '') ?: null);
                $finalBrand = $shipmentMatch['brand'] ?: (($item['invoice_brand'] ?? '') ?: null);
                $finalNominalSj = $shipmentMatch['nominal_sj'] > 0
                    ? $shipmentMatch['nominal_sj']
                    : (float) ($item['invoice_nominal_sj'] ?? 0.0);

                $discrepancyAmount = $auditStatus === 'missing_rate' ? 0.0 : round(max(0, $billedTotal - $expectedTotal), 2);
                $resiKey = $noResi ?: ($noSj ?: '-');
                $manual = $manualApprovals->get($resiKey);

                $destDistrict = trim((string) ($item['destination_district'] ?? ''));
                $destCity = trim((string) ($item['destination_city'] ?? ''));
                $storedDestination = ($destDistrict !== '' && $destCity !== '' && strtoupper($destDistrict) !== strtoupper($destCity))
                    ? "{$destDistrict}, {$destCity}"
                    : ($destCity ?: ($destDistrict ?: null));

                $itemsToInsert[] = [
                    'freight_invoice_id' => $invoice->id,
                    'csa_shipment_id' => $shipmentMatch['csa_shipment_id'],
                    'no_resi_awb' => $resiKey,
                    'no_sj' => $finalNoSj,
                    'shipment_badan_usaha' => $finalBadanUsaha,
                    'shipment_reff_note' => $finalReffNote,
                    'shipment_brand' => $finalBrand,
                    'shipment_nominal_sj' => $finalNominalSj,
                    'origin_depo' => $originDepo ?? (($item['origin_depo'] ?? '') ?: null),
                    'destination_city' => $storedDestination,
                    'service_type' => $billedService ?: null,
                    'billed_weight' => $billedWeight,
                    'actual_weight' => $actualWeight,
                    'shipment_weight' => $shipmentWeight,
                    'weight_discrepancy' => $actualWeight !== null ? round($billedWeight - $actualWeight, 2) : 0.0,
                    'billed_rate' => $billedRate,
                    'agreed_rate' => $agreedRate,
                    'billed_insurance' => $billedInsurance,
                    'agreed_insurance' => 0.0,
                    'billed_total' => $billedTotal,
                    'expected_total' => $expectedTotal,
                    'discrepancy_amount' => $discrepancyAmount,
                    'audit_status' => $auditStatus,
                    'shipment_match_status' => $shipmentMatchStatus,
                    'shipment_matched_by' => $shipmentMatchedBy,
                    'audit_notes' => implode(' | ', $auditNotes),
                    'manual_approved_amount' => $manual?->manual_approved_amount,
                    'manual_note' => $manual?->manual_note,
                    'manual_approved_by' => $manual?->manual_approved_by,
                    'manual_approved_at' => $manual?->manual_approved_at,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            // Batch insert items in chunks of 500
            foreach (array_chunk($itemsToInsert, 500) as $chunk) {
                DB::table('freight_invoice_items')->insert($chunk);
            }

            $this->refreshTotals($invoice, 'audited');

            return $invoice->fresh(['items']);
        });
    }

    /**
     * Hitung ulang ringkasan invoice dari baris-barisnya (dipakai setelah audit maupun setelah persetujuan manual).
     * Tagihan yang tarif rutenya belum ada di Tarif Kontrak dipisah sebagai "belum terverifikasi", bukan koreksi.
     */
    public function refreshTotals(FreightInvoice $invoice, ?string $status = null): FreightInvoice
    {
        $items = $invoice->items()->get();

        $invoice->update(array_filter([
            'total_billed_amount' => round($items->sum(fn (FreightInvoiceItem $item): float => (float) $item->billed_total), 2),
            'total_approved_amount' => round($items->sum(fn (FreightInvoiceItem $item): float => $item->approvedAmount()), 2),
            'total_discrepancy_amount' => round($items->sum(fn (FreightInvoiceItem $item): float => $item->correctionAmount()), 2),
            'total_unverified_amount' => round($items->filter->isUnverified()->sum(fn (FreightInvoiceItem $item): float => (float) $item->billed_total), 2),
            'total_items_count' => $items->count(),
            'matched_count' => $items->filter(fn (FreightInvoiceItem $item): bool => $item->isManuallyApproved() || $item->audit_status === 'matched')->count(),
            'unrecognized_count' => $items->filter->isUnverified()->count(),
            'duplicate_count' => $items->filter(fn (FreightInvoiceItem $item): bool => ! $item->isManuallyApproved() && $item->audit_status === 'duplicate')->count(),
            'discrepancy_count' => $items->filter(fn (FreightInvoiceItem $item): bool => ! $item->isManuallyApproved()
                && ! $item->isUnverified() && ! in_array($item->audit_status, ['matched', 'duplicate'], true))->count(),
            'status' => $status,
        ], fn ($value): bool => $value !== null));

        return $invoice;
    }

    /**
     * Parse Excel/CSV file from expedition invoice and convert into structured array.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseInvoiceFile(string $filePath): array
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        if ($extension === 'csv' || $extension === 'txt') {
            return $this->parseCsv($filePath);
        }

        if ($extension === 'xlsx') {
            return $this->parseXlsx($filePath);
        }

        throw new Exception("Format file [{$extension}] tidak didukung. Harap unggah file .xlsx atau .csv");
    }

    /**
     * Parse CSV invoice file.
     */
    protected function parseCsv(string $filePath): array
    {
        $rows = [];
        if (($handle = fopen($filePath, 'r')) !== false) {
            $header = null;
            $isNextRowSubheader = false;
            while (($data = fgetcsv($handle, 2000, ',')) !== false) {
                $joined = strtolower(implode(' ', $data));
                if ($this->textLooksLikeInvoiceHeader($joined)) {
                    $header = array_values($this->normalizeHeaderColumns($data));
                    $isNextRowSubheader = true;

                    continue;
                }

                if (! $header) {
                    continue;
                }

                if ($isNextRowSubheader) {
                    $isNextRowSubheader = false;
                    $hasDataIndicator = false;
                    foreach ($data as $v) {
                        if (is_numeric($v) && (float) $v > 100) {
                            $hasDataIndicator = true;
                            break;
                        }
                    }

                    if (! $hasDataIndicator && (str_contains($joined, 'penerima') || str_contains($joined, 'kota') || str_contains($joined, 'kg') || str_contains($joined, 'kilo'))) {
                        $subMap = array_values($this->normalizeHeaderColumns($data));
                        foreach ($subMap as $col => $name) {
                            $currentField = $this->fieldForHeader($header[$col] ?? '');
                            $subField = $this->fieldForHeader($name);

                            if ($currentField === null || ($currentField === 'destination_city' && $subField === 'recipient_name')) {
                                $header[$col] = $name;
                            } elseif ($subField === 'destination_city' && empty($header[$col])) {
                                $header[$col] = $name;
                            }
                        }

                        continue;
                    }
                }

                $firstNonEmpty = strtolower(trim((string) (collect($data)->first(fn ($val) => trim((string) $val) !== '') ?? '')));
                $row = array_combine($header, array_pad($data, count($header), ''));
                $normalized = $this->mapNormalizedFields($row);

                if ($this->isSummaryOrFooterRow($firstNonEmpty, $normalized)) {
                    continue;
                }

                if ($normalized['no_resi_awb'] !== '' || $normalized['no_sj'] !== '' || $normalized['destination_city'] !== '') {
                    $rows[] = $normalized;
                }
            }
            fclose($handle);
        }

        return $rows;
    }

    /**
     * Parse XLSX invoice file using ZipArchive and XMLReader.
     */
    protected function parseXlsx(string $filePath): array
    {
        $sharedStrings = $this->reader->sharedStrings($filePath);
        $sheets = $this->reader->sheets($filePath);
        $invoiceSheets = [];

        foreach ($sheets as $sheetName => $sheetPath) {
            if ($this->sheetLooksLikeInvoice($filePath, $sheetPath, $sharedStrings)) {
                $invoiceSheets[$sheetName] = $sheetPath;
            }
        }

        if ($invoiceSheets === []) {
            throw new Exception('Tidak menemukan sheet invoice ekspedisi pada file Excel');
        }

        $parsedSheets = [];

        foreach ($invoiceSheets as $sheetName => $invoiceSheet) {
            $headerMap = [];
            $isNextRowSubheader = false;
            $sheetRows = [];

            foreach ($this->reader->iterateRows($filePath, $invoiceSheet, $sharedStrings) as $cells) {
                unset($cells['_row']);

                if ($headerMap === []) {
                    $joined = strtolower(implode(' ', $cells));

                    if ($this->textLooksLikeInvoiceHeader($joined)) {
                        $headerMap = $this->normalizeHeaderColumns($cells);
                        $isNextRowSubheader = true;
                    }

                    continue;
                }

                if ($isNextRowSubheader) {
                    $isNextRowSubheader = false;

                    $hasDataIndicator = false;
                    foreach ($cells as $v) {
                        if (is_numeric($v) && (float) $v > 100) {
                            $hasDataIndicator = true;
                            break;
                        }
                    }

                    if (! $hasDataIndicator) {
                        $joined = strtolower(implode(' ', $cells));
                        if (str_contains($joined, 'penerima') || str_contains($joined, 'kota') || str_contains($joined, 'kg') || str_contains($joined, 'kilo')) {
                            $subMap = $this->normalizeHeaderColumns($cells);
                            foreach ($subMap as $col => $name) {
                                $currentField = $this->fieldForHeader($headerMap[$col] ?? '');
                                $subField = $this->fieldForHeader($name);

                                if ($currentField === null || ($currentField === 'destination_city' && $subField === 'recipient_name')) {
                                    $headerMap[$col] = $name;
                                } elseif ($subField === 'destination_city' && empty($headerMap[$col])) {
                                    $headerMap[$col] = $name;
                                }
                            }

                            continue;
                        }
                    }
                }

                $firstNonEmpty = strtolower(trim((string) (collect($cells)->first(fn ($val) => trim((string) $val) !== '') ?? '')));
                $mappedRow = [];

                foreach ($cells as $column => $value) {
                    $field = $headerMap[$column] ?? $column;
                    $mappedRow[$field] = $value;
                }

                $normalized = $this->mapNormalizedFields($mappedRow);

                if ($this->isSummaryOrFooterRow($firstNonEmpty, $normalized)) {
                    continue;
                }

                if ($normalized['no_resi_awb'] !== '' || $normalized['no_sj'] !== '') {
                    $sheetRows[] = $normalized;
                }
            }

            if ($sheetRows !== []) {
                $parsedSheets[] = ['name' => (string) $sheetName, 'rows' => $sheetRows];
            }
        }

        return $this->mergeParsedSheets($parsedSheets);
    }

    /**
     * Gabungkan baris dari beberapa sheet invoice tanpa menggandakan resi bila workbook memuat sheet revisi
     * (mis. sheet "ALL" + sheet "RV12112026" untuk daftar resi yang sama).
     *
     * @param  list<array{name: string, rows: list<array<string, mixed>>}>  $parsedSheets
     * @return list<array<string, mixed>>
     */
    protected function mergeParsedSheets(array $parsedSheets): array
    {
        if (count($parsedSheets) <= 1) {
            return $parsedSheets[0]['rows'] ?? [];
        }

        $allRows = [];
        $seenResis = [];

        foreach ($parsedSheets as $sheet) {
            $sheetResis = [];

            foreach ($sheet['rows'] as $row) {
                $resi = $this->upper((string) ($row['no_resi_awb'] ?? ''));
                if ($this->isValidIdentifier($resi)) {
                    $sheetResis[$resi] = true;
                }
            }

            if ($seenResis !== [] && $sheetResis !== []) {
                $overlapCount = count(array_intersect_key($sheetResis, $seenResis));

                if (($overlapCount / count($sheetResis)) >= 0.5) {
                    $isRevisionSheet = (bool) preg_match('/(^|[\s_\-])(rv\d*|rev\d*|revisi|final|fix)\b/i', $sheet['name']);

                    if ($isRevisionSheet || $overlapCount === count($sheetResis)) {
                        // Sheet revisi menggantikan baris resi yang sama dari sheet sebelumnya
                        $allRows = array_values(array_filter(
                            $allRows,
                            fn (array $row): bool => ! isset($sheetResis[$this->upper((string) ($row['no_resi_awb'] ?? ''))]),
                        ));
                    } else {
                        // Sheet rekap/duplikat parsial: hanya tambahkan resi yang belum terbaca
                        $sheet['rows'] = array_values(array_filter(
                            $sheet['rows'],
                            fn (array $row): bool => ! isset($seenResis[$this->upper((string) ($row['no_resi_awb'] ?? ''))]),
                        ));
                    }
                }
            }

            foreach ($sheet['rows'] as $row) {
                $allRows[] = $row;
                $resi = $this->upper((string) ($row['no_resi_awb'] ?? ''));
                if ($this->isValidIdentifier($resi)) {
                    $seenResis[$resi] = true;
                }
            }
        }

        return $allRows;
    }

    /**
     * Lewati baris void, footer ringkasan tagihan (Total, PPN, Stamp Fee, Summary Amount, COD Billing, dsb.),
     * serta baris catatan teks tanpa data pengiriman.
     *
     * @param  array<string, mixed>  $normalized
     */
    protected function isSummaryOrFooterRow(string $firstNonEmpty, array $normalized): bool
    {
        if (strtoupper(trim((string) ($normalized['void_status'] ?? ''))) === 'VOID') {
            return true;
        }

        $exactSkip = [
            'total', 'grand total', 'sub total', 'subtotal', 'ppn', 'terbilang',
            'summary amount', 'cod billing', 'cod amount', 'cod fee', 'vat-cod fee',
            'shipping billing', 'shipping', 'diskon shipping', 'insurance', 'return',
            'stamp fee', 'invoice amount', 'different', 'yang tidak sesuai',
        ];

        $prefixSkip = [
            'total', 'ppn', 'grand total', 'terbilang', 'cod ', 'vat-cod',
            'pph23', 'pph ', 'shipping invoice', 'diskon ', 'stamp fee', 'invoice amount', 'summary',
        ];

        $resiLower = strtolower(trim((string) ($normalized['no_resi_awb'] ?? '')));

        foreach ([$firstNonEmpty, $resiLower] as $candidate) {
            if ($candidate === '') {
                continue;
            }

            if (in_array($candidate, $exactSkip, true)) {
                return true;
            }

            foreach ($prefixSkip as $prefix) {
                if (str_starts_with($candidate, $prefix)) {
                    return true;
                }
            }

            if (str_contains($candidate, 'info pembayaran') || str_contains($candidate, 'yang tidak sesuai')) {
                return true;
            }
        }

        // Baris catatan/prosa tanpa kota asal, tujuan, SJ, dan tanpa angka di kolom resi
        if ($normalized['destination_city'] === ''
            && $normalized['origin_depo'] === ''
            && $normalized['no_sj'] === ''
            && ! preg_match('/\d/', (string) ($normalized['no_resi_awb'] ?? ''))) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<int, string>  $sharedStrings
     */
    protected function sheetLooksLikeInvoice(string $filePath, string $sheetPath, array $sharedStrings): bool
    {
        $seen = 0;

        foreach ($this->reader->iterateRows($filePath, $sheetPath, $sharedStrings) as $cells) {
            $seen++;

            if ($this->textLooksLikeInvoiceHeader(strtolower(implode(' ', $cells)))) {
                return true;
            }

            if ($seen >= 40) {
                break;
            }
        }

        return false;
    }

    protected function textLooksLikeInvoiceHeader(string $joined): bool
    {
        if (str_contains($joined, 'pricelist')) {
            return false;
        }

        $hasWaybill = str_contains($joined, 'waybill');
        $isDepotLog = ! $hasWaybill && str_contains($joined, 'nomor sj')
            && (str_contains($joined, 'depo') || str_contains($joined, 'berat'));

        if ($isDepotLog) {
            return false;
        }

        if (str_contains($joined, 'shipment')
            || str_contains($joined, 'tariff')
            || str_contains($joined, 'tarif')
            || str_contains($joined, 'chargeable')
            || str_contains($joined, 'ongkir')
            || str_contains($joined, 'waybill')
            || (str_contains($joined, 'resi') && str_contains($joined, 'biaya'))
            || (str_contains($joined, 'tujuan') && str_contains($joined, 'tagihan'))) {
            return true;
        }

        $hasIdentifier = str_contains($joined, 'awb')
            || str_contains($joined, 'abill')
            || str_contains($joined, 'waybill')
            || str_contains($joined, 'resi')
            || str_contains($joined, 'connote')
            || str_contains($joined, 'surat jalan')
            || str_contains($joined, 'no sj')
            || str_contains($joined, 'nomor sj');

        $hasPricingOrWeight = str_contains($joined, 'harga')
            || str_contains($joined, 'jumlah')
            || str_contains($joined, 'biaya')
            || str_contains($joined, 'tagihan')
            || str_contains($joined, 'tarif')
            || str_contains($joined, 'tariff')
            || str_contains($joined, 'ongkir')
            || str_contains($joined, 'berat')
            || str_contains($joined, 'koli')
            || str_contains($joined, 'colly');

        return $hasIdentifier && $hasPricingOrWeight;
    }

    /**
     * Normalkan nama kolom header dan bedakan kolom kembar seperti "KOTA" setelah "PENERIMA" (kota tujuan)
     * vs "KOTA" setelah "PENGIRIM" (kota asal) supaya tidak saling menimpa.
     *
     * @param  array<int|string, mixed>  $cells
     * @return array<int|string, string>
     */
    protected function normalizeHeaderColumns(array $cells): array
    {
        $headerMap = [];
        $used = [];
        $previousHeader = '';

        foreach ($cells as $column => $name) {
            $normalized = strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $name)));

            if ($normalized === 'kota' || $normalized === 'city') {
                if (str_contains($previousHeader, 'pengirim') || str_contains($previousHeader, 'sender') || str_contains($previousHeader, 'shipper') || str_contains($previousHeader, 'asal')) {
                    $normalized = 'kota asal';
                } elseif (str_contains($previousHeader, 'penerima') || str_contains($previousHeader, 'receiver') || str_contains($previousHeader, 'consignee') || str_contains($previousHeader, 'tujuan')) {
                    $normalized = 'kota tujuan';
                }
            }

            if ($normalized !== '') {
                $previousHeader = $normalized;
            }

            $key = $normalized;
            if ($key !== '' && isset($used[$key])) {
                $suffix = 2;
                while (isset($used[$key.'_'.$suffix])) {
                    $suffix++;
                }
                $key .= '_'.$suffix;
            }

            if ($key !== '') {
                $used[$key] = true;
            }

            $headerMap[$column] = $key;
        }

        return $headerMap;
    }

    /**
     * Map flexible headers to standard reconciliation fields.
     */
    protected function mapNormalizedFields(array $row): array
    {
        $res = [
            'no_resi_awb' => '',
            'no_sj' => '',
            'shipment_date' => null,
            'recipient_name' => '',
            'origin_depo' => '',
            'destination_district' => '',
            'destination_city' => '',
            'service_type' => '',
            'gross_weight' => 0.0,
            'billed_weight' => 1.0,
            'billed_rate' => 0.0,
            'billed_insurance' => 0.0,
            'billed_total' => 0.0,
            'invoice_badan_usaha' => '',
            'invoice_reff_note' => '',
            'invoice_brand' => '',
            'invoice_nominal_sj' => 0.0,
            'void_status' => '',
        ];

        $filled = [];
        $koli = 0.0;
        $senderFallback = '';

        foreach ($row as $key => $val) {
            $field = $this->fieldForHeader((string) $key);
            $v = trim((string) $val);

            // Kolom pertama yang cocok dipakai, kecuali total: kolom total paling kanan adalah total akhir tagihan
            if ($field === null || $v === '' || (isset($filled[$field]) && $field !== 'billed_total')) {
                continue;
            }

            if ($field === 'sender_name') {
                if ($senderFallback === '') {
                    $senderFallback = $v;
                }
                $filled['sender_name'] = true;

                continue;
            }

            if ($field === 'koli') {
                $koli = (float) str_replace(',', '.', $v);
                $filled['koli'] = true;

                continue;
            }

            if ($field === 'billed_weight' && in_array(strtoupper($v), ['DOC', 'DOKUMEN'], true)) {
                $res['billed_weight'] = 1.0;
                $filled['billed_weight'] = true;
                if ($res['service_type'] === '') {
                    $res['service_type'] = 'DOC';
                }

                continue;
            }

            $filled[$field] = true;
            $res[$field] = match ($field) {
                'no_resi_awb', 'no_sj' => $this->reader->normalizeIdentifier($v),
                'shipment_date' => $this->parseDateValue($v),
                'recipient_name' => strtoupper($v),
                'gross_weight', 'billed_weight' => (float) str_replace(',', '.', $v),
                'billed_rate', 'billed_insurance', 'billed_total', 'invoice_nominal_sj' => Rupiah::parse($v),
                default => $v,
            };
        }

        if ($res['invoice_badan_usaha'] === '' && $senderFallback !== '') {
            $res['invoice_badan_usaha'] = $senderFallback;
        }

        if ($res['destination_city'] === '' && $res['destination_district'] !== '') {
            $res['destination_city'] = $res['destination_district'];
        }

        // Untuk ekspedisi bertarif per koli (mis. Karya Mandiri) yang tidak punya kolom berat (kg),
        // jumlah koli dipakai sebagai pengali tarif.
        if (! isset($filled['billed_weight']) && $koli > 0) {
            $res['billed_weight'] = $koli;
        }

        return $res;
    }

    /**
     * Parse date value from Excel/CSV (serial number or various string date formats) into Y-m-d.
     */
    protected function parseDateValue(mixed $val): ?string
    {
        if (blank($val)) {
            return null;
        }

        if (is_numeric($val) && (float) $val > 20000 && (float) $val < 80000) {
            try {
                return Carbon::instance(Date::excelToDateTimeObject((float) $val))->toDateString();
            } catch (\Throwable) {
            }
        }

        $str = trim((string) $val);

        foreach (['Y-m-d', 'd.m.Y', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'j-M-y', 'd-M-y', 'd M Y', 'd F Y'] as $fmt) {
            try {
                return Carbon::createFromFormat($fmt, $str)->toDateString();
            } catch (\Throwable) {
            }
        }

        try {
            return Carbon::parse($str)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Kolom invoice ekspedisi => field rekonsiliasi. Urutan pengecekan penting: "Tariff Total" adalah total,
     * bukan tarif per kg; "CEK TARIF" dan keterangan adalah catatan admin, bukan data tagihan.
     */
    protected function fieldForHeader(string $header): ?string
    {
        $h = strtolower(trim((string) preg_replace('/\s+/', ' ', $header)));

        if ($h === ''
            || str_contains($h, 'cek')
            || str_contains($h, 'ket')
            || str_contains($h, 'outlet')
            || str_contains($h, 'branch')
            || str_contains($h, 'province')
            || str_contains($h, 'provinsi')
            || str_contains($h, 'handphone')
            || str_contains($h, 'address')
            || str_contains($h, 'alamat')
            || str_contains($h, 'company')
            || str_contains($h, 'waybill source')
            || str_contains($h, 'waybill freight')
            || str_contains($h, 'insured amount')
            || str_contains($h, 'total quantity')
            || str_contains($h, 'quantity')
            || str_contains($h, 'cod')
            || str_contains($h, 'disc')
            || str_contains($h, 'pph')
            || str_contains($h, 'vat')
            || str_contains($h, 'return')
            || str_contains($h, 'dpp')
            || str_contains($h, 'handling fee')
            || str_contains($h, 'other fee')
            || str_contains($h, 'packing material')
            || str_contains($h, 'additional charges')
            || str_contains($h, 'home installation')
            || str_contains($h, 'standard shipping')
            || str_contains($h, 'payment type')
            || str_contains($h, 'seller name')
            || str_contains($h, 'customer code')
            || str_contains($h, 'order no')
            || str_contains($h, 'item name')
            || str_contains($h, 'item description')
            || str_contains($h, 'item value')
            || str_contains($h, 'fragile')
            || str_contains($h, 'shipping finance')
            || $h === 'notes'
            || $h === 'receipt time'
            || str_starts_with($h, 'pod ')
            || str_starts_with($h, 'pod/')) {
            return null;
        }

        // "Berat (kg)", "Gross Weight"; bukan "Tarif/Kg"
        $isWeight = str_contains($h, 'berat') || str_contains($h, 'weight') || str_contains($h, 'chargeable')
            || str_contains($h, '(kg)') || $h === 'kg';

        return match (true) {
            $h === 'void status' || $h === 'void' => 'void_status',
            str_contains($h, 'tanggal') || str_contains($h, 'tgl') || $h === 'date' || str_contains($h, 'shipping time') || str_contains($h, 'sending time') => 'shipment_date',
            str_contains($h, 'penerima') || str_contains($h, 'receiver') || str_contains($h, 'recipient') || str_contains($h, 'dealer') || str_contains($h, 'toko') || str_contains($h, 'consignee') => 'recipient_name',
            str_contains($h, 'badan usaha') => 'invoice_badan_usaha',
            str_contains($h, 'pengirim') || str_contains($h, 'sender') || str_contains($h, 'customer name') => 'sender_name',
            str_contains($h, 'nominal') || $h === 'ammount' || $h === 'amount' => 'invoice_nominal_sj',
            str_contains($h, 'reffnote') || str_contains($h, 'reff note') || $h === 'reff' => 'invoice_reff_note',
            $h === 'brand' || str_starts_with($h, 'brand ') => 'invoice_brand',
            str_contains($h, 'resi') || str_contains($h, 'awb') || str_contains($h, 'abill') || str_contains($h, 'shipment') || str_contains($h, 'waybill') || in_array($h, ['cn', 'connote', 'stt'], true) => 'no_resi_awb',
            (bool) preg_match('/\b(nomor|no)\.?\s*sj\b|surat jalan|faktur|^sj$/', $h) => 'no_sj',
            str_contains($h, 'asal') || str_contains($h, 'origin') || str_contains($h, 'depo') => 'origin_depo',
            str_contains($h, 'service') || str_contains($h, 'layanan') || str_contains($h, 'express type') || str_contains($h, 'product type') => 'service_type',
            str_contains($h, 'asuransi') || str_contains($h, 'insurance') || str_contains($h, 'protection') => 'billed_insurance',
            $isWeight && (str_contains($h, 'gross') || str_contains($h, 'aktual') || str_contains($h, 'actual')) => 'gross_weight',
            $isWeight => 'billed_weight',
            in_array($h, ['koli', 'colly', 'colli', 'qty koli', 'jml koli'], true) => 'koli',
            str_contains($h, 'price per kg') || str_contains($h, 'biaya per kg') || str_contains($h, 'tarif/kg') || str_contains($h, 'tarif per kg') => 'billed_rate',
            str_contains($h, 'shipping invoice') || str_contains($h, 'total') || str_contains($h, 'ongkir') || str_contains($h, 'jumlah') || str_contains($h, 'biaya') => 'billed_total',
            str_contains($h, 'tarif') || str_contains($h, 'rate') || str_contains($h, 'harga') || str_contains($h, 'price') => 'billed_rate',
            str_contains($h, 'destination district') || str_contains($h, 'kecamatan') => 'destination_district',
            str_contains($h, 'tujuan') || str_contains($h, 'kota') || str_contains($h, 'dest') => 'destination_city',
            default => null,
        };
    }

    /**
     * Muat hanya Tarif Kontrak yang relevan dengan asal & tujuan pada invoice ini (hindari OOM pada ekspedisi
     * dengan ratusan ribu rate card seperti J&T Cargo).
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     * @param  list<string>  $invoiceOrigins
     * @return array{origins: list<string>, index: array<string, list<ExpeditionRateCard>>}
     */
    protected function loadRateCardContext(?int $expeditionId, array $rawItems, array $invoiceOrigins): array
    {
        if ($expeditionId === null) {
            return ['origins' => [], 'index' => []];
        }

        $originsByUpper = [];
        $rawOrigins = ExpeditionRateCard::activeOriginsForExpedition($expeditionId);

        foreach ($rawOrigins as $originValue) {
            $upper = $this->upper((string) $originValue);
            if ($upper !== '') {
                $originsByUpper[$upper][] = (string) $originValue;
            }
        }

        $origins = array_keys($originsByUpper);

        if ($origins === [] || $rawItems === []) {
            return ['origins' => $origins, 'index' => []];
        }

        $neededOriginsUpper = [];
        foreach ($this->resolveOrigins($invoiceOrigins, $origins) as $resolvedInvoiceOrigin) {
            $neededOriginsUpper[$resolvedInvoiceOrigin] = true;
        }

        $neededDestinations = [];

        foreach ($rawItems as $item) {
            $resolved = $this->resolveOrigin([$item['origin_depo'] ?? ''], $origins);
            if ($resolved !== null) {
                $neededOriginsUpper[$resolved] = true;
            }

            foreach ($this->destinationKeys([$item['destination_district'] ?? '', $item['destination_city'] ?? '']) as $destKey) {
                $neededDestinations[$destKey] = true;
            }
        }

        if ($neededOriginsUpper === [] || $neededDestinations === []) {
            return ['origins' => $origins, 'index' => []];
        }

        $dbOrigins = [];
        foreach (array_keys($neededOriginsUpper) as $upperOrigin) {
            foreach ($originsByUpper[$upperOrigin] ?? [] as $rawOrigin) {
                $dbOrigins[$rawOrigin] = true;
            }
        }
        $dbOriginList = array_keys($dbOrigins);
        $destinationList = array_keys($neededDestinations);
        $columns = ['id', 'origin_depo', 'destination_city', 'destination_district', 'service_type', 'pricing_type', 'rate_per_kg', 'min_kg'];
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        $cardsById = [];

        foreach (array_chunk($destinationList, 250) as $destChunk) {
            $cityQuery = ExpeditionRateCard::query()
                ->where('expedition_id', $expeditionId)
                ->where('is_active', true)
                ->whereIn('origin_depo', $dbOriginList);

            $districtQuery = ExpeditionRateCard::query()
                ->where('expedition_id', $expeditionId)
                ->where('is_active', true)
                ->whereIn('origin_depo', $dbOriginList);

            if ($isSqlite) {
                $placeholders = implode(', ', array_fill(0, count($destChunk), '?'));
                $cityQuery->whereRaw("UPPER(destination_city) IN ({$placeholders})", $destChunk);
                $districtQuery->whereRaw("UPPER(destination_district) IN ({$placeholders})", $destChunk);
            } else {
                $cityQuery->whereIn('destination_city', $destChunk);
                $districtQuery->whereIn('destination_district', $destChunk);
            }

            foreach ($cityQuery->get($columns) as $card) {
                $cardsById[$card->id] = $card;
            }

            foreach ($districtQuery->get($columns) as $card) {
                $cardsById[$card->id] = $card;
            }
        }

        $index = [];

        foreach ($cardsById as $card) {
            $destinations = array_unique(array_filter([$this->upper($card->destination_city), $this->upper($card->destination_district)]));

            foreach ($destinations as $destination) {
                $index[$this->upper($card->origin_depo).'|'.$destination][] = $card;
            }
        }

        return ['origins' => $origins, 'index' => $index];
    }

    /**
     * Cari Tarif Kontrak terbaik di antara beberapa kandidat kota asal yang dipilih user.
     * Bila lebih dari satu kota asal punya tarif untuk tujuan yang sama, prioritaskan yang tidak overcharge
     * dan paling mendekati ongkir yang ditagihkan.
     *
     * @param  array<string, list<ExpeditionRateCard>>  $index
     * @param  list<string>  $candidateOrigins
     * @param  list<string>  $destinations
     * @return array{origin: string, card: ExpeditionRateCard}|null
     */
    protected function findRateCardForOrigins(
        array $index,
        array $candidateOrigins,
        array $destinations,
        ?string $service,
        float $billedWeight,
        float $billedShipping,
    ): ?array {
        $matches = [];

        foreach ($candidateOrigins as $order => $origin) {
            $card = $this->findRateCard($index, $origin, $destinations, $service, $billedWeight);
            if ($card !== null) {
                $expectedCost = $card->pricing_type === ExpeditionRateCard::PRICING_FLAT
                    ? round((float) $card->rate_per_kg, 2)
                    : round(max($billedWeight, max(1.0, (float) $card->min_kg)) * (float) $card->rate_per_kg, 2);

                $matches[] = [
                    'origin' => $origin,
                    'card' => $card,
                    'overcharged' => $billedShipping > $expectedCost + 0.5 ? 1 : 0,
                    'diff' => abs($billedShipping - $expectedCost),
                    'order' => $order,
                ];
            }
        }

        if ($matches === []) {
            return null;
        }

        if (count($matches) === 1) {
            return ['origin' => $matches[0]['origin'], 'card' => $matches[0]['card']];
        }

        usort($matches, fn (array $a, array $b): int => [$a['overcharged'], $a['diff'], $a['order']] <=> [$b['overcharged'], $b['diff'], $b['order']]);

        return ['origin' => $matches[0]['origin'], 'card' => $matches[0]['card']];
    }

    /**
     * Petakan daftar kota asal yang dipilih user ke nama origin_depo di Tarif Kontrak.
     *
     * @param  list<string>  $candidates
     * @param  list<string>  $origins
     * @return list<string>
     */
    protected function resolveOrigins(array $candidates, array $origins): array
    {
        $resolved = [];

        foreach ($candidates as $candidate) {
            $match = $this->resolveOrigin([$candidate], $origins);
            if ($match !== null && ! in_array($match, $resolved, true)) {
                $resolved[] = $match;
            }
        }

        return $resolved;
    }

    /**
     * Tarif kontrak untuk rute, layanan, dan tier berat (membedakan tarif flat 0–10 kg vs per_kg 10+ kg).
     *
     * @param  array<string, list<ExpeditionRateCard>>  $index
     * @param  list<string>  $destinations
     */
    protected function findRateCard(
        array $index,
        ?string $origin,
        array $destinations,
        ?string $service,
        float $billedWeight = 1.0,
    ): ?ExpeditionRateCard {
        if ($origin === null) {
            return null;
        }

        foreach ($destinations as $destination) {
            $candidates = array_values(array_filter(
                $index[$origin.'|'.$destination] ?? [],
                fn (ExpeditionRateCard $card): bool => $service === null || $this->normalizeService($card->service_type) === $service,
            ));

            if ($candidates === []) {
                continue;
            }

            if ($billedWeight > 1.0) {
                $nonDoc = array_values(array_filter(
                    $candidates,
                    fn (ExpeditionRateCard $card): bool => $card->pricing_type !== ExpeditionRateCard::PRICING_DOC,
                ));

                if ($nonDoc !== []) {
                    $candidates = $nonDoc;
                }
            }

            $flatCards = array_values(array_filter(
                $candidates,
                fn (ExpeditionRateCard $card): bool => $card->pricing_type === ExpeditionRateCard::PRICING_FLAT,
            ));
            $perKgCards = array_values(array_filter(
                $candidates,
                fn (ExpeditionRateCard $card): bool => $card->pricing_type === ExpeditionRateCard::PRICING_PER_KG,
            ));

            if ($flatCards !== [] && $perKgCards !== []) {
                $minPerKg = min(array_map(
                    fn (ExpeditionRateCard $card): float => max(1.0, (float) $card->min_kg),
                    $perKgCards,
                ));

                $pool = ($minPerKg > 1.0 && $billedWeight < $minPerKg) ? $flatCards : $perKgCards;
                usort($pool, fn (ExpeditionRateCard $a, ExpeditionRateCard $b): int => (float) $a->rate_per_kg <=> (float) $b->rate_per_kg);

                return $pool[0];
            }

            usort($candidates, fn (ExpeditionRateCard $a, ExpeditionRateCard $b): int => (float) $a->rate_per_kg <=> (float) $b->rate_per_kg);

            return $candidates[0];
        }

        return null;
    }

    /**
     * Kota asal di Tarif Kontrak dari asal di invoice atau cabang pengiriman, misal "JAKARTA PIK" → "JAKARTA".
     *
     * @param  list<?string>  $candidates
     * @param  list<string>  $origins
     */
    protected function resolveOrigin(array $candidates, array $origins): ?string
    {
        foreach ($candidates as $candidate) {
            $candidate = $this->upper($candidate);

            if ($candidate === '') {
                continue;
            }

            if (in_array($candidate, $origins, true)) {
                return $candidate;
            }

            $contained = array_filter($origins, fn (string $origin): bool => str_contains($candidate, $origin));

            if ($contained !== []) {
                usort($contained, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

                return $contained[0];
            }
        }

        return null;
    }

    /**
     * Kota tujuan yang dicari di Tarif Kontrak, misal "DEPOK-DEPOK JAWA BARAT" → "DEPOK"
     * atau "D-Pekalipan, Cirebon" → "CIREBON", "PEKALIPAN".
     *
     * @param  list<?string>  $values
     * @return list<string>
     */
    protected function destinationKeys(array $values): array
    {
        $keys = [];

        foreach ($values as $value) {
            $raw = $this->upper($value);
            if ($raw === '') {
                continue;
            }

            $keys[] = $raw;

            // Bersihkan prefix kode layanan moda seperti "D-" (Darat), "U-" (Udara) dsb
            $clean = preg_replace('/^[A-Z]{1,2}\s*-\s*/i', '', $raw);
            if ($clean !== '' && $clean !== $raw) {
                $keys[] = $clean;
            }

            $target = $clean !== '' ? $clean : $raw;

            // Pecah berdasarkan koma (mis. "PEKALIPAN, CIREBON" -> "PEKALIPAN", "CIREBON")
            $commaParts = array_filter(array_map('trim', explode(',', $target)));
            foreach ($commaParts as $p) {
                if ($p !== '') {
                    $keys[] = $p;
                    $keys[] = self::DESTINATION_ALIASES[$p] ?? $p;
                }
            }

            // Pecah berdasarkan strip (mis. "DEPOK-DEPOK JAWA BARAT")
            $hyphenParts = array_filter(array_map('trim', explode('-', $target)));
            foreach ($hyphenParts as $p) {
                if ($p !== '') {
                    $keys[] = $p;
                    $keys[] = self::DESTINATION_ALIASES[$p] ?? $p;
                }
            }

            // Prioritaskan kota (bagian terakhir setelah koma, misal "Pekalipan, Cirebon" -> Cirebon)
            if (count($commaParts) > 1) {
                $last = end($commaParts);
                array_unshift($keys, self::DESTINATION_ALIASES[$last] ?? $last);
            }
        }

        return array_values(array_unique(array_filter($keys)));
    }

    /**
     * Layanan invoice/Tarif Kontrak: DARAT, UDARA, LAUT, atau null kalau tidak disebut.
     * "ECO" di invoice 21 Express sama dengan tarif UDARA di pricelist.
     */
    protected function normalizeService(?string $service): ?string
    {
        $s = $this->upper($service);

        return match (true) {
            $s === '' => null,
            str_contains($s, 'UDARA') || str_contains($s, 'AIR') || str_contains($s, 'PESAWAT') || str_contains($s, 'ECO') => 'UDARA',
            str_contains($s, 'LAUT') || str_contains($s, 'SEA') || str_contains($s, 'KAPAL') => 'LAUT',
            default => 'DARAT',
        };
    }

    /**
     * Pre-load Data Pengiriman berdasarkan No. Resi / AWB (kunci utama pencocokan).
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array<string, list<CsaShipment>>
     */
    protected function loadShipmentsByResi(array $rawItems): array
    {
        $lookup = [];

        foreach ($rawItems as $item) {
            $resi = $this->reader->normalizeIdentifier((string) ($item['no_resi_awb'] ?? ''));

            if (! $this->isValidIdentifier($resi)) {
                continue;
            }

            $lookup[$resi] = true;
            $lookup['`'.$resi] = true;
            $lookup["'".$resi] = true;
            $lookup[strtoupper($resi)] = true;
            $lookup[strtolower($resi)] = true;
        }

        if ($lookup === []) {
            return [];
        }

        $grouped = [];

        foreach (array_chunk(array_keys($lookup), 500) as $chunk) {
            $rows = CsaShipment::query()
                ->whereIn('no_resi_awb', $chunk)
                ->get([
                    'id', 'source', 'badan_usaha_id', 'no_resi_awb', 'no_sj', 'badan_usaha', 'reff_note', 'brand',
                    'tujuan_dealer', 'tanggal_kirim', 'total_nominal_sj', 'berat', 'qty_koli', 'nama_ekspedisi', 'target_sheet', 'nama_gudang',
                ]);

            foreach ($rows as $row) {
                $key = $this->upper($this->reader->normalizeIdentifier($row->no_resi_awb));
                if ($this->isValidIdentifier($key)) {
                    $grouped[$key][] = $row;
                }
            }
        }

        return $grouped;
    }

    /**
     * Pre-load Data Pengiriman berdasarkan Nomor SJ (kunci cadangan bila No. Resi belum diinput di Data Pengiriman).
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array<string, list<CsaShipment>>
     */
    protected function loadShipmentsBySj(array $rawItems): array
    {
        $lookup = [];

        foreach ($rawItems as $item) {
            foreach ($this->splitIdentifiers((string) ($item['no_sj'] ?? '')) as $sj) {
                $lookup[$sj] = true;
                $lookup[strtoupper($sj)] = true;
            }
        }

        if ($lookup === []) {
            return [];
        }

        $grouped = [];

        foreach (array_chunk(array_keys($lookup), 500) as $chunk) {
            $rows = CsaShipment::query()
                ->whereIn('no_sj', $chunk)
                ->get([
                    'id', 'source', 'badan_usaha_id', 'no_resi_awb', 'no_sj', 'badan_usaha', 'reff_note', 'brand',
                    'tujuan_dealer', 'tanggal_kirim', 'total_nominal_sj', 'berat', 'qty_koli', 'nama_ekspedisi', 'target_sheet', 'nama_gudang',
                ]);

            foreach ($rows as $row) {
                $key = $this->upper($row->no_sj);
                if ($this->isValidIdentifier($key)) {
                    $grouped[$key][] = $row;
                }
            }
        }

        return $grouped;
    }

    /**
     * Pre-load Data Pengiriman untuk Smart Fallback (pencocokan tanggal + toko + kota)
     * saat nomor resi dan nomor SJ keduanya tidak cocok atau tidak tersedia di invoice.
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     * @param  list<string>  $origins
     * @return Collection<int, CsaShipment>
     */
    protected function loadFallbackShipments(array $rawItems, FreightInvoice $invoice, array $origins): Collection
    {
        $dates = collect($rawItems)
            ->pluck('shipment_date')
            ->filter()
            ->values();

        if ($dates->isEmpty()) {
            return collect();
        }

        $minDate = Carbon::parse($dates->min())->subDays(3)->toDateString();
        $maxDate = Carbon::parse($dates->max())->addDays(3)->toDateString();

        $originCandidates = $invoice->originCities();
        if ($originCandidates === [] && isset($origins[0])) {
            $originCandidates = [$origins[0]];
        }

        $query = CsaShipment::query()
            ->whereBetween('tanggal_kirim', [$minDate.' 00:00:00', $maxDate.' 23:59:59'])
            ->whereNotNull('tujuan_dealer')
            ->where('tujuan_dealer', '!=', '');

        if ($originCandidates !== []) {
            $upperOrigins = array_values(array_unique(array_map(
                fn (string $origin): string => strtoupper(trim($origin)),
                $originCandidates,
            )));
            $query->where(function ($q) use ($upperOrigins) {
                $q->whereIn('target_sheet', $upperOrigins)
                    ->orWhereIn('nama_gudang', $upperOrigins);
                foreach ($upperOrigins as $upperOrigin) {
                    $q->orWhere('reff_note', 'LIKE', "%{$upperOrigin}%");
                }
            });
        }

        return $query->get([
            'id', 'source', 'badan_usaha_id', 'no_resi_awb', 'no_sj', 'badan_usaha', 'reff_note', 'brand',
            'tujuan_dealer', 'nama_kota', 'tanggal_kirim', 'total_nominal_sj',
            'berat', 'qty_koli', 'nama_ekspedisi', 'target_sheet', 'nama_gudang',
        ]);
    }

    /**
     * Cocokkan baris invoice ke Data Pengiriman berdasarkan kombinasi:
     * Tanggal Kirim (+/- 2 hari) + Kesamaan Nama Toko/Dealer + Kesamaan Kota Tujuan.
     *
     * @param  array<string, mixed>  $item
     * @param  Collection<int, CsaShipment>  $fallbackShipments
     */
    protected function matchByDealerAndDate(
        array $item,
        ?string $originDepo,
        ?Expedition $expedition,
        Collection $fallbackShipments
    ): ?CsaShipment {
        $itemDate = $item['shipment_date'] ?? null;
        $recipientName = strtoupper(trim((string) ($item['recipient_name'] ?? '')));
        $destinationCity = strtoupper(trim((string) ($item['destination_city'] ?? '')));

        if ($itemDate === null || $recipientName === '') {
            return null;
        }

        // Singkirkan kata-kata umum badan usaha/toko agar pencarian fokus pada nama unik dealer
        $stopWords = ['CV', 'PT', 'UD', 'TOKO', 'CELL', 'SELULAR', 'CELLULAR', 'ACCESSORIES', 'ACC', 'STORE', 'SHOP', 'JAYA', 'ABADI', 'BARU', 'KEC', 'KAB', 'DESA'];
        $words = array_values(array_filter(
            preg_split('/[\s,\.\-]+/', $recipientName) ?: [],
            fn (string $w): bool => strlen($w) >= 3 && ! in_array($w, $stopWords, true),
        ));

        if ($words === [] && strlen($recipientName) < 3) {
            return null;
        }

        $bestCandidate = null;
        $bestScore = 0;

        foreach ($fallbackShipments as $cand) {
            if ($cand->tanggal_kirim === null) {
                continue;
            }

            $candDate = Carbon::parse($cand->tanggal_kirim)->toDateString();
            $diffDays = abs(Carbon::parse($candDate)->diffInDays(Carbon::parse($itemDate), false));

            // Maksimal selisih 2 hari kalender
            if ($diffDays > 2) {
                continue;
            }

            // Jika ekspedisi pada data pengiriman sudah terisi, pastikan kompatibel
            if ($expedition !== null && filled($cand->nama_ekspedisi) && ! $this->expeditionMatches($expedition, $cand->nama_ekspedisi)) {
                continue;
            }

            $candDealer = strtoupper(trim((string) $cand->tujuan_dealer));
            $candCity = strtoupper(trim((string) $cand->nama_kota));

            $score = 0;

            // 1. Bonus kecocokan kota tujuan
            if ($destinationCity !== '' && $candCity !== '') {
                if (str_contains($candCity, $destinationCity) || str_contains($destinationCity, $candCity)) {
                    $score += 15;
                }
            }

            // 2. Kecocokan token nama toko unik
            foreach ($words as $w) {
                if (str_contains($candDealer, $w)) {
                    $score += 10;
                }
            }

            // 3. Kecocokan nama penerima penuh (substring)
            if (strlen($recipientName) >= 4 && str_contains($candDealer, $recipientName)) {
                $score += 20;
            }

            // 4. Bonus tanggal persis sama
            if ($candDate === $itemDate) {
                $score += 10;
            } elseif ($diffDays <= 1) {
                $score += 5;
            }

            // Ambang batas: minimal ada kecocokan nama toko (10) + kota/tanggal (15) = 25
            if ($score >= 25 && $score > $bestScore) {
                $bestScore = $score;
                $bestCandidate = $cand;
            }
        }

        return $bestCandidate;
    }

    /**
     * Cocokkan satu baris invoice ke Data Pengiriman (prioritas No. Resi, lalu fallback No. SJ yang terverifikasi konteksnya,
     * dan smart fallback tanggal + toko + kota jika resi/SJ tidak cocok) dan gabungkan field Badan Usaha, Reffnote, Brand,
     * No. SJ, Total Nominal SJ, serta Berat Gudang.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, list<CsaShipment>>  $shipmentsByResi
     * @param  array<string, list<CsaShipment>>  $shipmentsBySj
     * @param  Collection<int, CsaShipment>|null  $fallbackShipments
     * @return array{
     *     csa_shipment_id: ?int,
     *     matched_by: ?string,
     *     nama_ekspedisi: ?string,
     *     no_sj: ?string,
     *     badan_usaha: ?string,
     *     reff_note: ?string,
     *     brand: ?string,
     *     tujuan_dealer: ?string,
     *     nominal_sj: float,
     *     weight: ?float,
     * }
     */
    protected function matchAndSummarizeShipment(
        string $noResi,
        string $noSj,
        ?string $originDepo,
        array $item,
        ?Expedition $expedition,
        array $shipmentsByResi,
        array $shipmentsBySj,
        ?Collection $fallbackShipments = null,
    ): array {
        $empty = [
            'csa_shipment_id' => null,
            'matched_by' => null,
            'nama_ekspedisi' => null,
            'no_sj' => null,
            'badan_usaha' => null,
            'reff_note' => null,
            'brand' => null,
            'tujuan_dealer' => null,
            'nominal_sj' => 0.0,
            'weight' => null,
        ];

        $matchedBy = null;
        $candidates = [];

        // 1. Kunci utama: No. Resi / AWB
        $resiKey = $this->upper($noResi);
        if ($this->isValidIdentifier($resiKey) && isset($shipmentsByResi[$resiKey])) {
            $candidates = $shipmentsByResi[$resiKey];

            // Jika nomor resi pendek bentrok antar ekspedisi, prioritaskan yang ekspedisinya cocok
            if ($expedition !== null && count($candidates) > 1) {
                $byExp = array_values(array_filter(
                    $candidates,
                    fn (CsaShipment $s): bool => $this->expeditionMatches($expedition, $s->nama_ekspedisi),
                ));

                if ($byExp !== []) {
                    $candidates = $byExp;
                }
            }

            if ($originDepo !== null && count($candidates) > 1) {
                $byOrigin = array_values(array_filter(
                    $candidates,
                    fn (CsaShipment $s): bool => $this->shipmentMatchesOrigin($originDepo, $s),
                ));

                if ($byOrigin !== []) {
                    $candidates = $byOrigin;
                }
            }

            $matchedBy = 'resi';
        }

        // 2. Fallback: No. SJ (wajib terverifikasi konteks depo/badan usaha/brand/ekspedisi agar tidak tertukar antar depo)
        if ($candidates === []) {
            $sjTokens = $this->splitIdentifiers($noSj);
            $sjCandidates = [];

            foreach ($sjTokens as $token) {
                $key = $this->upper($token);
                if (isset($shipmentsBySj[$key])) {
                    foreach ($shipmentsBySj[$key] as $row) {
                        $sjCandidates[$row->id] = $row;
                    }
                }
            }

            $sjCandidates = array_values($sjCandidates);

            if ($sjCandidates !== []) {
                $contextual = array_values(array_filter(
                    $sjCandidates,
                    fn (CsaShipment $s): bool => $this->shipmentMatchesContext($s, $originDepo, $item, $expedition),
                ));

                $hasContextClues = filled($originDepo)
                    || filled($item['invoice_badan_usaha'] ?? '')
                    || filled($item['invoice_brand'] ?? '')
                    || filled($item['invoice_reff_note'] ?? '');

                if ($contextual !== []) {
                    $candidates = $contextual;
                    $matchedBy = 'sj';
                } elseif (! $hasContextClues && count($this->deduplicateShipments($sjCandidates)) === 1) {
                    $candidates = $sjCandidates;
                    $matchedBy = 'sj';
                }
            }
        }

        // 3. Smart Fallback: Tanggal Kirim + Nama Toko/Penerima + Kota Tujuan
        if ($candidates === [] && $fallbackShipments !== null && $fallbackShipments->isNotEmpty()) {
            $fallback = $this->matchByDealerAndDate($item, $originDepo, $expedition, $fallbackShipments);
            if ($fallback !== null) {
                $candidates = [$fallback];
                $matchedBy = 'dealer_date';
            }
        }

        if ($candidates === []) {
            return $empty;
        }

        $deduped = $this->deduplicateShipments($candidates);
        $first = $deduped[0];

        // Backfill No. Resi ke Data Pengiriman jika belum ada dan nomor resi invoice valid
        if ($matchedBy === 'dealer_date' && ! $this->isValidIdentifier((string) $first->no_resi_awb) && $this->isValidIdentifier($noResi)) {
            $first->update(['no_resi_awb' => $noResi]);
        }

        $sjs = [];
        $badanUsaha = [];
        $reffNotes = [];
        $brands = [];
        $nominalSum = 0.0;
        $weightSum = 0.0;
        $hasWeight = false;

        foreach ($deduped as $shipment) {
            $sjVal = trim((string) $shipment->no_sj);
            if ($this->isValidIdentifier($sjVal)) {
                $sjs[] = $sjVal;
            }

            $bu = $this->badanUsahaResolver()->canonicalName($shipment->badan_usaha);
            if ($bu !== '') {
                $badanUsaha[] = $bu;
            }

            $reff = trim((string) $shipment->reff_note);
            if ($reff !== '') {
                $reffNotes[] = $reff;
            }

            $brand = trim((string) $shipment->brand);
            if ($brand !== '') {
                $brands[] = $brand;
            }

            $nominalSum += (float) $shipment->total_nominal_sj;

            if ((float) $shipment->berat > 0) {
                $weightSum += (float) $shipment->berat;
                $hasWeight = true;
            }
        }

        return [
            'csa_shipment_id' => $first->id,
            'matched_by' => $matchedBy,
            'nama_ekspedisi' => $first->nama_ekspedisi,
            'no_sj' => $sjs !== [] ? implode(', ', array_values(array_unique($sjs))) : null,
            'badan_usaha' => $badanUsaha !== [] ? implode(', ', array_values(array_unique($badanUsaha))) : null,
            'reff_note' => $reffNotes !== [] ? implode(', ', array_values(array_unique($reffNotes))) : null,
            'brand' => $brands !== [] ? implode(', ', array_values(array_unique($brands))) : null,
            'tujuan_dealer' => $first->tujuan_dealer ?: null,
            'nominal_sj' => round($nominalSum, 2),
            'weight' => $hasWeight ? round($weightSum, 2) : null,
        ];
    }

    /**
     * Buang baris duplikat identik dari import spreadsheet lama agar berat & nominal tidak terhitung ganda.
     *
     * @param  list<CsaShipment>  $shipments
     * @return list<CsaShipment>
     */
    protected function deduplicateShipments(array $shipments): array
    {
        $unique = [];
        $sales = collect($shipments)->where('source', CsaShipment::SOURCE_CSA)->groupBy('no_sj');
        $copies = [];
        foreach ($shipments as $row) {
            if ($row->source !== CsaShipment::SOURCE_SPREADSHEET) {
                continue;
            }
            $matches = $sales->get($row->no_sj, collect())->filter(fn (CsaShipment $sale): bool => TrackingOrderShipmentSyncService::isSpreadsheetCopy($sale, $row));
            if ($matches->count() === 1) {
                $copies[$matches->first()->id][] = $row;
            }
        }

        $skip = [];
        $combined = [];
        foreach ($copies as $saleId => $rows) {
            if (count($rows) === 1) {
                $skip[$rows[0]->id] = true;
                $combined[$saleId] = $rows[0];
            }
        }

        foreach ($shipments as $s) {
            if (isset($skip[$s->id])) {
                continue;
            }
            if (isset($combined[$s->id])) {
                $sheet = $combined[$s->id];
                // Untuk perhitungan invoice saja: nominal resmi CSA dan data operasional dari sheet.
                $s = clone $s;
                foreach (['no_resi_awb', 'nama_ekspedisi', 'reff_note', 'brand'] as $column) {
                    if (blank($s->{$column})) {
                        $s->{$column} = $sheet->{$column};
                    }
                }
                if ((float) $s->berat === 0.0) {
                    $s->berat = $sheet->berat;
                }
            }

            $fingerprint = implode('|', [
                $this->upper($s->no_sj),
                $this->upper($s->badan_usaha),
                $this->upper($s->reff_note),
                $this->upper($s->brand),
                number_format((float) $s->berat, 2, '.', ''),
                number_format((float) $s->total_nominal_sj, 2, '.', ''),
            ]);

            $unique[$fingerprint] ??= $s;
        }

        return array_values($unique);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    protected function shipmentMatchesContext(CsaShipment $shipment, ?string $originDepo, array $item, ?Expedition $expedition): bool
    {
        if ($originDepo !== null && $this->shipmentMatchesOrigin($originDepo, $shipment)) {
            return true;
        }

        if ($this->sameBadanUsaha((string) ($item['invoice_badan_usaha'] ?? ''), (string) $shipment->badan_usaha)) {
            return true;
        }

        $invReff = $this->normalizeAlnum((string) ($item['invoice_reff_note'] ?? ''));
        $shipReff = $this->normalizeAlnum((string) $shipment->reff_note);
        if ($invReff !== '' && $shipReff !== '' && (str_contains($shipReff, $invReff) || str_contains($invReff, $shipReff))) {
            return true;
        }

        if ($expedition !== null && $this->expeditionMatches($expedition, $shipment->nama_ekspedisi)) {
            return true;
        }

        return false;
    }

    protected function shipmentMatchesOrigin(string $originDepo, CsaShipment $shipment): bool
    {
        $origin = $this->upper($originDepo);
        if ($origin === '') {
            return false;
        }

        foreach ([$shipment->target_sheet, $shipment->nama_gudang, $shipment->reff_note] as $field) {
            $val = $this->upper($field);
            if ($val !== '' && (str_contains($val, $origin) || str_contains($origin, $val))) {
                return true;
            }
        }

        return false;
    }

    protected function expeditionMatches(Expedition $expedition, ?string $shipmentExpedition): bool
    {
        $actual = $this->normalizeAlnum((string) $shipmentExpedition);
        if ($actual === '') {
            return false;
        }

        $target = $this->normalizeAlnum($expedition->name.' '.$expedition->code);

        $families = [
            ['JNT', 'JT', 'JTCARGO'],
            ['RAX', 'RESTUABADI'],
            ['21EXPRES', '21EXPRESS'],
            ['KARYAMANDIRI', 'KARYAMANDI'],
            ['SENTRALCARGO', 'SENTRALCAR'],
            ['IDEXPRES', 'IDEXPRESS'],
            ['SICEPAT'],
            ['JNE'],
        ];

        foreach ($families as $tokens) {
            $targetInFamily = collect($tokens)->contains(fn (string $t): bool => str_contains($target, $t));
            $actualInFamily = collect($tokens)->contains(fn (string $t): bool => str_contains($actual, $t));

            if ($targetInFamily && $actualInFamily) {
                return true;
            }
        }

        $expName = $this->normalizeAlnum($expedition->name);

        return $expName !== '' && (str_contains($actual, $expName) || str_contains($expName, $actual));
    }

    /**
     * @return list<string>
     */
    protected function splitIdentifiers(string $raw): array
    {
        $tokens = [];

        foreach (preg_split('/[\s,;\n\/]+/', $raw) ?: [] as $part) {
            $clean = trim($part);
            if ($this->isValidIdentifier($clean) && strlen($clean) >= 4) {
                $tokens[] = $clean;
            }
        }

        return array_values(array_unique($tokens));
    }

    protected function isValidIdentifier(string $value): bool
    {
        return ! in_array($this->upper($value), self::PLACEHOLDER_IDENTIFIERS, true);
    }

    /**
     * Badan usaha di invoice dan di Data Pengiriman sama. Ejaan yang dikenal master dibandingkan lewat ID master
     * ("CV TOP SELLULAR" = "CV. TOP SELULAR"); yang belum dikenal tetap dibandingkan sebagai potongan teks.
     */
    private function sameBadanUsaha(string $invoiceBadanUsaha, string $shipmentBadanUsaha): bool
    {
        $invoiceId = $this->badanUsahaResolver()->resolveId($invoiceBadanUsaha);
        $shipmentId = $this->badanUsahaResolver()->resolveId($shipmentBadanUsaha);

        if ($invoiceId !== null && $shipmentId !== null) {
            return $invoiceId === $shipmentId;
        }

        $invBu = $this->normalizeAlnum($invoiceBadanUsaha);
        $shipBu = $this->normalizeAlnum($shipmentBadanUsaha);

        return $invBu !== '' && $shipBu !== '' && (str_contains($shipBu, $invBu) || str_contains($invBu, $shipBu));
    }

    private function badanUsahaResolver(): BadanUsahaResolver
    {
        return app(BadanUsahaResolver::class);
    }

    private function normalizeAlnum(string $value): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($value));
    }

    private function upper(?string $value): string
    {
        return strtoupper(trim((string) $value));
    }

    private function rupiah(float $value): string
    {
        return number_format($value, 0, ',', '.');
    }

    private function kg(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
