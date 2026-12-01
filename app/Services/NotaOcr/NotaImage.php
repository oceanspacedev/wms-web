<?php

namespace App\Services\NotaOcr;

use Illuminate\Support\Facades\Storage;
use Imagick;
use Throwable;

/**
 * Foto nota siap kirim ke AI: format yang didukung (JPEG/PNG/WEBP) dan sisi terpanjang dibatasi
 * supaya token gambar tidak membengkak tanpa mengorbankan keterbacaan angka kecil di nota.
 */
final class NotaImage
{
    public const MAX_LONG_EDGE = 2000;

    private const SUPPORTED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(public readonly string $bytes, public readonly string $mimeType) {}

    /**
     * @throws NotaExtractionException
     */
    public static function fromStorage(?string $path): self
    {
        if (blank($path)) {
            throw new NotaExtractionException('Surat jalan ini tidak punya foto nota.');
        }

        $disk = Storage::disk(config('filesystems.default'));
        if (! $disk->exists($path)) {
            throw new NotaExtractionException("File foto nota tidak ditemukan: {$path}");
        }

        return self::fromBytes((string) $disk->get($path));
    }

    /**
     * @throws NotaExtractionException
     */
    public static function fromBytes(string $bytes): self
    {
        $info = @getimagesizefromstring($bytes);
        $mimeType = is_array($info) ? (string) $info['mime'] : 'application/octet-stream';
        $longEdge = is_array($info) ? max((int) $info[0], (int) $info[1]) : 0;

        if (in_array($mimeType, self::SUPPORTED_MIME_TYPES, true) && $longEdge > 0 && $longEdge <= self::MAX_LONG_EDGE) {
            return new self($bytes, $mimeType);
        }

        return self::convertToJpeg($bytes);
    }

    public function base64(): string
    {
        return base64_encode($this->bytes);
    }

    /**
     * HEIC dari iPhone atau foto terlalu besar: ubah ke JPEG dan perkecil.
     *
     * @throws NotaExtractionException
     */
    private static function convertToJpeg(string $bytes): self
    {
        if (! class_exists(Imagick::class)) {
            throw new NotaExtractionException('Format foto nota tidak didukung dan ekstensi Imagick tidak tersedia untuk mengubahnya.');
        }

        try {
            $image = new Imagick;
            $image->readImageBlob($bytes);
            $image->autoOrient();
            $image->thumbnailImage(self::MAX_LONG_EDGE, self::MAX_LONG_EDGE, true);
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(88);

            return new self($image->getImageBlob(), 'image/jpeg');
        } catch (Throwable $exception) {
            throw new NotaExtractionException('Foto nota tidak bisa dibuka: '.$exception->getMessage(), previous: $exception);
        }
    }
}
