<?php

namespace App\Http\Requests;

use App\Models\DealerReturn;
use App\Support\DealerReturnSession;
use Illuminate\Foundation\Http\FormRequest;

class ConfirmDealerReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        $claim = $this->route('claim');

        return $claim->status === DealerReturn::AWAITING_DEALER
            && (DealerReturnSession::owns($claim) || $this->hasValidSignature());
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', 'in:approve,decline'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'decision.required' => 'Pilih Setuju atau Tolak.',
            'decision.in' => 'Pilih Setuju atau Tolak.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->hasValidSignature() ? $this->fullUrl() : route('returns.status', $this->route('claim')->token);
    }
}
