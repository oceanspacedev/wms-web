<?php

namespace App\Services\NotaOcr;

/**
 * Provider AI menolak atau tidak bisa dihubungi (API key, kuota, server sibuk, koneksi). Bukan kesalahan fotonya:
 * surat jalan tidak dicatat gagal dan tetap antre, putaran berhenti sampai provider bisa dipakai lagi.
 */
class NotaProviderUnavailable extends NotaExtractionException
{
    /** Status HTTP yang berasal dari provider atau akunnya, bukan dari foto yang dikirim (400/413/422 tetap masalah foto). */
    public static function isProviderStatus(int $status): bool
    {
        return in_array($status, [401, 402, 403, 404, 408, 409, 429], true) || $status >= 500;
    }
}
