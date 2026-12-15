<?php

namespace App\Services;

use App\Jobs\SendUserAccountActivatedWhatsAppJob;
use App\Models\Depo;
use App\Models\User;
use App\Support\WhatsAppNumber;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Buat akun aplikasi WMS dari template Excel yang berisi nama lengkap dan nomor WhatsApp, plus depo & role/jabatan (opsional).
 * Email dibiarkan kosong; username dibuat dari nama, dan password awal hanya dikirim ke WhatsApp.
 * Pemetaan role otomatis: "Admin" -> role Admin, "Kurir" / "Driver" / kosong -> Panel User, "Gudang" -> Gudang.
 * Akun yang nomor WhatsApp-nya sudah terdaftar tidak dibuat ulang, hanya depo/role-nya yang diperbarui.
 */
class UserSpreadsheetImporter
{
    /**
     * Kolom template; tanda * menandai kolom wajib.
     *
     * @var list<string>
     */
    public const HEADERS = ['Nama Lengkap*', 'Nomor WhatsApp*', 'Depo', 'Role / Jabatan'];

    /**
     * Header kolom opsional yang dikenali sebagai penentu role/jabatan.
     *
     * @var list<string>
     */
    private const ROLE_HEADERS = ['role / jabatan', 'role/jabatan', 'role', 'jabatan', 'akses'];

    public function __construct(private ImportedAccountCreator $accounts) {}

