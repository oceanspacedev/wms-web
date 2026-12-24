<?php

namespace App\Services\Corrections;

use App\Jobs\SendCorrectionWhatsAppJob;
use App\Models\Correction;
use App\Models\CorrectionStep;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Support\CorrectionField;
use App\Support\MediaFileName;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Aturan perbaikan SJ dan penerimaan PO, untuk aplikasi maupun panel: siapa boleh, kapan langsung tersimpan,
 * kapan menunggu jalur persetujuan, dan keputusan tiap langkah. Kiriman dan keputusan berjalan dalam transaksi
 * dengan datanya dikunci, dan aman diulang (request_id yang sama, klik ganda, dua penyetuju bersamaan).
 */
class CorrectionService
{
    public const REASON_MIN = 5;

    public const REASON_MAX = 500;

    public function __construct(private CorrectionApprovers $approvers) {}

    /**
     * Kolom yang berubah dibanding data saat ini, dengan nilai baru yang sudah baku. Foto unggahan baru selalu berubah.
     *
     * @param  array<string, mixed>  $wanted  nama kolom => nilai yang diinginkan (foto: file unggahan atau path)
     * @return array<string, mixed>
     */
    public function changedValues(TrackingOrder|PurchaseOrder $record, array $wanted, string $channel): array
    {
        $changed = [];

        foreach (array_intersect_key($wanted, $this->fieldsFor($record, $channel)) as $name => $value) {
            $field = $record::correctionFields()[$name];

            if ($value instanceof UploadedFile) {
                $changed[$name] = $value;

                continue;
            }

            $new = $field->normalize($value);

            if (! $field->same($field->current($record), $new)) {
                $changed[$name] = $new;
            }
        }

        return $changed;
    }

    /**
     * Kirim perbaikan: langsung tersimpan atau menunggu persetujuan, seluruhnya sebagai satu keputusan.
     *
     * @param  array<string, mixed>  $wanted  nama kolom => nilai yang diinginkan (foto: file unggahan atau path)
     *
     * @throws CorrectionRefused
     */
    public function submit(TrackingOrder|PurchaseOrder $record, User $user, string $channel, ?string $reason, array $wanted, ?string $requestId = null): Correction
    {
        return $this->send($record, $user, $channel, $reason, Correction::ACTION_UPDATE, $wanted, $requestId);
    }

    /**
     * Hapus data lewat jalur yang sama; isinya disimpan di riwayat.
     *
     * @throws CorrectionRefused
     */
    public function submitDelete(TrackingOrder|PurchaseOrder $record, User $user, ?string $reason): Correction
    {
        return $this->send($record, $user, Correction::CHANNEL_PANEL, $reason, Correction::ACTION_DELETE, [], null);
    }

    /**
     * Setujui langkah yang sedang giliran (super admin: semua langkah yang tersisa). Langkah terakhir menerapkan perbaikannya.
     *
     * @throws CorrectionRefused
     */
    public function approve(Correction $correction, User $approver, ?string $note = null): Correction
    {
        return DB::transaction(function () use ($correction, $approver, $note): Correction {
            $correction = $this->lockPending($correction);
            $this->assertCanDecide($correction, $approver);
            $record = $this->lockRecord($correction) ?? throw CorrectionRefused::recordGone();
            $values = $correction->isDelete() ? [] : $this->valuesToApply($record, $correction);

            if (! $correction->isDelete()) {
                $this->assertApplicable($record, $values);
            }

            $settled = $this->approvers->isSuperAdmin($approver)
                ? $correction->steps->where('status', CorrectionStep::STATUS_WAITING)
                : collect([$correction->currentStep()]);

            foreach ($settled as $step) {
                $step->update([...$this->decision($approver, $note), 'status' => CorrectionStep::STATUS_APPROVED]);
            }

            $next = $correction->steps()->where('status', CorrectionStep::STATUS_WAITING)->first();

            if ($next !== null) {
                SendCorrectionWhatsAppJob::dispatch($correction->id, $next->id)->afterCommit();

                return $correction->load('steps');
            }

            if ($correction->isDelete()) {
                $record->delete();
            } elseif ($values !== []) {
                $record->applyCorrection($values, $correction->channel);
            }

            return $this->finish($correction, Correction::STATUS_APPROVED, $approver, $note);
        });
    }

