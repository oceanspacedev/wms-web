<?php

namespace App\Support;

use App\Models\AppSetting;
use Illuminate\Support\Arr;

final class DealerReturnForm
{
    public const SETTING = 'dealer_return_form';

    public const TITLE = 'Formulir Retur Handphone Dealer';

    public const DESCRIPTION = 'Satu formulir untuk satu unit. Nomor retur dan tanggal pengajuan terisi otomatis.';

    public const GROUPS = [
        'Data dealer' => ['dealer', 'reported_dealer_code', 'address', 'city', 'pic', 'phone', 'sales_name'],
        'Data barang' => ['brand', 'product', 'color', 'memory', 'serial_number', 'invoice', 'purchased_at', 'activated_at', 'damage_discovered_at', 'imei', 'imei_2'],
        'Kerusakan dan kondisi' => ['damage_types', 'complaint', 'unit_status', 'physical_condition', 'included_items', 'serviced', 'account_checks', 'requested_resolution'],
        'Lampiran' => ['receipt', 'damage', 'issue', 'label'],
    ];

    public const GROUP_SLUGS = [
        'dealer' => 'Data dealer',
        'unit' => 'Data barang',
        'condition' => 'Kerusakan dan kondisi',
        'attachments' => 'Lampiran',
    ];

    public const TEXT_EXTRA_TYPES = [
        'text' => 'Jawaban singkat', 'textarea' => 'Paragraf', 'date' => 'Tanggal',
        'select' => 'Satu pilihan', 'multiple' => 'Kotak centang',
    ];

    public const FILE_EXTRA_TYPES = [
        'photo' => 'Foto', 'video' => 'Video',
    ];

    public const EXTRA_TYPES = self::TEXT_EXTRA_TYPES + self::FILE_EXTRA_TYPES;

    public const FIXED = ['dealer', 'pic', 'phone', 'brand', 'product', 'invoice', 'purchased_at', 'imei', 'complaint'];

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

    /** @return array<string, array{label: string, type: string, mode: string, options?: string}> */
    public static function defaults(): array
    {
        $fields = [
            'sales_name' => ['label' => 'Nama Sales', 'type' => 'text', 'mode' => 'optional'],
            'reported_dealer_code' => ['label' => 'Kode Dealer', 'type' => 'text', 'mode' => 'optional'],
            'damage_types' => ['label' => 'Jenis Kerusakan', 'type' => 'multiple', 'mode' => 'optional'],
            'requested_resolution' => ['label' => 'Penyelesaian yang Diajukan', 'type' => 'select', 'mode' => 'optional'],
            'dealer' => ['label' => 'Nama Dealer', 'type' => 'text', 'mode' => 'required'],
            'pic' => ['label' => 'Nama PIC', 'type' => 'text', 'mode' => 'required'],
            'phone' => ['label' => 'No. HP / WhatsApp', 'type' => 'text', 'mode' => 'required'],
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
        foreach (array_merge(...array_values(self::GROUPS)) as $key) {
            if (! isset($fields[$key])) {
                $type = match (true) {
                    isset(self::MULTIPLE[$key]) => 'multiple',
                    isset(self::SINGLE[$key]) => 'select',
                    str_ends_with($key, '_at') => 'date',
                    default => 'text',
                };
                $fields[$key] = ['label' => self::LABELS[$key], 'type' => $type, 'mode' => 'optional'];
            }

            if (isset(self::MULTIPLE[$key])) {
                $fields[$key]['options'] = implode("\n", self::MULTIPLE[$key]);
            } elseif (isset(self::SINGLE[$key])) {
                $fields[$key]['options'] = implode("\n", self::SINGLE[$key]);
            }
        }

        return $fields;
    }

    /** @return array{title: string, description: string, fields: array, group_extras: array<string, list<array<string, mixed>>>, extras: list<array<string, mixed>>} */
    public static function settings(): array
    {
        $saved = json_decode(AppSetting::getValue(self::SETTING, '{}'), true, flags: JSON_THROW_ON_ERROR);
        $defaultGroupExtras = array_fill_keys(array_keys(self::GROUP_SLUGS), []);

        return [
            'title' => $saved['title'] ?? self::TITLE,
            'description' => $saved['description'] ?? self::DESCRIPTION,
            'fields' => array_replace_recursive(self::defaults(), $saved['fields'] ?? []),
            'group_extras' => array_replace($defaultGroupExtras, $saved['group_extras'] ?? []),
            'extras' => $saved['extras'] ?? [],
        ];
    }

    /** @return array<string, array{label: string, type: string, mode: string, group?: string, options?: list<string>}> */
    public static function fields(?array $settings = null): array
    {
        $settings ??= self::settings();
        $fields = [];
        foreach ($settings['fields'] as $key => $field) {
            $resolved = Arr::only($field, ['label', 'type', 'mode']);
            if (in_array($field['type'], ['select', 'multiple'], true) && isset($field['options'])) {
                $options = is_array($field['options']) ? $field['options'] : self::options((string) $field['options']);
                if ($options !== []) {
                    $resolved['options'] = $options;
                }
            }
            $fields[$key] = $resolved;
        }

        $appendExtra = function (array $question, string $group) use (&$fields): void {
            $key = 'extra_'.substr(hash('sha256', $question['type'].'|'.$question['label']), 0, 16);
            $fields[$key] = Arr::only($question, ['label', 'type', 'mode']) + ['group' => $group];
            if (in_array($question['type'], ['select', 'multiple'], true)) {
                $fields[$key]['options'] = self::options((string) ($question['options'] ?? ''));
            }
        };

        foreach (array_keys(self::GROUP_SLUGS) as $slug) {
            foreach ($settings['group_extras'][$slug] ?? [] as $question) {
                $appendExtra($question, $slug);
            }
        }

        foreach ($settings['extras'] ?? [] as $question) {
            $appendExtra($question, 'extra');
        }

        return array_filter($fields, fn (array $field): bool => $field['mode'] !== 'hidden');
    }

    /** @return list<string> */
    public static function options(string $lines): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $lines)), filled(...)));
    }
}
