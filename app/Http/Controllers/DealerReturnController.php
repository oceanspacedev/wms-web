<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDealerReturnRequest;
use App\Jobs\SendDealerReturnWhatsAppJob;
use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use App\Models\WhatsappOtp;
use App\Services\WhatsAppOtpService;
use App\Support\WhatsAppNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class DealerReturnController extends Controller
{
    private const TRACK_PHONE_SESSION = 'dealer_return_phone';

    private const TRACK_OTP_PHONE_SESSION = 'dealer_return_otp_phone';

    public function create(): View
    {
        $categories = DealerReturnCategory::activeRoots();
        $configurations = [];
        foreach ($categories as $category) {
            if ($category->activeChildren->isEmpty()) {
                $configurations[$category->code] = $category->formFields();
            }
            foreach ($category->activeChildren as $child) {
                $configurations[$child->code] = $child->formFields();
            }
        }

        return view('dealer-returns.form', [
            'claim' => null, 'categories' => $categories, 'configurations' => $configurations,
        ]);
    }

    public function store(StoreDealerReturnRequest $request): RedirectResponse
    {
        return $this->submit($request, new DealerReturn);
    }

    public function track(Request $request): View
    {
        $verifiedPhone = $request->session()->get(self::TRACK_PHONE_SESSION);
        $pendingPhone = $request->session()->get(self::TRACK_OTP_PHONE_SESSION);

        if (is_string($verifiedPhone) && $verifiedPhone !== '') {
            $claims = DealerReturn::query()
                ->forPhone($verifiedPhone)
                ->latest('id')
                ->get();

            return view('dealer-returns.track', [
                'verifiedPhone' => $verifiedPhone,
                'pendingPhone' => null,
                'claims' => $claims,
            ]);
        }

        return view('dealer-returns.track', [
            'verifiedPhone' => null,
            'pendingPhone' => is_string($pendingPhone) && $pendingPhone !== '' ? $pendingPhone : null,
            'claims' => null,
        ]);
    }

    public function sendTrackOtp(Request $request, WhatsAppOtpService $otpService): RedirectResponse
    {
        $rawPhone = $request->input('phone') ?? $request->session()->get(self::TRACK_OTP_PHONE_SESSION);
        $number = WhatsAppNumber::normalize(is_scalar($rawPhone) ? (string) $rawPhone : null);

        if (! WhatsAppNumber::isValid($number)) {
            return to_route('returns.track')
                ->withInput()
                ->withErrors(['phone' => 'Gunakan nomor WhatsApp yang valid, misalnya 081234567890.']);
        }

        if (! DealerReturn::query()->forPhone($number)->exists()) {
            return to_route('returns.track')
                ->withInput()
                ->withErrors(['phone' => 'Nomor WhatsApp ini belum memiliki pengajuan retur.']);
        }

        try {
            $otpService->issue(null, $number, WhatsappOtp::PURPOSE_DEALER_RETURN);
        } catch (Throwable) {
            return to_route('returns.track')
                ->withInput()
                ->withErrors(['phone' => 'OTP belum bisa dikirim ke WhatsApp. Coba lagi sebentar lagi.']);
        }

        $request->session()->put(self::TRACK_OTP_PHONE_SESSION, $number);

        return to_route('returns.track')
            ->with('status', 'Kode OTP 6 digit telah dikirim ke WhatsApp '.WhatsAppNumber::mask($number).'.');
    }

    public function verifyTrackOtp(Request $request, WhatsAppOtpService $otpService): RedirectResponse
    {
        $pendingPhone = $request->session()->get(self::TRACK_OTP_PHONE_SESSION);
        $number = is_string($pendingPhone) && $pendingPhone !== ''
            ? $pendingPhone
            : WhatsAppNumber::normalize(is_scalar($request->input('phone')) ? (string) $request->input('phone') : null);

        if (! WhatsAppNumber::isValid($number)) {
            return to_route('returns.track')
                ->withErrors(['phone' => 'Masukkan nomor WhatsApp terlebih dahulu.']);
        }

        $otp = preg_replace('/\D+/', '', (string) $request->input('otp', '')) ?? '';

        if (strlen($otp) !== 6) {
            return to_route('returns.track')
                ->withErrors(['otp' => 'Masukkan 6 digit kode OTP dari WhatsApp.']);
        }

        $verified = $otpService->verify(null, $number, WhatsappOtp::PURPOSE_DEALER_RETURN, $otp);

        if (! $verified) {
            return to_route('returns.track')
                ->withErrors(['otp' => 'Kode OTP tidak sesuai atau sudah kedaluwarsa.']);
        }

        $request->session()->regenerate();
        $request->session()->forget(self::TRACK_OTP_PHONE_SESSION);
        $request->session()->put(self::TRACK_PHONE_SESSION, $number);

        return to_route('returns.track');
    }

    public function logoutTrack(Request $request): RedirectResponse
    {
        $request->session()->forget([self::TRACK_PHONE_SESSION, self::TRACK_OTP_PHONE_SESSION]);

        return to_route('returns.track');
    }

    public function status(DealerReturn $claim): View
    {
        if ($claim->status === 'revision') {
            return view('dealer-returns.form', [
                'claim' => $claim,
                'configurations' => [$claim->category => $claim->submissionFields()],
            ]);
        }

        return view('dealer-returns.status', compact('claim'));
    }

    public function revise(StoreDealerReturnRequest $request, DealerReturn $claim): RedirectResponse
    {
        return $this->submit($request, $claim);
    }

    private function submit(StoreDealerReturnRequest $request, DealerReturn $claim): RedirectResponse
    {
        $isNew = ! $claim->exists;
        $keys = $request->evidenceKeys();
        $uploaded = [];
        $old = $claim->evidence ?? [];
        try {
            foreach ($keys as $key) {
                if ($request->hasFile($key)) {
                    $path = $request->file($key)->store('dealer-returns', 'local');
                    if (! $path) {
                        throw ValidationException::withMessages([$key => 'Bukti gagal disimpan. Silakan coba lagi.']);
                    }
                    $uploaded[$key] = $path;
                }
            }
            $claim = DB::transaction(function () use ($claim, $request, $keys, $uploaded): DealerReturn {
                if ($claim->exists) {
                    $claim = DealerReturn::query()->lockForUpdate()->findOrFail($claim->id);
                    abort_unless($claim->status === 'revision', 409);
                }
                $claim->fill($request->safe()->only($claim->getFillable()));
                if (! $claim->exists) {
                    $claim->category_label = $request->categoryLabel();
                    $claim->subcategory = $request->validated('subcategory') ?: null;
                    $claim->form_fields = $request->formFields();
                    $claim->additional_data = array_filter($request->safe()->except($keys),
                        fn (string $key): bool => str_starts_with($key, 'extra_'), ARRAY_FILTER_USE_KEY);
                }
                $claim->evidence = $uploaded + ($claim->evidence ?? []);
                $claim->transition('pending');

                return $claim;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete(array_values($uploaded));
            if ($exception instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['imei' => 'Retur untuk IMEI ini sudah diajukan. Silakan cek status pengajuan sebelumnya.']);
            }
            throw $exception;
        }
        Storage::disk('local')->delete(array_values(array_intersect_key($old, $uploaded)));

        if ($isNew) {
            SendDealerReturnWhatsAppJob::dispatch((int) $claim->id, SendDealerReturnWhatsAppJob::EVENT_SUBMITTED)->afterCommit();

            return to_route('returns.status', $claim->token)->with('submitted_return_id', $claim->id);
        }

        return to_route('returns.status', $claim->token);
    }

    public function inspectionPhoto(DealerReturn $claim): BinaryFileResponse
    {
        abort_unless($claim->resolution === 'unchanged' && in_array($claim->status, ['awaiting_handover', 'completed'], true), 404);

        return $this->evidenceFile($claim, 'inspection');
    }

    public function evidence(DealerReturn $claim, string $key): BinaryFileResponse
    {
        Gate::authorize('view', $claim);

        return $this->evidenceFile($claim, $key);
    }

    private function evidenceFile(DealerReturn $claim, string $key): BinaryFileResponse
    {
        abort_unless(isset($claim->evidence[$key]), 404);

        return response()->file(Storage::disk('local')->path($claim->evidence[$key]), [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