    /**
     * Template kosong tanpa baris contoh, supaya tidak ada akun contoh yang ikut terbuat kalau lupa dihapus.
     */
    public function template(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $options = new Options;
            $options->setColumnWidth(35, 1, 2);
            $options->setColumnWidth(20, 3, 4);

            $writer = new Writer($options);
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues(self::HEADERS, (new Style)->setFontBold()));
            $writer->close();
        }, 'Template Import Pengguna.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Semua akun dibuat dalam satu transaksi: kalau gagal di tengah jalan, tidak ada akun yang tersimpan.
     * Nomor WhatsApp yang sudah dipakai akun lain tidak dibuat ulang (hanya depo/role-nya diperbarui), jadi file yang sama aman diimpor ulang.
     *
     * @return array{
     *     created: list<string>,
     *     existing: list<string>,
     *     incomplete: list<string>,
     *     depo_updated: list<string>,
     *     role_updated: list<string>,
     *     unknown_depo: list<string>,
     *     unknown_role: list<string>
     * }
     */
    public function import(string $path, bool $sendWhatsApp = true): array
    {
        $rows = $this->rows($path);

        return DB::transaction(function () use ($rows, $sendWhatsApp): array {
            $result = [
                'created' => [],
                'existing' => [],
                'incomplete' => [],
                'depo_updated' => [],
                'role_updated' => [],
                'unknown_depo' => [],
                'unknown_role' => [],
            ];
            $messages = [];
            $superAdminRoleName = Utils::getSuperAdminName();

            foreach ($rows as $rowNumber => [$name, $whatsApp, $depoText, $roleText]) {
                $whatsAppNumber = WhatsAppNumber::normalize($whatsApp);

                if ($name === '' || ! WhatsAppNumber::isValid($whatsAppNumber)) {
                    $result['incomplete'][] = $name !== '' ? $name : "Baris {$rowNumber}";

                    continue;
                }

                // Depo diketik nama atau kode (Palembang / GMPLB); yang tidak ada di Master Depo dilewati
                $depo = Depo::findByText($depoText);

                if ($depoText !== '' && $depo === null) {
                    $result['unknown_depo'][] = "{$name} ({$depoText})";

                    continue;
                }

                $role = $this->resolveRole($roleText);

                if ($roleText !== '' && $role === null) {
                    $result['unknown_role'][] = "{$name} ({$roleText})";

                    continue;
                }

                $user = User::query()->where('whatsapp_number', $whatsAppNumber)->first();

                if ($user !== null) {
                    $updated = false;

                    if ($depo !== null && $user->depo_id !== $depo->id) {
                        $user->update(['depo_id' => $depo->id]);
                        $result['depo_updated'][] = $name;
                        $updated = true;
                    }

                    // Role akun lama hanya diperbarui jika kolom Role / Jabatan diisi dan akun bukan super_admin
                    if ($roleText !== '' && $role !== null && ! $user->hasRole($superAdminRoleName)) {
                        $currentRoles = $user->getRoleNames()->all();

                        if ($currentRoles !== [$role->name]) {
                            $user->syncRoles([$role]);
                            $result['role_updated'][] = $name;
                            $updated = true;
                        }
                    }

                    if (! $updated) {
                        $result['existing'][] = $name;
                    }

                    continue;
                }

                $messages[] = $this->accounts->create($name, $whatsAppNumber, null, $name, 'user', $depo?->id, $role);

                $result['created'][] = $name;
            }

            if ($sendWhatsApp) {
                SendUserAccountActivatedWhatsAppJob::dispatchOneByOne($messages);
            }

            return $result;
        });
    }

    /**
     * Nama, nomor WhatsApp, depo & role/jabatan per baris sheet pertama, dengan nomor baris Excel sebagai key. Baris kosong dilewati.
     *
     * @return array<int, array{string, string, string, string}>
     */
    private function rows(string $path): array
    {
        $reader = new Reader;

        try {
            $reader->open($path);
        } catch (OpenSpoutException) {
            throw new RuntimeException('File bukan Excel (.xlsx) yang valid.');
        }

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rowIterator = $sheet->getRowIterator();

                try {
                    return $this->sheetRows($rowIterator);
                } finally {
                    try {
                        while ($rowIterator->valid()) {
                            $rowIterator->next();
                        }
                    } catch (Throwable) {
                    }
                }
            }
        } finally {
            $reader->close();
        }

        return [];
    }

    /**
     * @param  iterable<int, Row>  $sheetRows
     * @return array<int, array{string, string, string, string}>
     */
    private function sheetRows(iterable $sheetRows): array
    {
        $columns = null;
        $rows = [];

        foreach ($sheetRows as $rowNumber => $row) {
            $cells = array_map($this->cellText(...), $row->toArray());

            if ($columns === null) {
                // Header dicocokkan tanpa membedakan huruf besar/kecil dan tanda *
                $headers = array_map(fn (string $cell): string => Str::lower(Str::squish(str_replace('*', '', $cell))), $cells);
                $name = array_search('nama lengkap', $headers, true);
                $whatsApp = array_search('nomor whatsapp', $headers, true);

                if ($name === false || $whatsApp === false) {
                    throw new RuntimeException('Kolom "Nama Lengkap" dan "Nomor WhatsApp" tidak ditemukan di baris pertama. Gunakan template import pengguna.');
                }

                // Kolom Depo dan Role / Jabatan opsional agar template lama tetap bisa dipakai
                $roleColumn = false;

                foreach (self::ROLE_HEADERS as $roleHeader) {
                    $found = array_search($roleHeader, $headers, true);

                    if ($found !== false) {
                        $roleColumn = $found;

                        break;
                    }
                }

                $columns = [$name, $whatsApp, array_search('depo', $headers, true), $roleColumn];

                continue;
            }

            $values = [
                Str::squish($cells[$columns[0]] ?? ''),
                $cells[$columns[1]] ?? '',
                $columns[2] === false ? '' : Str::squish($cells[$columns[2]] ?? ''),
                $columns[3] === false ? '' : Str::squish($cells[$columns[3]] ?? ''),
            ];

            if ($values !== ['', '', '', '']) {
                $rows[$rowNumber] = $values;
            }
        }

        return $rows;
    }

    /**
     * Terjemahkan teks Role / Jabatan dari Excel ke role Spatie (guard web).
     * Super Admin sengaja tidak bisa di-assign lewat import Excel demi keamanan.
     */
    private function resolveRole(string $roleText): ?Role
    {
        $panelUserName = Utils::getPanelUserRoleName();

        if ($roleText === '') {
            return Role::firstOrCreate(['name' => $panelUserName, 'guard_name' => 'web']);
        }

        $normalized = Str::lower(Str::squish(str_replace(['_', '-'], ' ', $roleText)));
        $superAdminNormalized = Str::lower(Str::squish(str_replace(['_', '-'], ' ', Utils::getSuperAdminName())));

        if ($normalized === $superAdminNormalized || $normalized === 'superadmin') {
            return null;
        }

        if (in_array($normalized, ['kurir', 'driver', 'courier', 'panel user', 'paneluser'], true)) {
            return Role::firstOrCreate(['name' => $panelUserName, 'guard_name' => 'web']);
        }

        $targetAlias = match (true) {
            in_array($normalized, ['admin', 'admin depo', 'admin gudang', 'admin cabang'], true) => 'admin',
            $normalized === 'gudang' => 'gudang',
            default => null,
        };

        $existingRoles = Role::query()->where('guard_name', 'web')->get();

        foreach ($existingRoles as $existingRole) {
            $existingNormalized = Str::lower(Str::squish(str_replace(['_', '-'], ' ', $existingRole->name)));

            if ($existingNormalized === $superAdminNormalized) {
                continue;
            }

            if ($existingNormalized === $normalized || ($targetAlias !== null && $existingNormalized === $targetAlias)) {
                return $existingRole;
            }
        }

        if ($targetAlias !== null) {
            return Role::firstOrCreate(['name' => $targetAlias, 'guard_name' => 'web']);
        }

        return null;
    }

    /**
     * Nomor yang diketik tanpa format teks dibaca Excel sebagai angka (mis. 81234567890 atau 6.28123E+12).
     */
    private function cellText(mixed $value): string
    {
        return match (true) {
            is_float($value) => number_format($value, 0, '', ''),
            is_scalar($value) => trim((string) $value),
            default => '',
        };
    }
}