    /**
     * Tolak di langkah yang sedang giliran; perbaikannya selesai di situ.
     *
     * @throws CorrectionRefused
     */
    public function reject(Correction $correction, User $approver, ?string $note): Correction
    {
        $note = trim((string) $note);

        if ($note === '' || mb_strlen($note) > self::REASON_MAX) {
            throw new CorrectionRefused($note === '' ? 'Catatan penolakan wajib diisi.' : 'Catatan penolakan maksimal '.self::REASON_MAX.' huruf.', 'note');
        }

        return DB::transaction(function () use ($correction, $approver, $note): Correction {
            $correction = $this->lockPending($correction);
            $this->assertCanDecide($correction, $approver);

            $correction->currentStep()?->update([...$this->decision($approver, $note), 'status' => CorrectionStep::STATUS_REJECTED]);

            return $this->finish($correction, Correction::STATUS_REJECTED, $approver, $note);
        });
    }

    /**
     * Pengaju membatalkan perbaikannya selama masih menunggu.
     *
     * @throws CorrectionRefused
     */
    public function cancel(Correction $correction, User $user): Correction
    {
        if ($correction->user_id !== $user->id) {
            throw CorrectionRefused::notVisible();
        }

        return DB::transaction(function () use ($correction): Correction {
            $correction = $this->lockPending($correction);
            $correction->steps()->where('status', CorrectionStep::STATUS_WAITING)->update(['status' => CorrectionStep::STATUS_SKIPPED]);
            $correction->update(['status' => Correction::STATUS_CANCELLED]);

            return $correction->load('steps');
        });
    }

    /**
     * Untuk aplikasi: kolom yang mengirim perbaikan ke persetujuan dan siapa penyetujunya, bila orang ini memperbaiki sekarang.
     *
     * @return array{fields: list<string>, route: list<string>}
     */
    public function plan(TrackingOrder|PurchaseOrder $record, User $user): array
    {
        $steps = $this->approvers->isSuperAdmin($user) ? null : $this->approvers->stepsFor($record, $user);

        if ($steps === null) {
            return ['fields' => [], 'route' => []];
        }

        $fields = collect($this->fieldsFor($record, Correction::CHANNEL_APP))
            ->filter(fn (CorrectionField $field): bool => $field->needsApprovalFrom($field->current($record)))
            ->keys()
            ->values()
            ->all();

        $route = collect($steps)->where('status', CorrectionStep::STATUS_WAITING)->pluck('label')->values()->all();

        return ['fields' => $fields, 'route' => $route];
    }

