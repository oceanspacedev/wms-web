<?php

namespace App\Support;

final class DealerReturnForm
{
    public const DEALER = [
        'reported_dealer_code' => 'Kode dealer',
        'address' => 'Alamat',
        'city' => 'Kota',
        'sales_name' => 'Nama sales',
    ];

    public const UNIT = [
        'color' => 'Warna',
        'memory' => 'RAM / Memori',
        'serial_number' => 'Serial Number',
        'activated_at' => 'Tanggal Aktivasi',
        'damage_discovered_at' => 'Tanggal Kerusakan Diketahui',
        'imei_2' => 'IMEI 2',
    ];

    public const CONDITION = [
        'damage_types' => 'Jenis kerusakan',
        'other_damage' => 'Kerusakan lainnya',
        'unit_status' => 'Status unit',
        'physical_condition' => 'Kondisi fisik',
        'included_items' => 'Kelengkapan',
        'serviced' => 'Pernah diservis?',
        'service_location' => 'Tempat servis',
        'account_checks' => 'Akun dan kunci layar',
        'requested_resolution' => 'Penyelesaian yang diajukan',
        'declaration' => 'Pernyataan dealer',
    ];

    public const LABELS = self::DEALER + self::UNIT + self::CONDITION;

    public const MULTIPLE = [
        'damage_types' => [
            'Mati total', 'Tidak bisa mengisi daya', 'Baterai boros / kembung', 'LCD / layar sentuh',
            'Kamera', 'Speaker / mikrofon', 'Sinyal / SIM card', 'Wi-Fi / Bluetooth', 'Tombol fisik',
            'Software (hang, restart, bootloop)', 'Cacat fisik dari dus baru', 'Lainnya',
        ],
        'physical_condition' => ['Mulus', 'Lecet', 'Retak / pecah', 'Penyok', 'Terkena cairan'],
        'included_items' => ['Unit', 'Dus', 'Charger', 'Kabel data', 'Earphone', 'SIM ejector', 'Buku / kartu garansi', 'Softcase', 'Bonus'],
        'account_checks' => ['Akun Google / iCloud sudah logout', 'Kunci layar sudah dihapus'],
    ];

    public const SINGLE = [
        'unit_status' => ['Segel utuh', 'Sudah dibuka, belum terjual', 'Sudah dipakai konsumen'],
        'serviced' => ['Belum', 'Pernah'],
        'requested_resolution' => ['Ganti unit baru', 'Perbaikan (servis)', 'Potong tagihan / nota kredit', 'Pengembalian dana'],
    ];

    public const DECLARATION = 'Kami menyatakan data di atas benar. Kami memahami bahwa retur diproses setelah unit diperiksa gudang dan dapat ditolak bila tidak sesuai ketentuan retur. Data pribadi di dalam unit sudah dicadangkan dan dihapus.';

    /** @return array<string, array{label: string, type: string, mode: string}> */
    public static function fields(): array
    {
        return [
            'brand' => ['label' => 'Merek', 'type' => 'text', 'mode' => 'required'],
            'product' => ['label' => 'Type / Model', 'type' => 'text', 'mode' => 'required'],
            'invoice' => ['label' => 'No. Invoice / Surat Jalan', 'type' => 'text', 'mode' => 'required'],
            'purchased_at' => ['label' => 'Tanggal Pembelian', 'type' => 'date', 'mode' => 'required'],
            'imei' => ['label' => 'IMEI 1', 'type' => 'text', 'mode' => 'required'],
            'complaint' => ['label' => 'Detail Kerusakan', 'type' => 'text', 'mode' => 'required'],
            'receipt' => ['label' => 'Salinan invoice', 'type' => 'photo', 'mode' => 'required'],
            'damage' => ['label' => 'Foto kerusakan', 'type' => 'photo', 'mode' => 'optional'],
            'issue' => ['label' => 'Video kerusakan', 'type' => 'video', 'mode' => 'optional'],
            'label' => ['label' => 'Foto label IMEI', 'type' => 'photo', 'mode' => 'required'],
        ];
    }
}
