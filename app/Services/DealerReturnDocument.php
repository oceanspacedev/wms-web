<?php

namespace App\Services;

use App\Models\DealerReturn;
use App\Support\DealerReturnForm;
use DOMDocument;
use Dompdf\Dompdf;
use RuntimeException;
use ZipArchive;

final class DealerReturnDocument
{
    private const DOCUMENT = 'word/document.xml';

    public function pdf(DealerReturn $claim): string
    {
        $pdf = new Dompdf;
        $pdf->setPaper('A4');
        $pdf->loadHtml(view('dealer-returns.print', [
            'claim' => $claim, 'pages' => $this->pages($claim), 'pdf' => true,
        ])->render(), 'UTF-8');
        $pdf->render();
        $pdf->getCanvas()->page_text(36, 814, $claim->number().'     /     Halaman {PAGE_NUM} dari {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('Helvetica'), 8);

        return $pdf->output();
    }

    public function word(DealerReturn $claim): string
    {
        $path = tempnam(sys_get_temp_dir(), 'retur-');
        if ($path === false) {
            throw new RuntimeException('Berkas sementara tidak tersedia.');
        }

        try {
            $archive = new ZipArchive;
            if (! copy(resource_path('dealer-return.docx'), $path) || $archive->open($path) !== true) {
                throw new RuntimeException('Templat retur tidak dapat dibuka.');
            }

            try {
                $saved = $archive->addFromString(self::DOCUMENT, $this->fill($archive, $claim));
            } finally {
                $closed = $archive->close();
            }
            if (! $saved || ! $closed || ($bytes = file_get_contents($path)) === false) {
                throw new RuntimeException('Formulir retur tidak dapat disimpan.');
            }

            return $bytes;
        } finally {
            unlink($path);
        }
    }

    /** @return list<list<array{type: string, text?: string, rows?: list<list<string>>}>> */
    public function pages(DealerReturn $claim): array
    {
        $archive = new ZipArchive;
        if ($archive->open(resource_path('dealer-return.docx'), ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Templat retur tidak dapat dibuka.');
        }

        $document = new DOMDocument;
        try {
            $document->loadXML($this->fill($archive, $claim), LIBXML_NONET);
        } finally {
            $archive->close();
        }

        foreach ($document->getElementsByTagName('br') as $break) {
            $break->appendChild($document->createTextNode("\n"));
        }

        $pages = [[]];
        $page = 0;
        $table = 0;
        $types = ['meta', 'dealer', 'unit', 'imei', 'imei', 'options', 'complaint', 'condition', 'options', 'signatures', 'inspection'];
        foreach ($document->getElementsByTagName('body')->item(0)->childNodes as $block) {
            if ($block->localName === 'p' && $block->textContent !== '') {
                if ($block->getElementsByTagName('pageBreakBefore')->length) {
                    $pages[] = [];
                    $page++;
                }
                $type = match (true) {
                    $block->getElementsByTagName('pStyle')->length > 0 => 'heading',
                    $block->getElementsByTagName('b')->length > 0 => 'title',
                    $block->getElementsByTagName('i')->length > 0 => $table === 0 ? 'subtitle' : 'hint',
                    default => 'paragraph',
                };
                $pages[$page][] = ['type' => $type, 'text' => $block->textContent];
            }
            if ($block->localName !== 'tbl') {
                continue;
            }
            $rows = [];
            foreach ($block->getElementsByTagName('tr') as $row) {
                $values = [];
                foreach ($row->getElementsByTagName('tc') as $cell) {
                    $lines = [];
                    foreach ($cell->getElementsByTagName('p') as $paragraph) {
                        $lines[] = $paragraph->textContent;
                    }
                    $values[] = implode("\n", $lines);
                }
                $rows[] = $values;
            }
            $pages[$page][] = ['type' => $types[$table++], 'rows' => $rows];
        }

        return $pages;
    }

    private function fill(ZipArchive $archive, DealerReturn $claim): string
    {
        $template = $archive->getFromName(self::DOCUMENT);
        if ($template === false) {
            throw new RuntimeException('Isi templat retur tidak ditemukan.');
        }

        $data = $claim->additional_data ?? [];
        $history = collect($claim->history);
        $received = $history->firstWhere('status', 'awaiting_inspection');
        $inspection = $history->firstWhere('status', 'completed');
        $date = $claim->created_at->format('d/m/Y');
        $values = [
            'number' => $claim->number(), 'submitted' => $date,
            'dealer' => $claim->dealer, 'code' => $data['reported_dealer_code'] ?? $claim->dealer_code,
            'pic' => $claim->pic, 'phone' => $claim->localPhone(),
            'brand' => $claim->brand, 'product' => $claim->product, 'invoice' => $claim->invoice,
            'purchased_at' => $claim->purchased_at?->format('d/m/Y'), 'complaint' => $claim->complaint,
            'other_damage' => $data['other_damage'] ?? str_repeat('.', 32),
            'service_location' => $data['service_location'] ?? str_repeat('.', 45),
            'receiver' => $received['by'] ?? '', 'received' => substr($received['at'] ?? '', 0, 10),
            'sent' => '', 'inspector' => $inspection['by'] ?? '',
            'imei_match' => match ($inspection['inspection']['imei_match'] ?? null) {
                'yes' => 'Ya',
                'no' => 'Tidak',
                default => '',
            },
            'result' => $inspection['inspection']['findings'] ?? DealerReturn::RESOLUTIONS[$claim->resolution] ?? '',
            'decision' => match ($claim->eligibility()) {
                'eligible' => 'Diterima',
                'ineligible' => 'Ditolak',
                default => '',
            },
            'note' => $inspection['note'] ?? $history->firstWhere('status', 'rejected')['note'] ?? '',
        ];
        foreach (['address', 'city', 'sales_name', 'color', 'memory', 'serial_number'] as $key) {
            $values[$key] = $data[$key] ?? '';
        }
        foreach (['activated_at', 'damage_discovered_at'] as $key) {
            $values[$key] = implode('/', array_reverse(explode('-', $data[$key] ?? '')));
        }
        foreach (['imei_1' => $claim->imei, 'imei_2' => $data['imei_2'] ?? ''] as $key => $imei) {
            for ($index = 0; $index < 15; $index++) {
                $values[$key.'.'.$index] = $imei[$index] ?? '';
            }
        }
        foreach (DealerReturnForm::MULTIPLE + DealerReturnForm::SINGLE as $key => $options) {
            foreach ($options as $index => $label) {
                $values[$key.'.'.$index] = in_array($label, (array) ($data[$key] ?? []), true) ? '☑' : '☐';
            }
        }

        $replacements = [];
        foreach ($values as $key => $value) {
            $escaped = htmlspecialchars((string) $value, ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
            $replacements['{{'.$key.'}}'] = preg_replace('/\R/u', '</w:t><w:br/><w:t>', $escaped);
        }

        return strtr($template, $replacements);
    }
}
