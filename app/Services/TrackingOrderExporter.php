<?php

namespace App\Services;

use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Models\TrackingOrder;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * Ekspor Surat Jalan yang dicatat kurir ke Excel, dengan foto nota & foto penerima tertempel di sel
 * (diperkecil supaya file tidak terlalu besar). Link detail SJ tetap ada untuk melihat foto ukuran penuh.
 */
class TrackingOrderExporter
{
    /**
     * @var list<string>
     */
    public const HEADERS = [
        'TANGGAL PENGIRIMAN', 'NOMOR SJ', 'NAMA DEALER', 'ALAMAT DEALER', 'JUMLAH VALUE NOTA', 'TANGGAL NOTA',
        'NAMA PENGIRIM', 'DEPO', 'NAMA PENERIMA', 'FOTO NOTA', 'FOTO PENERIMA', 'LOKASI PENERIMAAN', 'LATITUDE', 'LONGITUDE',
        'CATATAN', 'DICATAT', 'DETAIL',
    ];

    /**
     * Sampai sebanyak ini fotonya tajam (bisa diperbesar di Excel). Lebih dari ini fotonya kecil: foto tajam membuat
     * file ribuan SJ ratusan MB, dan semuanya ditampung di memori saat file ditulis.
     */
    public const SHARP_PHOTO_LIMIT = 300;

    /** Kolom foto: [huruf kolom => [atribut, folder lama, [sisi terpanjang px, kualitas JPEG] saat tajam]]. */
    private const PHOTO_COLUMNS = [
        'J' => ['foto_nota_sj', 'tracking-orders/nota', [800, 82]],
        'K' => ['foto_penerima', 'tracking-orders/penerima', [600, 78]],
    ];

    /** [sisi terpanjang px, kualitas JPEG] foto kecil, seukuran tampilannya di sel. */
    private const SMALL_PHOTO = [160, 80];

    /** Ukuran maksimum tampilan foto di dalam sel (piksel) agar tetap rapi & tidak menabrak kolom sebelah. */
    private const DISPLAY_MAX_WIDTH = 160;

    private const DISPLAY_MAX_HEIGHT = 120;

    /** @var list<string> */
    private array $temporaryFiles = [];

    /**
     * @param  Collection<int, TrackingOrder>  $orders
     */
    public function write(Collection $orders, string $path): int
    {
        $sharpPhotos = $orders->count() <= self::SHARP_PHOTO_LIMIT;
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet()->setTitle('Surat Jalan');
        $this->writeHeader($sheet);

        $row = 1;

        try {
            foreach ($orders as $order) {
                $this->writeRow($sheet, ++$row, $order, $sharpPhotos);
            }

            (new Xlsx($spreadsheet))->save($path);
        } finally {
            $spreadsheet->disconnectWorksheets();
            array_map(fn (string $file): bool => @unlink($file), $this->temporaryFiles);
            $this->temporaryFiles = [];
        }

        return $row - 1;
    }

