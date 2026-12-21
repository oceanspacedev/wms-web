<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappOtp extends Model
{
    public const PURPOSE_LOGIN = 'login';

    public const PURPOSE_UPDATE_WHATSAPP = 'update_whatsapp';

    public const PURPOSE_DEALER_RETURN = 'dealer_return';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'whatsapp_number',
        'purpose',
        'otp_hash',
        'expires_at',
        'verified_at',
        'attempt_count',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'attempt_count' => 'integer',
        ];
    }
}
