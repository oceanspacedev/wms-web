<?php

namespace App\Http\Requests;

use App\Models\DealerReturn;
use App\Support\DealerReturnSession;
use Illuminate\Foundation\Http\FormRequest;

class UploadSignedDealerReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        $claim = $this->route('claim');

        return $claim->status === DealerReturn::AWAITING_SIGNATURES
            && (DealerReturnSession::owns($claim) || $this->hasValidSignature());
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'signed_form' => ['bail', 'required', 'image', 'mimes:jpg,jpeg,png', 'max:5120', 'dimensions:min_width=1,min_height=1'],
            'confirmed' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'signed_form.required' => 'Pilih foto formulir yang sudah ditandatangani dan distempel.',
            'signed_form.image' => 'Gunakan foto berformat JPG atau PNG.',
            'signed_form.mimes' => 'Gunakan foto berformat JPG atau PNG.',
            'signed_form.max' => 'Ukuran foto maksimal 5 MB.',
            'signed_form.dimensions' => 'Foto tidak dapat dibaca. Pilih foto JPG atau PNG yang lain.',
            'signed_form.uploaded' => 'Foto gagal diunggah. Pilih ulang foto maksimal 5 MB.',
            'confirmed.accepted' => 'Konfirmasi bahwa kedua tanda tangan dan stempel terlihat jelas.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->hasValidSignature() ? $this->fullUrl() : route('returns.status', $this->route('claim')->token);
    }
}
