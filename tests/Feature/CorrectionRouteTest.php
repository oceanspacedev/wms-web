<?php

namespace Tests\Feature;

use App\Models\ApprovalRoute;
use App\Models\Correction;
use App\Models\CorrectionStep;
use App\Services\Corrections\CorrectionApprovers;
use App\Services\Corrections\CorrectionRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\CorrectionFixtures;
use Tests\TestCase;

/**
 * Jalur persetujuan: siapa menyetujui, urutannya, langkah yang dilewati, dan super admin.
 */
class CorrectionRouteTest extends TestCase
{
    use CorrectionFixtures;
    use RefreshDatabase;

    public function test_the_seeded_default_route_sends_it_to_the_admin_of_the_recorders_depo(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $other = $this->account('Oki', $this->depo('CIREBON'), 'admin');
        $order = $this->sj($budi);

        $this->assertSame([['type' => 'depo_admin']], ApprovalRoute::query()->sole()->steps);

        $correction = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);

        $this->assertSame(Correction::STATUS_PENDING, $correction->status);
        $this->assertSame([['Admin depo BANDUNG', CorrectionStep::STATUS_WAITING]], $this->steps($correction));
        $this->assertSame('2610006866', $order->refresh()->no_sj);

        $approvers = app(CorrectionApprovers::class);
        $this->assertTrue($approvers->canDecide($correction, $rina));
        $this->assertFalse($approvers->canDecide($correction, $other));
        $this->assertFalse($approvers->canDecide($correction, $budi));

        $approved = $this->corrections()->approve($correction, $rina);

