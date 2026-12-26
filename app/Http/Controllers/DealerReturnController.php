<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDealerReturnRequest;
use App\Http\Requests\UploadSignedDealerReturnRequest;
use App\Jobs\SendDealerReturnWhatsAppJob;
use App\Models\DealerReturn;
use App\Models\WhatsappOtp;
use App\Services\DealerReturnDocument;
use App\Services\WhatsAppOtpService;
use App\Support\DealerReturnForm;
use App\Support\DealerReturnSession;
use App\Support\WhatsAppNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class DealerReturnController extends Controller
{
    private const TRACK_OTP_PHONE_SESSION = 'dealer_return_otp_phone';

    public function create(): View
    {
        $settings = DealerReturnForm::settings();

        return view('dealer-returns.form', [
            'claim' => null, 'fields' => DealerReturnForm::fields($settings),
            'title' => $settings['title'], 'description' => $settings['description'],
        ]);
    }

    public function store(StoreDealerReturnRequest $request): RedirectResponse
    {
        return $this->submit($request, new DealerReturn);
    }

    public function track(Request $request): View
    {
        $verifiedPhone = $request->session()->get(DealerReturnSession::PHONE);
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

        $tokens = $request->session()->get(DealerReturnSession::SUBMISSIONS, []);

        return view('dealer-returns.track', [
            'verifiedPhone' => null,
            'pendingPhone' => is_string($pendingPhone) && $pendingPhone !== '' ? $pendingPhone : null,
            'claims' => $tokens && ! $pendingPhone
                ? DealerReturn::query()->whereIn('token', $tokens)->latest('id')->get()
                : collect(),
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
        $request->session()->put(DealerReturnSession::PHONE, $number);

        return to_route('returns.track');
    }

    public function logoutTrack(Request $request): RedirectResponse
    {
        $request->session()->forget([DealerReturnSession::PHONE, self::TRACK_OTP_PHONE_SESSION, DealerReturnSession::SUBMISSIONS]);

        return to_route('returns.track');
    }

    public function status(DealerReturn $claim): View
    {
        if ($claim->status === 'revision') {
            return view('dealer-returns.form', [
                'claim' => $claim,
                'fields' => $claim->submissionFields(),
            ]);
        }

        return $this->statusView($claim);
    }

    public function uploadPage(Request $request, DealerReturn $claim): View|RedirectResponse
    {
        if ($claim->status !== DealerReturn::AWAITING_SIGNATURES) {
            return to_route('returns.status', $claim->token);
        }

        if (! $request->hasValidSignature()) {
            return to_route('returns.track')->withErrors(['link' => 'Tautan unggah tidak berlaku. Buka pengajuan melalui Cek status retur.']);
        }

        return $this->statusView($claim, $request->fullUrl());
    }

    private function statusView(DealerReturn $claim, ?string $uploadUrl = null): View
    {
        $owner = DealerReturnSession::owns($claim);
        $admin = Gate::allows('view', $claim);

        return view('dealer-returns.status', [
            'claim' => $claim,
            'canSeeDetails' => $owner || $admin,
            'canPrint' => $this->canPrint($claim),
            'uploadUrl' => $uploadUrl ?? ($owner ? route('returns.signed-form', $claim->token) : null),
        ]);
    }

    private function canPrint(DealerReturn $claim): bool
    {
        return ($claim->canDealerPrint() && DealerReturnSession::owns($claim)) || Gate::allows('view', $claim);
    }

    public function downloadPdf(Request $request, DealerReturn $claim, DealerReturnDocument $document): Response|RedirectResponse
    {
        if (! $this->canPrint($claim)) {
            abort_unless($claim->canDealerPrint() && $request->has('signature'), 403);
            if (! $request->hasValidSignature()) {
                return to_route('returns.track')->withErrors(['link' => 'Tautan PDF tidak berlaku. Unduh kembali melalui Cek status retur.']);
            }
        }

        return response($document->pdf($claim), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$claim->number().'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function uploadSignedForm(UploadSignedDealerReturnRequest $request, DealerReturn $claim): RedirectResponse
    {
        $path = $request->file('signed_form')->store('dealer-returns/'.$claim->id.'/signed', 'local');
        if (! $path) {
            throw ValidationException::withMessages(['signed_form' => 'Foto gagal disimpan. Coba unggah lagi.']);
        }

        try {
            DB::transaction(function () use ($claim, $path, $request): void {
                $locked = DealerReturn::query()->lockForUpdate()->findOrFail($claim->id);
                abort_unless($locked->status === DealerReturn::AWAITING_SIGNATURES, 409);
                abort_unless(DealerReturnSession::owns($locked) || $request->hasValidSignature(), 403);
                $locked->evidence = ['signed_form' => $path] + ($locked->evidence ?? []);
                $locked->transition('approved');
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        SendDealerReturnWhatsAppJob::dispatch((int) $claim->id, SendDealerReturnWhatsAppJob::EVENT_REVIEWED, $claim->shippingNote(), 'approved')->afterCommit();

        return to_route('returns.status', $claim->token)->with('signed_return_id', $claim->id);
    }

    public function printForm(DealerReturn $claim, DealerReturnDocument $document): Response
    {
        abort_unless($this->canPrint($claim), 403);

        return response()->view('dealer-returns.print', [
            'claim' => $claim, 'pages' => $document->pages($claim),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function downloadForm(DealerReturn $claim, DealerReturnDocument $document): Response
    {
        abort_unless($this->canPrint($claim), 403);

        return response($document->word($claim), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$claim->number().'.docx"',
            'Cache-Control' => 'private, no-store',
        ]);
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
            $claim = DB::transaction(function () use ($claim, $request, $uploaded): DealerReturn {
                if ($claim->exists) {
                    $claim = DealerReturn::query()->lockForUpdate()->findOrFail($claim->id);
                    abort_unless($claim->status === 'revision', 409);
                }
                $claim->fill($request->safe()->only($claim->getFillable()));
                if (! $claim->exists) {
                    $claim->category = $request->validated('category') ?? '';
                    $claim->category_label = $request->categoryLabel();
                    $claim->subcategory = $request->validated('subcategory') ?: null;
                    $claim->form_fields = $request->formFields();
                    $claim->additional_data = $request->additionalData();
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
            $request->session()->push(DealerReturnSession::SUBMISSIONS, $claim->token);
        }

        SendDealerReturnWhatsAppJob::dispatch((int) $claim->id, SendDealerReturnWhatsAppJob::EVENT_SUBMITTED)->afterCommit();

        return to_route('returns.status', $claim->token)->with('submitted_return_id', $claim->id);
    }

    public function finalForm(DealerReturn $claim): BinaryFileResponse
    {
        abort_unless(DealerReturnSession::owns($claim) || Gate::allows('view', $claim), 403);
        $path = $claim->evidence['final_form'] ?? null;
        abort_unless($claim->status === 'completed' && $path && Storage::disk('local')->exists($path), 404);

        return response()->download(Storage::disk('local')->path($path), $claim->finalFormName(), [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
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
