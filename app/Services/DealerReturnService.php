<?php

namespace App\Services;

use App\Jobs\SendDealerReturnWhatsAppJob;
use App\Models\DealerReturn;
use App\Models\ServiceCenter;
use App\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class DealerReturnService
{
    public function review(DealerReturn $record, string $decision, ?string $note, User $admin, ?ServiceCenter $center = null): void
    {
        $this->handle($record, $admin, 'update', function (DealerReturn $claim) use ($decision, $note, $admin, $center): void {
            $claim->transition($decision, $note, $admin, $center);
        });
    }

    public function receive(DealerReturn $record, User $admin): void
    {
        $this->handle($record, $admin, 'receive', function (DealerReturn $claim) use ($admin): void {
            $claim->transition('awaiting_inspection', reviewer: $admin);
        });
    }

    /** @param array{findings?: string, imei_match?: string} $inspection */
    public function inspect(DealerReturn $record, User $admin, string $resolution, ?string $reason = null, ?UploadedFile $photo = null, array $inspection = []): void
    {
        $stored = [];
        try {
            $this->handle($record, $admin, 'inspect', function (DealerReturn $claim) use ($admin, $resolution, $reason, $photo, $inspection, &$stored): void {
                $needsNote = $claim->requiresInspectionNote($resolution);
                $data = Validator::make(compact('resolution', 'reason', 'photo') + $inspection, [
                    'resolution' => ['required', Rule::in(array_keys($claim->inspectionResults()))],
                    'imei_match' => ['required', Rule::in(['yes', 'no'])],
                    'findings' => ['required', 'string', 'max:1000'],
                    'reason' => [$needsNote ? 'required' : 'nullable', 'string', 'max:1000'],
                    'photo' => ['exclude_unless:resolution,unchanged', 'nullable', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
                ], [], [
                    'reason' => $resolution === 'unchanged' ? 'alasan pengembalian' : 'keterangan untuk dealer',
                    'photo' => 'foto pemeriksaan', 'findings' => 'hasil pengecekan',
                    'imei_match' => 'kesesuaian IMEI',
                ])->validate();

                if (isset($data['photo'])) {
                    $stored['inspection'] = $this->storeInspectionPhoto($claim, $data['photo']);
                }

                $claim->evidence = [...($claim->evidence ?? []), ...$stored];
                $claim->resolution = $resolution;
                $claim->transition('completed', filled($reason) ? trim($reason) : null, $admin, inspection: [
                    'imei_match' => $data['imei_match'], 'findings' => trim($data['findings']),
                ]);
            });
        } catch (Throwable $exception) {
            if ($stored) {
                $unlinked = array_diff($stored, DealerReturn::find($record->id)?->evidence ?? []);
                if ($unlinked) {
                    Storage::disk('local')->delete(array_values($unlinked));
                }
            }
            throw $exception;
        }
    }

    private function storeInspectionPhoto(DealerReturn $claim, UploadedFile $file): string
    {
        $path = Storage::disk('local')->putFile('dealer-returns/'.$claim->id.'/inspection', $file);
        if (! $path) {
            throw ValidationException::withMessages(['photo' => 'Lampiran pemeriksaan gagal disimpan. Silakan coba lagi.']);
        }

        return $path;
    }

    /** @param Closure(DealerReturn): void $change */
    private function handle(DealerReturn $record, User $admin, string $ability, Closure $change): void
    {
        DB::transaction(function () use ($record, $admin, $ability, $change): void {
            $claim = DealerReturn::query()->lockForUpdate()->findOrFail($record->id);
            Gate::forUser($admin)->authorize($ability, $claim);
            $change($claim);

            SendDealerReturnWhatsAppJob::dispatch(
                (int) $claim->id,
                SendDealerReturnWhatsAppJob::EVENT_REVIEWED,
                last($claim->history)['note'],
                $claim->status,
            )->afterCommit();
        });
    }
}