        $this->assertSame(Correction::STATUS_APPROVED, $approved->status);
        $this->assertSame('Rina', $approved->reviewer_name);
        $this->assertSame([['Admin depo BANDUNG', CorrectionStep::STATUS_APPROVED]], $this->steps($approved));
        $this->assertSame('2610006868', $order->refresh()->no_sj);
    }

    public function test_two_steps_are_decided_in_order_and_out_of_turn_is_refused(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $dewi = $this->account('Dewi', null, 'finance');
        $this->defaultRoute([$this->depoAdminStep(), $this->usersStep($dewi)]);
        $order = $this->sj($budi);

        $correction = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Nominal salah ketik', ['jumlah_value_nota' => 1600000]);
        $this->assertSame([['Admin depo BANDUNG', CorrectionStep::STATUS_WAITING], ['Dewi', CorrectionStep::STATUS_WAITING]], $this->steps($correction));

        $this->assertRefused(fn () => $this->corrections()->approve($correction, $dewi), 'Belum giliran Anda memutuskan perbaikan ini.');
        $this->assertRefused(fn () => $this->corrections()->approve($correction, $this->account('Luar', $bandung)), 'Belum giliran Anda memutuskan perbaikan ini.');

        $afterRina = $this->corrections()->approve($correction, $rina, 'Sesuai foto');
        $this->assertSame(Correction::STATUS_PENDING, $afterRina->status);
        $this->assertSame('Dewi', $afterRina->currentStep()?->label);
        $this->assertSame(1500000.0, (float) $order->refresh()->jumlah_value_nota);
        $this->assertRefused(fn () => $this->corrections()->approve($correction, $rina), 'Belum giliran Anda memutuskan perbaikan ini.');

        $final = $this->corrections()->approve($correction, $dewi);
        $this->assertSame(Correction::STATUS_APPROVED, $final->status);
        $this->assertSame([['Admin depo BANDUNG', CorrectionStep::STATUS_APPROVED], ['Dewi', CorrectionStep::STATUS_APPROVED]], $this->steps($final));
        $this->assertSame(['Rina', 'Sesuai foto'], [$final->steps[0]->decider_name, $final->steps[0]->note]);
        $this->assertSame(1600000.0, (float) $order->refresh()->jumlah_value_nota);
    }

    public function test_a_route_without_steps_saves_at_once(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $this->account('Rina', $bandung, 'admin');
        $this->route($bandung, Correction::TYPE_TRACKING_ORDER, []);
        $order = $this->sj($budi);

        $correction = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);

        $this->assertSame(Correction::STATUS_APPLIED, $correction->status);
        $this->assertSame([], $this->steps($correction));
        $this->assertSame('2610006868', $order->refresh()->no_sj);
        $this->assertSame(['fields' => [], 'route' => []], $this->corrections()->plan($order, $budi));
    }

    public function test_the_most_specific_route_wins(): void
    {
        $bandung = $this->depo('BANDUNG');
        $cirebon = $this->depo('CIREBON');
        [$dewi, $eko, $fajar] = [$this->account('Dewi'), $this->account('Eko'), $this->account('Fajar')];
        $this->route(null, Correction::TYPE_TRACKING_ORDER, [$this->usersStep($dewi)]);
        $this->route($bandung, null, [$this->usersStep($eko)]);
        $this->route($bandung, Correction::TYPE_TRACKING_ORDER, [$this->usersStep($fajar)]);

        $sentence = fn (string $kind, ?int $depoId): string => ApprovalRoute::forScope($kind, $depoId)->stepsLabel();

        $this->assertSame('Fajar', $sentence(Correction::TYPE_TRACKING_ORDER, $bandung->id));
        $this->assertSame('Eko', $sentence(Correction::TYPE_PURCHASE_ORDER, $bandung->id));
        $this->assertSame('Dewi', $sentence(Correction::TYPE_TRACKING_ORDER, $cirebon->id));
        $this->assertSame('Admin depo', $sentence(Correction::TYPE_PURCHASE_ORDER, $cirebon->id));

        $budi = $this->account('Budi', $bandung);
        $correction = $this->corrections()->submit($this->sj($budi), $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $this->assertSame([['Fajar', CorrectionStep::STATUS_WAITING]], $this->steps($correction));
    }

    public function test_the_requester_who_is_the_only_depo_admin_is_skipped_and_super_admin_decides(): void
    {
        $bandung = $this->depo('BANDUNG');
        $rina = $this->account('Rina', $bandung, 'admin');
        $super = $this->superAdmin();
        $order = $this->sj($rina);

        $correction = $this->corrections()->submit($order, $rina, Correction::CHANNEL_PANEL, 'Salah ketik nomor', ['no_sj' => '2610006868']);

        $this->assertSame([['Admin depo BANDUNG', CorrectionStep::STATUS_SKIPPED], ['Super admin', CorrectionStep::STATUS_WAITING]], $this->steps($correction));
        $this->assertRefused(fn () => $this->corrections()->approve($correction, $rina), 'Perbaikan Anda sendiri harus diputuskan orang lain.');

        $this->assertSame(Correction::STATUS_APPROVED, $this->corrections()->approve($correction, $super)->status);
        $this->assertSame('2610006868', $order->refresh()->no_sj);
    }

    public function test_when_nobody_is_left_super_admin_decides(): void
    {
        $budi = $this->account('Budi');
        $this->defaultRoute([$this->depoAdminStep(), $this->usersStep($budi)]);
        $super = $this->superAdmin();

        // Tanpa depo tidak ada admin depo; satu-satunya akun yang disebut adalah pengajunya sendiri
        $correction = $this->corrections()->submit($this->sj($budi), $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);

        $this->assertSame([
            ['Admin depo', CorrectionStep::STATUS_SKIPPED],
            ['Budi', CorrectionStep::STATUS_SKIPPED],
            ['Super admin', CorrectionStep::STATUS_WAITING],
        ], $this->steps($correction));
        $this->assertSame(['Super admin'], $this->corrections()->plan($this->sj($budi, ['no_sj' => '2610000001']), $budi)['route']);
        $this->assertTrue(app(CorrectionApprovers::class)->isTurnOf($correction, $super));
    }

    public function test_changing_a_route_does_not_touch_waiting_corrections(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $dewi = $this->account('Dewi');
        $correction = $this->corrections()->submit($this->sj($budi), $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);

        $this->defaultRoute([$this->usersStep($dewi)]);

        $this->assertSame([['Admin depo BANDUNG', CorrectionStep::STATUS_WAITING]], $this->steps($correction->fresh()));
        $this->assertRefused(fn () => $this->corrections()->approve($correction, $dewi), 'Belum giliran Anda memutuskan perbaikan ini.');
        $this->assertSame(Correction::STATUS_APPROVED, $this->corrections()->approve($correction, $rina)->status);
    }

    public function test_super_admin_settles_the_remaining_steps(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $this->account('Rina', $bandung, 'admin');
        $dewi = $this->account('Dewi');
        $super = $this->superAdmin('Pusat');
        $this->defaultRoute([$this->depoAdminStep(), $this->usersStep($dewi)]);
        $order = $this->sj($budi);

        $correction = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $approved = $this->corrections()->approve($correction, $super, 'Dicek pusat');

        $this->assertSame(Correction::STATUS_APPROVED, $approved->status);
        $this->assertSame([['Admin depo BANDUNG', CorrectionStep::STATUS_APPROVED], ['Dewi', CorrectionStep::STATUS_APPROVED]], $this->steps($approved));
        $this->assertSame(['Pusat', 'Pusat'], $approved->steps->pluck('decider_name')->all());
        $this->assertSame('2610006868', $order->refresh()->no_sj);
    }

    public function test_a_rejection_at_step_two_ends_it(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $dewi = $this->account('Dewi');
        $this->defaultRoute([$this->depoAdminStep(), $this->usersStep($dewi), $this->usersStep($this->account('Eko'))]);
        $order = $this->sj($budi);

        $correction = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $this->corrections()->approve($correction, $rina);

        $this->assertRefused(fn () => $this->corrections()->reject($correction, $dewi, ' '), 'Catatan penolakan wajib diisi.');

        $rejected = $this->corrections()->reject($correction, $dewi, 'Foto nota tidak mendukung');

        $this->assertSame([Correction::STATUS_REJECTED, 'Dewi', 'Foto nota tidak mendukung'], [$rejected->status, $rejected->reviewer_name, $rejected->review_note]);
        $this->assertSame([
            ['Admin depo BANDUNG', CorrectionStep::STATUS_APPROVED],
            ['Dewi', CorrectionStep::STATUS_REJECTED],
            ['Eko', CorrectionStep::STATUS_SKIPPED],
        ], $this->steps($rejected));
        $this->assertSame('2610006866', $order->refresh()->no_sj);
        $this->assertRefused(fn () => $this->corrections()->approve($correction, $rina), 'Perbaikan ini sudah diputuskan atau dibatalkan.');
    }

    public function test_whatsapp_goes_once_to_whoever_has_the_turn_and_to_the_requester_at_the_end(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'test-token']);
        Http::fake(['https://wag.test/*' => Http::response(['success' => true])]);
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung, whatsapp: '081200000001');
        $rina = $this->account('Rina', $bandung, 'admin', '081200000002');
        $this->account('Rudi', $bandung, 'admin', '081200000003');
        $dewi = $this->account('Dewi', whatsapp: '081200000004');
        $this->superAdmin('Pusat', '081200000005');
        $this->defaultRoute([$this->depoAdminStep(), $this->usersStep($dewi)]);

        $correction = $this->corrections()->submit($this->sj($budi), $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $this->assertSame(['6281200000002', '6281200000003'], $this->whatsAppRecipients());

        $this->corrections()->approve($correction, $rina);
        $this->assertSame(['6281200000002', '6281200000003', '6281200000004'], $this->whatsAppRecipients());

        $this->corrections()->approve($correction, $dewi);
        $this->assertSame(['6281200000001', '6281200000002', '6281200000003', '6281200000004'], $this->whatsAppRecipients());
    }

    public function test_a_failing_whatsapp_never_breaks_the_correction(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'test-token']);
        Http::fake(['https://wag.test/*' => Http::response(['success' => false], 500)]);
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung, whatsapp: '081200000001');
        $rina = $this->account('Rina', $bandung, 'admin', '081200000002');
        $order = $this->sj($budi);

        $correction = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $this->assertSame(Correction::STATUS_APPROVED, $this->corrections()->approve($correction, $rina)->status);

        $this->assertSame('2610006868', $order->refresh()->no_sj);
        Http::assertSentCount(2);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function steps(Correction $correction): array
    {
        return $correction->steps()->get()->map(fn (CorrectionStep $step): array => [$step->label, $step->status])->all();
    }

    /**
     * Nomor tujuan semua pesan sejauh ini, diurutkan.
     *
     * @return list<string>
     */
    private function whatsAppRecipients(): array
    {
        return Http::recorded()->map(fn (array $pair): string => (string) $pair[0]['recipient']['value'])->sort()->values()->all();
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
        } catch (CorrectionRefused $refused) {
            $this->assertSame($message, $refused->getMessage());

            return;
        }

        $this->fail("Ditunggu penolakan: {$message}");
    }
}
