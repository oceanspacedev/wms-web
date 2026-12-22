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

    public function inspect(DealerReturn $record, User $admin, string $resolution, ?string $reason = null, ?UploadedFile $photo = null): void
    {
        $path = null;
        try {
            $this->handle($record, $admin, 'inspect', function (DealerReturn $claim) use ($admin, $resolution, $reason, $photo, &$path): void {
                $needsNote = $claim->requiresInspectionNote($resolution);
                Validator::make(compact('resolution', 'reason', 'photo'), [
                    'resolution' => ['required', Rule::in(array_keys($claim->inspectionResults()))],
                    'reason' => [Rule::excludeIf(! $needsNote), 'required', 'string', 'max:1000'],
                    'photo' => ['exclude_unless:resolution,unchanged', 'required', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
                ], [], ['reason' => $resolution === 'unchanged' ? 'alasan pengembalian' : 'keterangan untuk dealer', 'photo' => 'foto pemeriksaan'])->validate();

                if ($resolution === 'unchanged') {
                    $path = Storage::disk('local')->putFile('dealer-returns/'.$claim->id.'/inspection', $photo);
                    if (! $path) {
                        throw ValidationException::withMessages(['photo' => 'Foto pemeriksaan gagal disimpan. Silakan coba lagi.']);
                    }
                    $claim->evidence = [...($claim->evidence ?? []), 'inspection' => $path];
                }

                $claim->resolution = $resolution;
                $claim->transition('completed', $needsNote ? trim($reason) : null, $admin);
            });
        } catch (Throwable $exception) {
            if ($path && (DealerReturn::find($record->id)?->evidence['inspection'] ?? null) !== $path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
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
