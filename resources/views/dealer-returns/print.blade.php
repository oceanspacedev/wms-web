<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Formulir Retur {{ $claim->number() }}</title>
    <style>
        @page { size: A4; margin: 12.7mm; }
        @unless ($pdf ?? false)
        @page { @bottom-right { content: "{{ $claim->number() }} · Halaman " counter(page) " dari " counter(pages); font: 8pt Arial; } }
        @endunless
        * { box-sizing: border-box; }
        body { margin: 0; color: #000; background: #edf0f3; font: 9.5pt/1.16 Arial, sans-serif; }
        nav { position: sticky; top: 0; display: flex; align-items: center; justify-content: center; gap: 1.5rem; padding: 1rem; background: white; font: 14px Arial; }
        a { color: #1f4e79; }
        button { padding: 10px 18px; font: inherit; font-weight: bold; background: #1f4e79; color: white; border: none; border-radius: 5px; cursor: pointer; }
        article { background: white; margin: 6mm auto; width: 210mm; min-height: 297mm; padding: 12.7mm; }
        p { margin: 0; }
        .title { text-align: center; font-size: 15pt; font-weight: bold; }
        .subtitle { text-align: center; font-style: italic; margin-bottom: 6pt; }
        .hint { font-size: 8.5pt; font-style: italic; }
        .heading { color: #1f4e79; font-size: 11pt; font-weight: bold; margin: 9pt 0 4pt; break-after: avoid; }
        .heading:first-child { margin-top: 0; }
        .paragraph { margin-bottom: 3pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        tr { break-inside: avoid; }
        td { border: .5pt solid #808080; padding: 2.5pt 4.5pt; overflow-wrap: anywhere; white-space: pre-wrap; }
        .meta td:first-child, .dealer td:first-child, .unit td:first-child, .inspection td:first-child, .condition td:first-child { width: 30.575%; }
        .meta td:first-child, .dealer td:first-child, .unit td:first-child, .inspection td:first-child, .condition td:first-child, .imei td:first-child, .signatures tr:first-child td { font-weight: bold; background: #f2f2f2; }
        .meta td, .dealer td, .unit td { height: 23.5pt; }
        .imei { margin-top: 11pt; }
        .imei td:first-child { width: 21%; }
        .signatures tr:first-child { text-align: center; }
        .imei td, .condition td { height: 26pt; }
        .complaint td { height: 80pt; }
        .options td { height: 18pt; }
        .inspection td { height: 27pt; }
        .signatures { margin-top: 6pt; }
        @if ($pdf ?? false)
        body { background: white; font: 8.6pt/1.12 "DejaVu Sans", sans-serif; }
        article { display: block; margin: 0; width: auto; min-height: 0; padding: 0; }
        article + article { page-break-before: always; }
        .title { font-size: 14pt; }
        .heading { font-size: 10.5pt; margin: 8pt 0 3pt; page-break-after: avoid; }
        .subtitle, .hint { font-size: 8pt; }
        td { padding: 2pt 4pt; vertical-align: middle; word-wrap: break-word; }
        .meta td, .dealer td, .unit td { height: 18pt; }
        .imei td { height: 21pt; padding: 2pt; text-align: center; }
        .imei td:first-child { text-align: left; padding-left: 4pt; }
        .options td { height: 14pt; }
        .condition td { height: 20pt; }
        .inspection td { height: 21pt; }
        .complaint td { height: 72pt; }
        .signatures { page-break-inside: avoid; }
        .signatures td { font-size: 8pt; }
        .signatures tr:last-child td { height: 116pt; vertical-align: bottom; }
        @else
        @media screen and (max-width: 210mm) {
            article { width: 100%; padding: 4vw; min-height: 0; }
            .imei td { padding: 2pt 0; text-align: center; }
        }
        @media print {
            body { background: white; print-color-adjust: exact; }
            nav { display: none; }
            article { width: auto; min-height: 0; margin: 0; padding: 0; }
            article + article { break-before: page; }
        }
        @endif
    </style>
</head>
<body>
    @unless ($pdf ?? false)
    <nav>
        <a href="{{ route('returns.pdf', $claim->token) }}">Unduh PDF</a>
        <a href="{{ route('returns.word', $claim->token) }}">Unduh Word</a>
        <button type="button" onclick="window.print()">Cetak / Simpan PDF</button>
    </nav>
    @endunless
    @foreach ($pages as $page)
        <article>
            @foreach ($page as $block)
                @isset($block['rows'])
                    <table class="{{ $block['type'] }}">
                        @foreach ($block['rows'] as $row)
                            <tr>
                                @foreach ($row as $value)
                                    <td>{{ $value }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </table>
                @else
                    <p class="{{ $block['type'] }}">{{ $block['text'] }}</p>
                @endisset
            @endforeach
        </article>
    @endforeach
</body>
</html>