    private function writeHeader(Worksheet $sheet): void
    {
        $sheet->fromArray(self::HEADERS, null, 'A1');
        $sheet->getStyle('A1:Q1')->getFont()->setBold(true);
        $sheet->getStyle('A1:Q1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('B7E1CD');
        $sheet->freezePane('C2');

        foreach (['A' => 14, 'B' => 16, 'C' => 26, 'D' => 34, 'E' => 16, 'F' => 13, 'G' => 18, 'H' => 14, 'I' => 18, 'J' => 24, 'K' => 24, 'L' => 34, 'M' => 11, 'N' => 11, 'O' => 24, 'P' => 16, 'Q' => 12] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }

    private function writeRow(Worksheet $sheet, int $row, TrackingOrder $order, bool $sharpPhotos): void
    {
        $sheet->fromArray([
            $this->date($order->tanggal_pengiriman),
            $order->no_sj,
            $order->nama_dealer,
            $order->alamat_dealer,
            $order->jumlah_value_nota !== null ? (float) $order->jumlah_value_nota : null,
            $this->date($order->tanggal_nota),
            $order->nama_pengirim,
            $order->depo?->nama,
            $order->nama_penerima,
            null,
            null,
            $order->address,
            $order->latitude,
            $order->longitude,
            $order->notes,
            $order->created_at !== null ? Date::PHPToExcel($order->created_at) : null,
            'Buka',
        ], null, 'A'.$row, true);

        // Nomor SJ & lat/long tetap teks/angka apa adanya, bukan dibulatkan Excel
        $sheet->setCellValueExplicit('B'.$row, (string) $order->no_sj, DataType::TYPE_STRING);
        $sheet->getStyle("A{$row}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $sheet->getStyle("P{$row}")->getNumberFormat()->setFormatCode('dd/mm/yyyy hh:mm');
        $sheet->getStyle("E{$row}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$row}:Q{$row}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);

        $sheet->getCell("Q{$row}")->getHyperlink()->setUrl(TrackingOrderResource::getUrl('view', ['record' => $order]));
        $sheet->getStyle("Q{$row}")->getFont()->setUnderline(true)->getColor()->setRGB('0563C1');

        $hasPhoto = false;

        foreach (self::PHOTO_COLUMNS as $column => [$attribute, $directory, $sharp]) {
            [$maxSize, $quality] = $sharpPhotos ? $sharp : self::SMALL_PHOTO;
            [$thumbnail, $width, $height, $problem] = $this->thumbnail($order->{$attribute}, $directory, $maxSize, $quality);

            if ($thumbnail === null) {
                $sheet->setCellValue($column.$row, $problem);

                continue;
            }

            $fitScale = min(self::DISPLAY_MAX_WIDTH / max(1, $width), self::DISPLAY_MAX_HEIGHT / max(1, $height));
            $displayWidth = max(1, (int) round($width * $fitScale));
            $displayHeight = max(1, (int) round($height * $fitScale));

            $drawing = new Drawing;
            $drawing->setName($attribute);
            $drawing->setPath($thumbnail);
            $drawing->setWidthAndHeight($displayWidth, $displayHeight);
            $drawing->setCoordinates($column.$row);
            $drawing->setOffsetX(4);
            $drawing->setOffsetY(4);
            $drawing->setWorksheet($sheet);
            $hasPhoto = true;
        }

        // Tinggi baris mengikuti foto (poin; 120 px ≈ 90 pt)
        if ($hasPhoto) {
            $sheet->getRowDimension($row)->setRowHeight(self::DISPLAY_MAX_HEIGHT * 0.75 + 8);
        }
    }

    /**
     * Foto diperkecil ke file JPEG sementara, atau keterangan kenapa foto tidak bisa ditampilkan.
     *
     * @return array{0: ?string, 1: int, 2: int, 3: string} [file thumbnail, lebar px, tinggi px, keterangan pengganti]
     */
    private function thumbnail(?string $path, string $directory, int $maxSize, int $quality): array
    {
        if (blank($path)) {
            return [null, 0, 0, '-'];
        }

        if (Str::startsWith($path, ['http://', 'https://'])) {
            return [null, 0, 0, 'Lihat di link DETAIL'];
        }

        $path = Str::startsWith($path, 'tracking-orders/') ? $path : "{$directory}/{$path}";

        try {
            $contents = Storage::disk(config('filesystems.default'))->get($path);
        } catch (Throwable) {
            $contents = null;
        }

        if ($contents === null) {
            return [null, 0, 0, 'Foto tidak ditemukan'];
        }

        // Format yang tidak dikenal GD (mis. HEIC dari iPhone)
        $image = @imagecreatefromstring($contents);

        if ($image === false) {
            return [null, 0, 0, 'Format foto tidak didukung'];
        }

        $scale = $maxSize / max(imagesx($image), imagesy($image));
        $targetWidth = $scale < 1 ? max(1, (int) round(imagesx($image) * $scale)) : imagesx($image);
        $targetHeight = $scale < 1 ? max(1, (int) round(imagesy($image) * $scale)) : imagesy($image);
        $thumbnail = $scale < 1 ? imagescale($image, $targetWidth, $targetHeight) : $image;
        $file = tempnam(sys_get_temp_dir(), 'sj-foto').'.jpg';

        imagejpeg($thumbnail, $file, $quality);
        $this->temporaryFiles[] = $file;

        return [$file, $targetWidth, $targetHeight, ''];
    }

    private function date(?CarbonInterface $date): ?float
    {
        return $date !== null ? Date::PHPToExcel($date->copy()->startOfDay()) : null;
    }
}
