<?php

namespace App\Support;

use App\Models\DealerReturn;

final class DealerReturnSession
{
    public const PHONE = 'dealer_return_phone';

    public const SUBMISSIONS = 'dealer_return_submissions';

    public static function owns(DealerReturn $claim): bool
    {
        $phone = session(self::PHONE);

        return in_array($claim->token, session(self::SUBMISSIONS, []), true)
            || (filled($phone) && $phone === WhatsAppNumber::normalize($claim->phone));
    }
}