    /**
     * @param  array<string, mixed>  $wanted
     */
    private function send(TrackingOrder|PurchaseOrder $record, User $user, string $channel, ?string $reason, string $action, array $wanted, ?string $requestId): Correction
    {
        if ($requestId !== null && ($first = $this->firstResult($requestId, $record, $user)) !== null) {
            return $first;
        }

        try {
            return $this->sendNew($record, $user, $channel, $reason, $action, $wanted, $requestId);
        } catch (CorrectionRefused|UniqueConstraintViolationException $exception) {
            // Kiriman ulang yang masuk saat kiriman pertama masih diproses menunggu kunci data, lalu melihat nilainya
            // sudah diterapkan atau sudah menunggu persetujuan: jawab dengan hasil yang pertama
            if ($requestId !== null && ($first = $this->firstResult($requestId, $record, $user)) !== null) {
                return $first;
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $wanted
     */
    private function sendNew(TrackingOrder|PurchaseOrder $record, User $user, string $channel, ?string $reason, string $action, array $wanted, ?string $requestId): Correction
    {
        if (! $record->isVisibleTo($user)) {
            throw CorrectionRefused::notVisible();
        }

        if ($record->pendingCorrection() !== null) {
            throw CorrectionRefused::stillPending();
        }

        $changed = [];

        if ($action === Correction::ACTION_UPDATE) {
            $changed = $this->changedValues($record, $wanted, $channel);

            if ($changed === []) {
                throw CorrectionRefused::nothingChanged();
            }
        }

        $reason = $this->validReason($reason);

        if ($action === Correction::ACTION_UPDATE) {
            $this->assertApplicable($record, array_filter($changed, fn (mixed $value): bool => ! $value instanceof UploadedFile));
            $changed = $this->storePhotos($record, $changed);
        }

        return DB::transaction(fn (): Correction => $this->record($record, $user, $channel, $reason, $action, $changed, $requestId));
    }

    /**
     * @param  array<string, mixed>  $changed
     */
    private function record(TrackingOrder|PurchaseOrder $record, User $user, string $channel, string $reason, string $action, array $changed, ?string $requestId): Correction
    {
        $locked = $record->newQuery()->lockForUpdate()->find($record->getKey()) ?? throw CorrectionRefused::notVisible();

        if ($locked->pendingCorrection() !== null) {
            throw CorrectionRefused::stillPending();
        }

        $fields = $locked::correctionFields();
        $changes = $action === Correction::ACTION_DELETE ? $this->snapshot($locked) : $this->changeRows($locked, $changed);

        if ($action === Correction::ACTION_UPDATE && $changes === []) {
            throw CorrectionRefused::nothingChanged();
        }

        $needsApproval = $action === Correction::ACTION_DELETE
            || collect($changes)->contains(fn (array $change): bool => $fields[$change['field']]->needsApprovalFrom($change['old']));
        $steps = $needsApproval && ! $this->approvers->isSuperAdmin($user) ? $this->approvers->stepsFor($locked, $user) : null;

        $correction = Correction::create([
            'request_id' => $requestId,
            'correctable_type' => $locked->getMorphClass(),
            'correctable_id' => $locked->getKey(),
            'record_label' => $locked->correctionLabel(),
            'action' => $action,
            'user_id' => $user->id,
            'user_name' => $user->name ?? $user->username ?? "Akun #{$user->id}",
            'channel' => $channel,
            'reason' => $reason,
            'changes' => $changes,
            'status' => $steps === null ? Correction::STATUS_APPLIED : Correction::STATUS_PENDING,
        ]);

        if ($steps === null) {
            $action === Correction::ACTION_DELETE
                ? $locked->delete()
                : $locked->applyCorrection(array_column($changes, 'new', 'field'), $channel);

            return $correction;
        }

        $correction->steps()->createMany($steps);
        $current = $correction->load('steps')->currentStep();

        if ($current !== null) {
            SendCorrectionWhatsAppJob::dispatch($correction->id, $current->id)->afterCommit();
        }

        return $correction;
    }

    /**
     * @param  array<string, mixed>  $changed
     * @return list<array{field: string, label: string, old: mixed, new: mixed}>
     */
    private function changeRows(TrackingOrder|PurchaseOrder $record, array $changed): array
    {
        $rows = [];

        foreach ($changed as $name => $new) {
            $field = $record::correctionFields()[$name];
            $old = $field->current($record);

            if (! $field->same($old, $new)) {
                $rows[] = ['field' => $name, 'label' => $field->label, 'old' => $old, 'new' => $new];
            }
        }

        return $rows;
    }

    /**
     * Isi data yang dihapus, kolom demi kolom.
     *
     * @return list<array{field: string, label: string, old: mixed, new: null}>
     */
    private function snapshot(TrackingOrder|PurchaseOrder $record): array
    {
        return collect($record::correctionFields())
            ->map(fn (CorrectionField $field): array => ['field' => $field->name, 'label' => $field->label, 'old' => $field->current($record), 'new' => null])
            ->filter(fn (array $change): bool => ! in_array($change['old'], [null, '', []], true))
            ->values()
            ->all();
    }

    /**
     * Nilai yang diterapkan saat disetujui: hanya kolom yang nilainya masih nilai lama; yang sudah sama dengan nilai
     * baru dianggap selesai; selain itu ditolak.
     *
     * @return array<string, mixed>
     */
    private function valuesToApply(TrackingOrder|PurchaseOrder $record, Correction $correction): array
    {
        $fields = $record::correctionFields();
        $values = [];

        foreach ($correction->changes as $change) {
            $field = $fields[$change['field']];
            $current = $field->current($record);

            if ($field->same($current, $change['new'])) {
                continue;
            }

            if (! $field->same($current, $change['old'])) {
                throw CorrectionRefused::changedMeanwhile();
            }

            $values[$change['field']] = $change['new'];
        }

        return $values;
    }

    /**
     * Nilai baru bisa diterapkan pada data ini: tidak bentrok dengan data lain dan sah bersama kolom lain.
     *
     * @param  array<string, mixed>  $values
     */
    private function assertApplicable(TrackingOrder|PurchaseOrder $record, array $values): void
    {
        foreach ($values as $name => $value) {
            $field = $record::correctionFields()[$name];

            if ($field->unique && $value !== null && $record->newQuery()->where($name, $value)->whereKeyNot($record->getKey())->exists()) {
                throw new CorrectionRefused("{$field->label} {$value} sudah dipakai data lain.", $name);
            }
        }

        foreach ($record->correctionErrors($values) as $name => $message) {
            throw new CorrectionRefused($message, $name);
        }

        if ($record instanceof PurchaseOrder && array_key_exists('arsip_program_id', $values)) {
            $record->assertArsipReplaceable($values['arsip_program_id']);
        }
    }

    /**
     * Foto unggahan disimpan dengan nama yang mudah diaudit; foto lama tidak dihapus.
     *
     * @param  array<string, mixed>  $changed
     * @return array<string, mixed>
     */
    private function storePhotos(TrackingOrder|PurchaseOrder $record, array $changed): array
    {
        $identifier = $changed['no_sj'] ?? $changed['no_do'] ?? $record->correctionFileIdentifier();

        foreach ($changed as $name => $value) {
            if ($value instanceof UploadedFile) {
                $directory = (string) $record::correctionFields()[$name]->directory;
                $changed[$name] = MediaFileName::store($value, $directory, $identifier, basename($directory));
            }
        }

        return $changed;
    }

    private function validReason(?string $reason): string
    {
        $reason = trim((string) $reason);

        $message = match (true) {
            $reason === '' => 'Alasan perbaikan wajib diisi.',
            mb_strlen($reason) < self::REASON_MIN => 'Alasan perbaikan minimal '.self::REASON_MIN.' huruf.',
            mb_strlen($reason) > self::REASON_MAX => 'Alasan perbaikan maksimal '.self::REASON_MAX.' huruf.',
            default => null,
        };

        if ($message !== null) {
            throw new CorrectionRefused($message, 'reason');
        }

        return $reason;
    }

    /**
     * Perbaikan yang sudah dibuat dengan request_id ini oleh orang yang sama untuk data yang sama.
     */
    private function firstResult(string $requestId, TrackingOrder|PurchaseOrder $record, User $user): ?Correction
    {
        $first = Correction::query()->where('request_id', $requestId)->first();

        if ($first !== null && ($first->user_id !== $user->id || $first->correctable_type !== $record->getMorphClass() || $first->correctable_id !== $record->getKey())) {
            throw new CorrectionRefused('request_id ini sudah dipakai untuk perbaikan lain.', 'request_id');
        }

        return $first;
    }

    private function lockPending(Correction $correction): Correction
    {
        $locked = Correction::query()->lockForUpdate()->find($correction->getKey());

        if ($locked === null || ! $locked->isPending()) {
            throw CorrectionRefused::alreadyDecided();
        }

        return $locked->load('steps');
    }

    private function assertCanDecide(Correction $correction, User $user): void
    {
        if ($correction->user_id === $user->id) {
            throw CorrectionRefused::ownCorrection();
        }

        if (! $this->approvers->canDecide($correction, $user)) {
            throw CorrectionRefused::notYourTurn();
        }
    }

    private function lockRecord(Correction $correction): TrackingOrder|PurchaseOrder|null
    {
        /** @var class-string<TrackingOrder|PurchaseOrder> $model */
        $model = Correction::getActualClassNameForMorph($correction->correctable_type);

        return $model::query()->lockForUpdate()->find($correction->correctable_id);
    }

    /**
     * Keputusan akhir; langkah yang belum diputuskan tidak diperlukan lagi.
     */
    private function finish(Correction $correction, string $status, User $decider, ?string $note): Correction
    {
        $correction->steps()->where('status', CorrectionStep::STATUS_WAITING)->update(['status' => CorrectionStep::STATUS_SKIPPED]);
        $correction->update([
            'status' => $status,
            'reviewed_by' => $decider->id,
            'reviewer_name' => $decider->name,
            'reviewed_at' => now(),
            'review_note' => filled($note) ? $note : null,
        ]);

        SendCorrectionWhatsAppJob::dispatch($correction->id)->afterCommit();

        return $correction->load('steps');
    }

    /**
     * @return array{decided_by: int, decider_name: ?string, decided_at: mixed, note: ?string}
     */
    private function decision(User $decider, ?string $note): array
    {
        return ['decided_by' => $decider->id, 'decider_name' => $decider->name, 'decided_at' => now(), 'note' => filled($note) ? $note : null];
    }

    /**
     * Kolom yang boleh diubah lewat kanal ini.
     *
     * @return array<string, CorrectionField>
     */
    private function fieldsFor(TrackingOrder|PurchaseOrder $record, string $channel): array
    {
        return array_filter($record::correctionFields(), fn (CorrectionField $field): bool => $channel === Correction::CHANNEL_PANEL || ! $field->panelOnly);
    }
}
