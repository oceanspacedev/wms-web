<?php

namespace App\Services\Corrections;

use RuntimeException;

/**
 * Perbaikan atau keputusan yang ditolak aturan. Pesannya untuk orang; status mengikuti HTTP (404 tidak terlihat,
 * 403 bukan haknya, 409 bentrok dengan keadaan saat ini, 422 isiannya), field menunjuk kolom bila ada.
 */
class CorrectionRefused extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $field = null, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function notVisible(): self
    {
        return new self('Data tidak ditemukan.', status: 404);
    }

    public static function nothingChanged(): self
    {
        return new self('Belum ada yang diubah.', 'record');
    }

    public static function stillPending(): self
    {
        return new self('Masih ada perbaikan yang menunggu persetujuan. Tunggu sampai diputuskan, atau batalkan dulu.', status: 409);
    }

    public static function alreadyDecided(): self
    {
        return new self('Perbaikan ini sudah diputuskan atau dibatalkan.', status: 409);
    }

    public static function ownCorrection(): self
    {
        return new self('Perbaikan Anda sendiri harus diputuskan orang lain.', status: 403);
    }

    public static function notYourTurn(): self
    {
        return new self('Belum giliran Anda memutuskan perbaikan ini.', status: 403);
    }

    public static function changedMeanwhile(): self
    {
        return new self('Data sudah berubah sejak diajukan. Tolak perbaikan ini supaya bisa dikirim ulang.', status: 409);
    }

    public static function recordGone(): self
    {
        return new self('Data ini sudah dihapus. Tolak perbaikan ini.', status: 409);
    }
}
