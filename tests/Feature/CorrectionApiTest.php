<?php

namespace Tests\Feature;

use App\Jobs\SendPurchaseOrderToArsipJob;
use App\Models\Correction;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderArsipLink;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Models\User;
use App\Services\Corrections\CorrectionRefused;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CorrectionFixtures;
use Tests\TestCase;

/**
 * Perbaikan lewat API aplikasi dan aturan yang sama untuk panel: kolom bebas, persetujuan, satu yang menunggu,
 * kiriman ganda, dan bentuk riwayatnya.
 */
class CorrectionApiTest extends TestCase
{
    use CorrectionFixtures;
    use RefreshDatabase;

    public function test_free_fields_are_saved_at_once(): void
    {
        $budi = $this->account('Budi', $this->depo('BANDUNG'));
        $order = $this->sj($budi);

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['notes' => '4 koli', 'alamat_dealer' => 'Jl. Merdeka 2'])
            ->assertOk()
            ->assertJsonPath('message', 'Perbaikan tersimpan.')
            ->assertJsonPath('data.notes', '4 koli')
            ->assertJsonPath('data.correction.editable', true)
            ->assertJsonPath('data.correction.history.0.status', Correction::STATUS_APPLIED)
            ->assertJsonPath('data.correction.history.0.steps', []);

