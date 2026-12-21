<?php

namespace App\Services;

use App\Jobs\SendDealerReturnWhatsAppJob;
use App\Models\DealerReturn;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DealerReturnService
{
    public function review(DealerReturn $record, string $decision, ?string $note, User $admin): void
    {
        DB::transaction(function () use ($record, $decision, $note, $admin): void {
            $claim = DealerReturn::query()->lockForUpdate()->findOrFail($record->id);
            Gate::forUser($admin)->authorize('update', $claim);
            $claim->transition($decision, $note, $admin);

            SendDealerReturnWhatsAppJob::dispatch(
                (int) $claim->id,
                SendDealerReturnWhatsAppJob::EVENT_REVIEWED,
                $note,
                $decision,
            )->afterCommit();
        });
    }
}
