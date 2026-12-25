<?php

namespace App\Http\Resources\Api\V1;

use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\MediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * @mixin PurchaseOrder
 *
 * @property-read PurchaseOrder $resource
 */
class PurchaseOrderResource extends JsonResource
{
    /** Hanya detail dan jawaban perbaikan yang membawa kunci correction dan arsip_purchase_orders, tidak di daftar. */
    private ?User $correctionViewer = null;

    public function withCorrection(User $viewer): static
    {
        $this->correctionViewer = $viewer;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID purchase order. @var int */
            'id' => $this->id,
            /** Nomor PO; kosong sampai purchasing mencocokkan penerimaan ini. @var string|null */
            'no_po' => $this->no_po,
            /** Nomor DO / surat jalan supplier. @var string */
            'no_do' => $this->no_do,
            /** Tanggal DO (Y-m-d). @var string|null */
            'tanggal_do' => $this->tanggal_do?->format('Y-m-d'),
            /** Tanggal datang (Y-m-d). @var string|null */
            'tanggal_datang' => $this->tanggal_datang?->format('Y-m-d'),
            /** Nama supplier. @var string */
            'nama_supplier' => $this->nama_supplier,
            /** Nama gudang penerima. @var string|null */
            'nama_gudang' => $this->nama_gudang,
            /** Alamat gudang. @var string|null */
            'alamat_gudang' => $this->alamat_gudang,
            /** Nama kurir ekspedisi. @var string|null */
            'nama_kurir_ekspedisi' => $this->nama_kurir_ekspedisi,
            /** Nomor resi. @var string|null */
            'no_resi' => $this->no_resi,
            /** Nama penerima di gudang. @var string|null */
            'penerima_gudang' => $this->penerima_gudang,
            /** Jumlah koli. @var int */
            'qty_koli' => (int) $this->qty_koli,
            /** Jumlah unit. @var int */
            'qty_unit' => (int) $this->qty_unit,
            /** Keterangan barang. @var string|null */
            'keterangan_barang' => $this->keterangan_barang,
            /** Lengkap, Kurang, atau Rusak. @var string */
            'status_penerimaan' => $this->status_penerimaan,
            /** Catatan gudang. @var string|null */
            'catatan_gudang' => $this->catatan_gudang,
            /** URL foto DO. @var string|null */
            'foto_do_url' => $this->resolvePhotoUrl($this->foto_do, 'purchase-orders/do'),
            /** URL foto resi ekspedisi. @var string|null */
            'foto_resi_url' => $this->resolvePhotoUrl($this->foto_resi, 'purchase-orders/resi'),
            /** URL foto penerimaan barang (watermark GPS). @var string|null */
            'foto_penerimaan_url' => $this->resolvePhotoUrl($this->foto_penerimaan, 'purchase-orders/penerimaan'),
            /** Alamat lokasi penerimaan. @var string|null */
            'address' => $this->address,
            /** Latitude lokasi penerimaan. @var float|null */
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            /** Longitude lokasi penerimaan. @var float|null */
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            /** Waktu dibuat (ISO 8601). @var string|null */
            'created_at' => $this->created_at?->toISOString(),
            /** Waktu diubah (ISO 8601). @var string|null */
            'updated_at' => $this->updated_at?->toISOString(),
            /** PO di SCM Arsip yang dipilih. Hanya di detail. @var list<array{program_id: string, no_po: string|null}> */
            'arsip_purchase_orders' => $this->when($this->correctionViewer !== null, fn (): array => $this->resource->arsipLinks()->orderBy('id')->get()
                ->map(fn ($link): array => ['program_id' => $link->arsip_program_id, 'no_po' => $link->po_sj_number])
                ->all()),
            /** Perbaikan: boleh diubah, penyetuju, yang menunggu, dan riwayat. Hanya di detail. */
            'correction' => $this->when($this->correctionViewer !== null, fn (): array => CorrectionSummary::for($this->resource, $this->correctionViewer)),
        ];
    }

    /**
     * Resolve full accessible URL for uploaded proof photos.
     */
    protected function resolvePhotoUrl(?string $path, string $directory): ?string
    {
        if (filled($path) && ! Str::startsWith($path, ['http://', 'https://', 'purchase-orders/'])) {
            $path = "{$directory}/{$path}";
        }

        return MediaUrl::for($path);
    }
}