        $this->assertSame('Jl. Merdeka 2', $order->refresh()->alamat_dealer);
    }

    public function test_one_approval_field_makes_the_whole_submission_wait(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $order = $this->sj($budi);

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['notes' => '4 koli', 'no_sj' => 'SJ-2610006868'])
            ->assertOk()
            ->assertJsonPath('message', 'Perbaikan dikirim. Menunggu persetujuan.')
            ->assertJsonPath('data.notes', 'Diterima lengkap')
            ->assertJsonPath('data.correction.editable', false)
            ->assertJsonPath('data.correction.pending.can_cancel', true)
            ->assertJsonPath('data.correction.pending.steps.0.label', 'Admin depo BANDUNG')
            ->assertJsonPath('data.correction.pending.steps.0.status', 'waiting');

        $this->corrections()->approve($order->pendingCorrection(), $rina);

        $order->refresh();
        $this->assertSame(['2610006868', '4 koli'], [$order->no_sj, $order->notes]);
    }

    public function test_an_emptied_nota_value_becomes_zero(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $order = $this->sj($budi);

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['jumlah_value_nota' => ''])->assertOk();
        $correction = $order->pendingCorrection();
        $this->assertEquals([1500000, 0], [$correction->changes[0]['old'], $correction->changes[0]['new']]);

        $this->corrections()->approve($correction, $rina);

        $this->assertSame('0.00', $order->refresh()->jumlah_value_nota);
    }

    public function test_an_emptied_nota_value_already_waiting_can_still_be_approved(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $order = $this->sj($budi);
        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['jumlah_value_nota' => '0'])->assertOk();

        // Dikirim sebelum nilai kosong dibaca sebagai 0
        $correction = $order->pendingCorrection();
        $correction->update(['changes' => [[...$correction->changes[0], 'new' => null]]]);

        $this->corrections()->approve($correction->refresh(), $rina);

        $this->assertSame('0.00', $order->refresh()->jumlah_value_nota);
    }

    public function test_only_one_correction_may_wait_at_a_time(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $this->account('Rina', $bandung, 'admin');
        $order = $this->sj($budi);

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['no_sj' => '2610006868'])->assertOk();

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['notes' => '4 koli'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Masih ada perbaikan yang menunggu persetujuan. Tunggu sampai diputuskan, atau batalkan dulu.');

        $this->assertSame(1, Correction::query()->count());
    }

    public function test_the_same_request_id_twice_answers_with_the_first_result(): void
    {
        $budi = $this->account('Budi', $this->depo('BANDUNG'));
        $order = $this->sj($budi);
        $requestId = (string) Str::uuid();

        $first = $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['notes' => '4 koli'], $requestId)->assertOk();
        $again = $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['notes' => '4 koli'], $requestId)->assertOk();

        $this->assertSame($first->json('data.correction.history.0.id'), $again->json('data.correction.history.0.id'));
        $this->assertSame(1, Correction::query()->count());
    }

    public function test_a_resend_that_races_the_first_submission_gets_the_first_result(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $this->account('Rina', $bandung, 'admin');

        // Saved at once: the resend then finds the value applied; waiting: it finds a pending correction
        foreach ([['notes' => '4 koli'], ['no_sj' => '2610006868']] as $index => $wanted) {
            $order = $this->sj($budi, ['no_sj' => "261000000{$index}"]);
            $requestId = (string) Str::uuid();
            $stale = TrackingOrder::query()->findOrFail($order->id);
            $this->finishFirstRightAfterTheResendChecks($order, $budi, $wanted, $requestId);

            $resend = $this->corrections()->submit($stale, $budi, Correction::CHANNEL_APP, 'Salah ketik saat mencatat', $wanted, $requestId);

            $this->assertSame($order->corrections()->sole()->id, $resend->id);
        }
    }

    public function test_cancel_by_the_requester_only_and_only_while_waiting(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $order = $this->sj($budi);
        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['no_sj' => '2610006868']);
        $correction = $order->pendingCorrection();

        $this->actingAs($rina, 'sanctum')->postJson("/api/corrections/{$correction->id}/cancel")->assertNotFound();

        $this->actingAs($budi, 'sanctum')->postJson("/api/corrections/{$correction->id}/cancel")
            ->assertOk()
            ->assertJsonPath('message', 'Perbaikan dibatalkan.')
            ->assertJsonPath('data.id', $order->id)
            ->assertJsonPath('data.correction.editable', true)
            ->assertJsonPath('data.correction.pending', null)
            ->assertJsonPath('data.correction.history.0.status', Correction::STATUS_CANCELLED)
            ->assertJsonPath('data.correction.history.0.steps.0.status', 'skipped');

        $this->actingAs($budi, 'sanctum')->postJson("/api/corrections/{$correction->id}/cancel")->assertStatus(409);
        $this->assertSame('2610006866', $order->refresh()->no_sj);
    }

    public function test_approval_refuses_a_value_that_changed_meanwhile_and_accepts_one_already_equal(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $changed = $this->sj($budi);
        $equal = $this->sj($budi, ['no_sj' => '2610000100']);

        $first = $this->corrections()->submit($changed, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $changed->forceFill(['no_sj' => '2610009999'])->save();

        try {
            $this->corrections()->approve($first, $rina);
            $this->fail('Persetujuan seharusnya ditolak.');
        } catch (CorrectionRefused $refused) {
            $this->assertSame('Data sudah berubah sejak diajukan. Tolak perbaikan ini supaya bisa dikirim ulang.', $refused->getMessage());
        }

        $this->assertSame([Correction::STATUS_PENDING, '2610009999'], [$first->fresh()->status, $changed->refresh()->no_sj]);

        $second = $this->corrections()->submit($equal, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610000101', 'notes' => '4 koli']);
        $equal->forceFill(['no_sj' => '2610000101'])->save();

        $this->assertSame(Correction::STATUS_APPROVED, $this->corrections()->approve($second, $rina)->status);
        $this->assertSame(['2610000101', '4 koli'], [$equal->refresh()->no_sj, $equal->notes]);
    }

    public function test_nobody_decides_their_own_correction(): void
    {
        $bandung = $this->depo('BANDUNG');
        $rina = $this->account('Rina', $bandung, 'admin');
        $this->account('Rudi', $bandung, 'admin');
        $correction = $this->corrections()->submit($this->sj($rina), $rina, Correction::CHANNEL_PANEL, 'Salah ketik nomor', ['no_sj' => '2610006868']);

        $this->expectExceptionObject(CorrectionRefused::ownCorrection());

        $this->corrections()->approve($correction, $rina);
    }

    public function test_a_do_number_taken_meanwhile_is_refused_at_approval(): void
    {
        $bandung = $this->depo('BANDUNG');
        $gudang = $this->account('Gita', $bandung, 'gudang');
        $rina = $this->account('Rina', $bandung, 'admin');
        $receipt = $this->po($gudang, ['no_do' => 'DO-0001']);
        $other = $this->po($gudang, ['no_do' => 'DO-0002']);

        $this->correct("/api/purchase-orders/{$other->id}/corrections", $gudang, ['no_do' => 'DO-0001'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['no_do' => 'No. DO DO-0001 sudah dipakai data lain.']);

        $correction = $this->corrections()->submit($receipt, $gudang, Correction::CHANNEL_APP, 'Salah ketik DO', ['no_do' => 'DO-0003']);
        $other->forceFill(['no_do' => 'DO-0003'])->save();

        try {
            $this->corrections()->approve($correction, $rina);
            $this->fail('Persetujuan seharusnya ditolak.');
        } catch (CorrectionRefused $refused) {
            $this->assertSame(['no_do', 'No. DO DO-0003 sudah dipakai data lain.'], [$refused->field, $refused->getMessage()]);
        }

        $this->assertSame('DO-0001', $receipt->refresh()->no_do);
    }

    public function test_a_replaced_nota_photo_keeps_the_old_file_and_requeues_the_ai(): void
    {
        Storage::fake('public');
        $budi = $this->account('Budi', $this->depo('BANDUNG'));
        $this->route(null, Correction::TYPE_TRACKING_ORDER, []);
        Storage::disk('public')->put('tracking-orders/nota/lama.jpg', 'lama');
        $order = $this->sj($budi, ['foto_nota_sj' => 'tracking-orders/nota/lama.jpg']);
        $order->forceFill(['nota_verified_at' => now(), 'nota_verification_status' => TrackingOrderRevision::STATUS_APPLIED])->saveQuietly();

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['foto_nota_sj' => UploadedFile::fake()->image('baru.jpg')])
            ->assertOk()
            ->assertJsonPath('data.correction.history.0.changes.0.kind', 'photo');

        $order->refresh();
        $this->assertNotSame('tracking-orders/nota/lama.jpg', $order->foto_nota_sj);
        $this->assertStringStartsWith('tracking-orders/nota/', $order->foto_nota_sj);
        Storage::disk('public')->assertExists(['tracking-orders/nota/lama.jpg', $order->foto_nota_sj]);
        $this->assertSame([null, null], [$order->nota_verified_at, $order->nota_verification_status]);
        $this->assertSame('tracking-orders/nota/lama.jpg', $order->corrections()->sole()->changes[0]['old']);
    }

    public function test_a_replaced_po_photo_is_sent_to_scm_arsip_again(): void
    {
        Storage::fake('public');
        Queue::fake();
        $gudang = $this->account('Gita', $this->depo('BANDUNG'), 'gudang');
        $super = $this->superAdmin();
        $receipt = $this->po($gudang, ['foto_do' => 'purchase-orders/do/lama.jpg']);
        $link = PurchaseOrderArsipLink::factory()->sent()->create(['purchase_order_id' => $receipt->id]);

        $this->corrections()->submit($receipt, $super, Correction::CHANNEL_PANEL, 'Foto DO buram', ['foto_do' => UploadedFile::fake()->image('do.jpg')]);

        $this->assertSame(PurchaseOrderArsipLink::STATUS_PENDING, $link->fresh()->status);
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, fn (SendPurchaseOrderToArsipJob $job): bool => $job->link->is($link));
    }

    public function test_choosing_the_first_po_is_saved_at_once_and_changing_it_waits(): void
    {
        Queue::fake();
        $bandung = $this->depo('BANDUNG');
        $gudang = $this->account('Gita', $bandung, 'gudang');
        $this->account('Rina', $bandung, 'admin');
        $receipt = $this->po($gudang, ['no_po' => 'PO lama diketik']);

        $this->actingAs($gudang, 'sanctum')->getJson("/api/purchase-orders/{$receipt->id}")
            ->assertOk()
            ->assertJsonPath('data.arsip_purchase_orders', []);
        // Memilih PO SCM Arsip langsung tersimpan; mengganti nomor yang sudah diketik mengikuti jalur
        $this->assertApprovalFieldsExclude($receipt, $gudang, ['arsip_program_id']);
        $this->assertApprovalFieldsExclude($this->po($gudang, ['no_do' => 'DO-0002']), $gudang, ['arsip_program_id', 'no_po']);
        $this->assertContains('no_po', $this->actingAs($gudang, 'sanctum')->getJson("/api/purchase-orders/{$receipt->id}")->json('data.correction.approval_fields'));

        $this->correct("/api/purchase-orders/{$receipt->id}/corrections", $gudang, ['arsip_program_id' => '935', 'no_po' => '2612000274'])
            ->assertOk()
            ->assertJsonPath('message', 'Perbaikan tersimpan.')
            ->assertJsonPath('data.no_po', '2612000274')
            ->assertJsonPath('data.arsip_purchase_orders', [['program_id' => '935', 'no_po' => '2612000274']]);
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, 1);

        $fields = $this->actingAs($gudang, 'sanctum')->getJson("/api/purchase-orders/{$receipt->id}")->json('data.correction.approval_fields');
        $this->assertContains('arsip_program_id', $fields);
        $this->assertContains('no_po', $fields);

        $this->correct("/api/purchase-orders/{$receipt->id}/corrections", $gudang, ['arsip_program_id' => '936', 'no_po' => '2612000275'])
            ->assertOk()
            ->assertJsonPath('message', 'Perbaikan dikirim. Menunggu persetujuan.')
            ->assertJsonPath('data.arsip_purchase_orders.0.program_id', '935');
    }

    public function test_an_empty_archive_po_unlinks_it_keeps_the_typed_number_and_follows_the_route(): void
    {
        $bandung = $this->depo('BANDUNG');
        $gudang = $this->account('Gita', $bandung, 'gudang');
        $rina = $this->account('Rina', $bandung, 'admin');
        $receipt = $this->po($gudang, ['no_po' => '2612000274']);
        PurchaseOrderArsipLink::factory()->failed()->create(['purchase_order_id' => $receipt->id, 'arsip_program_id' => '935', 'po_sj_number' => '2612000274']);

        $this->correct("/api/purchase-orders/{$receipt->id}/corrections", $gudang, ['arsip_program_id' => '', 'no_po' => '2612000274'])
            ->assertOk()
            ->assertJsonPath('message', 'Perbaikan dikirim. Menunggu persetujuan.')
            ->assertJsonPath('data.correction.pending.changes.0.field', 'arsip_program_id')
            ->assertJsonPath('data.correction.pending.changes.0.new', null)
            ->assertJsonCount(1, 'data.correction.pending.changes');

        $this->corrections()->approve($receipt->pendingCorrection(), $rina);

        $this->assertSame(0, $receipt->arsipLinks()->count());
        $this->assertSame('2612000274', $receipt->refresh()->no_po);
    }

    public function test_a_receipt_with_several_archive_pos_cannot_change_them_from_the_app(): void
    {
        $gudang = $this->account('Gita', $this->depo('BANDUNG'), 'gudang');
        $receipt = $this->po($gudang);
        PurchaseOrderArsipLink::factory()->count(2)->create(['purchase_order_id' => $receipt->id]);

        foreach (['936', ''] as $programId) {
            $this->correct("/api/purchase-orders/{$receipt->id}/corrections", $gudang, ['arsip_program_id' => $programId, 'no_po' => '2612000275'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['arsip_program_id']);
        }
    }

    public function test_refusals_follow_the_contract(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $order = $this->sj($budi);

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['notes' => 'Diterima lengkap'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['record' => 'Belum ada yang diubah.']);

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['notes' => '4 koli'], reason: 'ok')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Alasan perbaikan minimal 5 huruf.']);

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $budi, ['nama_dealer' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nama_dealer']);

        $this->actingAs($budi, 'sanctum')->postJson("/api/tracking-orders/{$order->id}/corrections", ['reason' => 'Salah ketik', 'notes' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['request_id']);

        $this->correct("/api/tracking-orders/{$order->id}/corrections", $this->account('Lain', $bandung), ['notes' => '4 koli'])->assertNotFound();
        $this->assertSame(0, Correction::query()->count());
    }

    public function test_the_correction_block_has_the_contract_shape_and_only_on_detail(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $this->account('Rina', $bandung, 'admin');
        $admin = $this->account('Admin Pusat', null, 'admin');
        $order = $this->sj($budi);
        $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Salah ketik catatan', ['notes' => '4 koli']);
        $order->revisions()->create([
            'user_id' => $admin->id,
            'source' => TrackingOrderRevision::SOURCE_AI_VERIFICATION,
            'status' => TrackingOrderRevision::STATUS_APPLIED,
            'field_changes' => [['field' => 'nama_dealer', 'label' => 'Nama Dealer', 'old' => 'Toko Abadi', 'new' => 'TOKO ABADI JAYA', 'old_display' => 'Toko Abadi', 'new_display' => 'TOKO ABADI JAYA', 'applied' => true]],
        ]);
        $order->revisions()->create([
            'user_id' => $admin->id,
            'source' => TrackingOrderRevision::SOURCE_REVERT,
            'status' => TrackingOrderRevision::STATUS_APPLIED,
            'field_changes' => [['field' => 'nama_dealer', 'label' => 'Nama Dealer', 'old' => 'TOKO ABADI JAYA', 'new' => 'Toko Abadi', 'old_display' => 'TOKO ABADI JAYA', 'new_display' => '-', 'applied' => true]],
        ]);
        $this->travel(1)->minutes();
        $this->corrections()->submit($order->refresh(), $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);

        $correction = $this->actingAs($budi, 'sanctum')->getJson("/api/tracking-orders/{$order->id}")->assertOk()->json('data.correction');

        $this->assertSame(['editable', 'approval_fields', 'approval_route', 'pending', 'history'], array_keys($correction));
        $this->assertFalse($correction['editable']);
        $this->assertSame(['Admin depo BANDUNG'], $correction['approval_route']);
        $this->assertContains('no_sj', $correction['approval_fields']);
        $this->assertNotContains('notes', $correction['approval_fields']);
        $this->assertNotContains('latitude', $correction['approval_fields']);

        $itemKeys = ['id', 'source', 'status', 'reason', 'changes', 'created_by', 'created_at', 'reviewed_by', 'reviewed_at', 'review_note', 'steps', 'can_cancel'];
        $this->assertSame($itemKeys, array_keys($correction['pending']));
        $this->assertSame(['field' => 'no_sj', 'label' => 'No. SJ', 'kind' => 'text', 'old' => '2610006866', 'new' => '2610006868'], $correction['pending']['changes'][0]);
        $this->assertSame(['label', 'status', 'decided_by', 'decided_at', 'note'], array_keys($correction['pending']['steps'][0]));
        $this->assertMatchesRegularExpression('/Z$/', $correction['pending']['created_at']);

        $history = collect($correction['history']);
        $this->assertCount(3, $history);
        $this->assertTrue($history->every(fn (array $item): bool => array_keys($item) === $itemKeys));

        $user = $history->firstWhere('source', 'user');
        $this->assertSame(['applied', 'Salah ketik catatan', 'Budi', [], false], [$user['status'], $user['reason'], $user['created_by'], $user['steps'], $user['can_cancel']]);

        $repair = $history->first(fn (array $item): bool => $item['source'] === 'system' && $item['changes'][0]['new'] === 'TOKO ABADI JAYA');
        $this->assertNull($repair['created_by'], 'Perbaikan AI dibuat sistem walau admin yang menekan tombolnya');
        $this->assertNull($repair['reason']);
        $this->assertSame([], $repair['steps']);

        $revert = $history->first(fn (array $item): bool => $item['source'] === 'system' && $item['changes'][0]['old'] === 'TOKO ABADI JAYA');
        $this->assertSame('Admin Pusat', $revert['created_by']);
        $this->assertNull($revert['changes'][0]['new']);

        $this->actingAs($budi, 'sanctum')->getJson('/api/tracking-orders')->assertOk()->assertJsonMissingPath('data.0.correction');
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function correct(string $url, User $user, array $fields, ?string $requestId = null, string $reason = 'Salah ketik saat mencatat'): TestResponse
    {
        return $this->actingAs($user, 'sanctum')->post($url, [
            'request_id' => $requestId ?? (string) Str::uuid(),
            'reason' => $reason,
            ...$fields,
        ], ['Accept' => 'application/json']);
    }

    /**
     * Two identical sends at once: the first finishes right after the resend looked up its request_id and found nothing.
     *
     * @param  array<string, mixed>  $wanted
     */
    private function finishFirstRightAfterTheResendChecks(TrackingOrder $order, User $user, array $wanted, string $requestId): void
    {
        $done = false;

        DB::listen(function (QueryExecuted $query) use (&$done, $order, $user, $wanted, $requestId): void {
            if ($done || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'request_id')) {
                return;
            }

            $done = true;
            $this->corrections()->submit(TrackingOrder::query()->findOrFail($order->id), $user, Correction::CHANNEL_APP, 'Salah ketik saat mencatat', $wanted, $requestId);
        });
    }

    /**
     * @param  list<string>  $names
     */
    private function assertApprovalFieldsExclude(PurchaseOrder $receipt, User $user, array $names): void
    {
        $fields = $this->actingAs($user, 'sanctum')->getJson("/api/purchase-orders/{$receipt->id}")->json('data.correction.approval_fields');

        foreach ($names as $name) {
            $this->assertNotContains($name, $fields);
        }

        $this->assertContains('no_do', $fields);
    }
}
