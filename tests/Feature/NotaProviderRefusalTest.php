<?php

namespace Tests\Feature;

use App\Filament\Resources\TrackingOrders\Pages\EditTrackingOrder;
use App\Filament\Widgets\NotaVerificationStatsWidget;
use App\Jobs\VerifyTrackingOrderNotaJob;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Models\User;
use App\Services\NotaOcr\NotaOcrSettings;
use App\Services\NotaOcr\NotaProviderUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Provider AI yang menolak (kuota, izin, server sibuk, koneksi) bukan kegagalan SJ: putaran berhenti, SJ tetap
 * antre tanpa riwayat gagal, dan alasannya terlihat admin.
 */
class NotaProviderRefusalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        app(NotaOcrSettings::class)->save(['mode' => NotaOcrSettings::MODE_AUTO, 'provider' => NotaOcrSettings::PROVIDER_GEMINI, 'gemini_api_key' => 'AIza-test']);
    }

    public function test_a_refusing_provider_stops_the_round_and_leaves_the_sj_queued(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Resource has been exhausted']], 429)]);
        $first = $this->order('2611000001');
        $second = $this->order('2611000002');

        $this->artisan('surat-jalan:verify-nota --pending')->assertFailed();

        Http::assertSentCount(1);
        foreach ([$first, $second] as $order) {
            $order->refresh();
            $this->assertSame([null, null], [$order->nota_verified_at, $order->nota_verification_status]);
            $this->assertSame(0, $order->revisions()->count());
        }

        $this->assertSame(2, TrackingOrder::query()->awaitingNotaVerification()->count());
        $this->assertStringStartsWith('Gemini gagal (429): Resource has been exhausted', app(NotaOcrSettings::class)->lastProviderRefusal()['message']);
    }

    public function test_the_scheduled_round_waits_for_the_next_interval_after_a_refusal(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response('upstream connect error', 503)]);
        $order = $this->order('2611000001');

        $this->artisan('surat-jalan:verify-nota --scheduled')->assertFailed();

        $settings = app(NotaOcrSettings::class);
        $this->assertNotNull($settings->lastRunAt());
        $this->assertFalse($settings->isDue());
        $this->assertNull($order->refresh()->nota_verification_status);
    }

    public function test_a_photo_problem_is_still_recorded_as_a_failure(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Unable to process input image']], 400)]);
        $order = $this->order('2611000001');

        $this->artisan('surat-jalan:verify-nota --pending')->assertSuccessful();

        $this->assertSame(TrackingOrderRevision::STATUS_FAILED, $order->refresh()->nota_verification_status);
        $this->assertStringStartsWith('Gemini gagal (400)', $order->revisions()->sole()->error_message);
        $this->assertNull(app(NotaOcrSettings::class)->lastProviderRefusal());
    }

    public function test_a_queued_job_leaves_the_sj_untouched_and_a_success_clears_the_reason(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Permission denied']], 403)]);
        $order = $this->order('2611000001');

        VerifyTrackingOrderNotaJob::dispatchSync($order->id);

        $this->assertSame(0, $order->revisions()->count());
        $this->assertNull($order->refresh()->nota_verification_status);
        $this->assertStringStartsWith('Gemini gagal (403)', app(NotaOcrSettings::class)->lastProviderRefusal()['message']);

        $this->actingAs($this->admin());
        Livewire::test(NotaVerificationStatsWidget::class)->assertSee('AI menolak');
    }

    public function test_a_missing_api_key_is_a_refusal_too(): void
    {
        app(NotaOcrSettings::class)->forgetApiKey(NotaOcrSettings::PROVIDER_GEMINI);
        config(['services.nota_ocr.gemini.api_key' => null]);
        $order = $this->order('2611000001');

        $this->artisan('surat-jalan:verify-nota --pending')->assertFailed();

        $this->assertSame(0, $order->revisions()->count());
        $this->assertStringContainsString('Belum ada API key', (string) app(NotaOcrSettings::class)->lastProviderRefusal()['message']);
    }

    public function test_the_verifikasi_nota_button_still_shows_the_message(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Service unavailable']], 503)]);
        $order = $this->order('2611000001');
        $this->actingAs($this->admin());

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('verifyNota')
            ->assertNotified('AI sedang tidak bisa dipakai');

        $this->assertSame(0, $order->revisions()->count());
    }

    public function test_provider_statuses_are_told_apart_from_photo_problems(): void
    {
        foreach ([401, 403, 404, 429, 500, 503] as $status) {
            $this->assertTrue(NotaProviderUnavailable::isProviderStatus($status), (string) $status);
        }

        foreach ([400, 413, 422] as $status) {
            $this->assertFalse(NotaProviderUnavailable::isProviderStatus($status), (string) $status);
        }
    }

    public function test_the_migration_requeues_sj_whose_only_failures_are_provider_refusals(): void
    {
        $refused = $this->failedOrder('2611000001', ['Gemini gagal (403): Your project has been denied access', 'Gemini gagal (429): Resource has been exhausted']);
        $unreachable = $this->failedOrder('2611000002', ['Gemini gagal (503): The model is overloaded', 'Gemini tidak bisa dihubungi (cURL error 28: Operation timed out)']);
        $mixed = $this->failedOrder('2611000003', ['Gemini gagal (429): Resource has been exhausted', 'Foto nota tidak terbaca.']);
        $photo = $this->failedOrder('2611000004', ['Gemini gagal (400): Unable to process input image']);
        $repaired = $this->failedOrder('2611000005', ['Gemini gagal (429): Resource has been exhausted']);
        $repaired->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_APPLIED])->saveQuietly();

        (require database_path('migrations/2026_12_24_150100_requeue_nota_verifications_refused_by_provider.php'))->up();

        foreach ([$refused, $unreachable] as $order) {
            $this->assertSame([null, null], [$order->refresh()->nota_verification_status, $order->nota_verified_at]);
        }

        $this->assertSame(TrackingOrderRevision::STATUS_FAILED, $mixed->refresh()->nota_verification_status);
        $this->assertSame(TrackingOrderRevision::STATUS_FAILED, $photo->refresh()->nota_verification_status);
        $this->assertSame(TrackingOrderRevision::STATUS_APPLIED, $repaired->refresh()->nota_verification_status);
        $this->assertSame(8, TrackingOrderRevision::query()->count(), 'Riwayat kegagalan lama tetap disimpan');
        $this->assertSame([$refused->id, $unreachable->id], TrackingOrder::query()->awaitingNotaVerification()->orderBy('id')->pluck('id')->all());
    }

    private function order(string $digits): TrackingOrder
    {
        $path = "tracking-orders/nota/sj-{$digits}_nota.jpg";
        Storage::disk('public')->put($path, UploadedFile::fake()->image('nota.jpg', 640, 480)->getContent());

        return TrackingOrder::create([
            'no_sj' => $digits,
            'nama_dealer' => 'RO cell',
            'jumlah_value_nota' => 20244000,
            'tanggal_pengiriman' => '2026-11-30',
            'foto_nota_sj' => $path,
        ]);
    }

    /**
     * @param  list<string>  $messages
     */
    private function failedOrder(string $digits, array $messages): TrackingOrder
    {
        $order = $this->order($digits);

        foreach ($messages as $message) {
            $order->revisions()->create(['source' => TrackingOrderRevision::SOURCE_AI_VERIFICATION, 'status' => TrackingOrderRevision::STATUS_FAILED, 'error_message' => $message]);
        }

        $order->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_FAILED, 'nota_verified_at' => now()])->saveQuietly();

        return $order;
    }

    private function admin(): User
    {
        $role = Role::findOrCreate('super_admin', 'web');

        foreach (['ViewAny:TrackingOrder', 'View:TrackingOrder', 'Update:TrackingOrder'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $admin = User::factory()->create(['name' => 'Admin']);
        $admin->assignRole($role);

        return $admin;
    }
}
