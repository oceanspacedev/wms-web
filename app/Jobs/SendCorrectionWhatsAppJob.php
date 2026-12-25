<?php

namespace App\Jobs;

use App\Filament\Resources\Corrections\CorrectionResource;
use App\Models\Correction;
use App\Models\CorrectionStep;
use App\Models\User;
use App\Services\Corrections\CorrectionApprovers;
use App\Services\WhatsAppNotificationService;
use App\Support\WhatsAppNumber;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp sekali per kejadian perbaikan: ke penyetuju langkah yang baru menjadi gilirannya, atau ke pengaju saat
 * keputusan akhir. Gagal kirim hanya dicatat ke log dan tidak diulang, supaya pesan tidak terkirim dua kali.
 */
class SendCorrectionWhatsAppJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    /**
     * @param  int|null  $stepId  langkah yang baru menjadi giliran; null = keputusan akhir untuk pengaju
     */
    public function __construct(public int $correctionId, public ?int $stepId = null) {}

    public function handle(WhatsAppNotificationService $whatsApp, CorrectionApprovers $approvers): void
    {
        $correction = Correction::query()->find($this->correctionId);

        if ($correction === null) {
            return;
        }

        $step = $this->stepId !== null ? CorrectionStep::query()->find($this->stepId) : null;

        if ($this->stepId !== null) {
            // Langkahnya sudah diputuskan sebelum pesan terkirim: tidak perlu diberi tahu lagi
            if ($step === null || ! $step->isWaiting() || ! $correction->isPending()) {
                return;
            }

            $url = CorrectionResource::getUrl('index');
            $this->sendTo($approvers->approversOf($step), $correction, fn (string $number) => $whatsApp->sendCorrectionTurn($number, $correction, $url));

            return;
        }

        if (in_array($correction->status, [Correction::STATUS_APPROVED, Correction::STATUS_REJECTED], true)) {
            $this->sendTo(User::query()->whereKey($correction->user_id)->get(), $correction, fn (string $number) => $whatsApp->sendCorrectionDecided($number, $correction));
        }
    }

    /**
     * @param  Collection<int, User>  $users
     * @param  callable(string): void  $send
     */
    private function sendTo(Collection $users, Correction $correction, callable $send): void
    {
        foreach ($users as $user) {
            $number = WhatsAppNumber::normalize((string) $user->whatsapp_number);

            if (! WhatsAppNumber::isValid($number)) {
                continue;
            }

            try {
                $send($number);
            } catch (Throwable $exception) {
                Log::warning('Gagal mengirim WhatsApp perbaikan data', [
                    'correction_id' => $correction->id,
                    'user_id' => $user->id,
                    'whatsapp_last4' => substr($number, -4),
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
