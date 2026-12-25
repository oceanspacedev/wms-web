<?php

namespace App\Http\Resources\Api\V1;

use App\Models\TrackingOrder;
use App\Models\User;
use App\Support\MediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * @mixin TrackingOrder
 *
 * @property-read TrackingOrder $resource
 */
class TrackingOrderResource extends JsonResource
{
    /** Hanya detail dan jawaban perbaikan yang membawa kunci correction, tidak di daftar. */
    private ?User $correctionViewer = null;

    public function withCorrection(User $viewer): static
    {
        $this->correctionViewer = $viewer;

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID surat jalan. @var int */
            'id' => $this->id,
            /** Nomor surat jalan. @var string */
            'no_sj' => $this->no_sj,
            /** ID badan usaha penerbit SJ, null bila belum diketahui. @var int|null */
            'badan_usaha_id' => $this->badan_usaha_id,
            /** Nama badan usaha, mis. PT. MEDIA SELULAR INDONESIA. @var string|null */
            'badan_usaha' => $this->badanUsaha?->nama,
            /** Nama dealer / toko tujuan. @var string */
            'nama_dealer' => $this->nama_dealer,
            /** Alamat toko tujuan. @var string|null */
            'alamat_dealer' => $this->alamat_dealer,
            /** Nilai nota. @var float */
            'jumlah_value_nota' => (float) $this->jumlah_value_nota,
            /** Tanggal nota (Y-m-d). @var string|null */
            'tanggal_nota' => $this->tanggal_nota?->format('Y-m-d'),
            /** Tanggal pengiriman (Y-m-d). @var string|null */
            'tanggal_pengiriman' => $this->tanggal_pengiriman?->format('Y-m-d'),
            /** Nama kurir / pengirim. @var string|null */
            'nama_pengirim' => $this->nama_pengirim,
            /** Kode gudang depo kurir saat SJ dicatat, mis. GMPLB. @var string|null */
            'depo' => $this->depo?->kode,
            /** Nama depo, mis. PALEMBANG. @var string|null */
            'depo_nama' => $this->depo?->nama,
            /** Nama penerima di toko. @var string|null */
            'nama_penerima' => $this->nama_penerima,
            /** URL foto nota SJ. @var string|null */
            'foto_nota_sj_url' => $this->resolvePhotoUrl($this->foto_nota_sj, 'tracking-orders/nota'),
            /** URL foto penerima. @var string|null */
            'foto_penerima_url' => $this->resolvePhotoUrl($this->foto_penerima, 'tracking-orders/penerima'),
            /** Alamat serah terima / POD. @var string|null */
            'address' => $this->address,
            /** Koordinat latitude serah terima. @var float|null */
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            /** Koordinat longitude serah terima. @var float|null */
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            /** Catatan kurir. @var string|null */
            'notes' => $this->notes,
            /** Waktu dibuat (ISO 8601). @var string|null */
            'created_at' => $this->created_at?->toISOString(),
            /** Waktu diubah (ISO 8601). @var string|null */
            'updated_at' => $this->updated_at?->toISOString(),
            /** Perbaikan: boleh diubah, penyetuju, yang menunggu, dan riwayat. Hanya di detail. */
            'correction' => $this->when($this->correctionViewer !== null, fn (): array => CorrectionSummary::for($this->resource, $this->correctionViewer)),
        ];
    }

    /**
     * Resolve full accessible URL for uploaded proof photos.
     */
    protected function resolvePhotoUrl(?string $path, string $directory): ?string
    {
        if (filled($path) && ! Str::startsWith($path, ['http://', 'https://', 'tracking-orders/'])) {
            $path = "{$directory}/{$path}";
        }

        return MediaUrl::for($path);
    }
}
