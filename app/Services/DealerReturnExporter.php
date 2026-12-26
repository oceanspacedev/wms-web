<?php

namespace App\Services;

use App\Models\DealerReturn;
use Illuminate\Database\Eloquent\Builder;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DealerReturnExporter
{
    private const COLUMNS = [
        'No. retur' => 21, 'Diajukan' => 22, 'Dealer' => 30, 'Depo' => 24,
        'Nama PIC' => 24, 'WhatsApp' => 20, 'Produk' => 32, 'IMEI' => 21,
        'IMEI 2' => 21, 'Nomor seri' => 24, 'No. faktur' => 27, 'Dibeli' => 16,
        'Jenis kerusakan' => 36, 'Detail kerusakan' => 55, 'Usulan dealer' => 32,
        'Riwayat' => 32, 'Status' => 23, 'Hasil retur' => 38, 'Service Center' => 34,
        'Catatan admin' => 60, 'Kode dealer' => 22, 'Kota' => 22, 'Nama sales' => 24,
        'Kategori lama' => 20, 'Subkategori lama' => 24,
    ];

    /** @param Builder<DealerReturn> $query */
    public function download(Builder $query): StreamedResponse
    {
        return response()->streamDownload(function () use ($query): void {
            $options = new Options;
            foreach (array_values(self::COLUMNS) as $index => $width) {
                $options->setColumnWidth($width, $index + 1);
            }

            $writer = new Writer($options);
            $writer->openToFile('php://output');
            try {
                $sheet = $writer->getCurrentSheet();
                $sheet->setName('Pengajuan Retur');
                $sheet->setSheetView((new SheetView)->setFreezeRow(2));
                $header = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('19345D');
                $writer->addRow(Row::fromValues(array_keys(self::COLUMNS), $header)->setHeight(24));

                $dateTime = (new Style)->setFormat('dd/mm/yyyy hh:mm');
                $date = (new Style)->setFormat('dd/mm/yyyy');
                $wrapped = (new Style)->setShouldWrapText();
                foreach ($query->lazy(500) as $claim) {
                    $writer->addRow(new Row([
                        new StringCell($claim->number(), null),
                        Cell::fromValue($claim->created_at, $dateTime),
                        new StringCell($claim->dealer, null),
                        new StringCell($claim->depo_name ?? 'Form umum', null),
                        new StringCell($claim->pic, null),
                        new StringCell($claim->localPhone(), null),
                        new StringCell($claim->unitName(), null),
                        new StringCell($claim->imei ?? '', null),
                        new StringCell($claim->additional_data['imei_2'] ?? '', null),
                        new StringCell($claim->additional_data['serial_number'] ?? '', null),
                        new StringCell($claim->invoice ?? '', null),
                        Cell::fromValue($claim->purchased_at, $date),
                        new StringCell($claim->damageSummary(), $wrapped),
                        new StringCell($claim->complaint ?? '', $wrapped),
                        new StringCell($claim->additional_data['requested_resolution'] ?? '', null),
                        new StringCell($claim->adminStatusLabel(), null),
                        new StringCell(DealerReturn::ELIGIBILITY_LABELS[$claim->eligibility()] ?? '', null),
                        new StringCell(DealerReturn::RESOLUTIONS[$claim->resolution] ?? '', null),
                        new StringCell($claim->service_center['name'] ?? '', null),
                        new StringCell($claim->inspectionReason() ?? last($claim->history)['note'] ?? '', $wrapped),
                        new StringCell($claim->dealer_code ?? $claim->additional_data['reported_dealer_code'] ?? '', null),
                        new StringCell($claim->additional_data['city'] ?? '', null),
                        new StringCell($claim->additional_data['sales_name'] ?? '', null),
                        new StringCell($claim->category, null),
                        new StringCell($claim->subcategory ?? '', null),
                    ]));
                }

                $sheet->setAutoFilter(new AutoFilter(0, 1, count(self::COLUMNS) - 1, $sheet->getWrittenRowCount()));
            } finally {
                $writer->close();
            }
        }, 'Pengajuan Retur '.now()->format('Y-m-d H-i-s').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
