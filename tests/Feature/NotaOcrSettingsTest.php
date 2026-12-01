<?php

namespace Tests\Feature;

use App\Filament\Pages\NotaOcrSettingsPage;
use App\Filament\Resources\TrackingOrders\Pages\ViewTrackingOrder;
use App\Filament\Widgets\NotaVerificationStatsWidget;
use App\Models\AppSetting;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Models\User;
use App\Services\NotaOcr\ClaudeNotaExtractor;
use App\Services\NotaOcr\GeminiNotaExtractor;
use App\Services\NotaOcr\NotaExtractor;
use App\Services\NotaOcr\NotaOcrSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\FakeNotaExtractor;
use Tests\TestCase;

class NotaOcrSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 09:00:00');
        Storage::fake('public');
        config(['services.nota_ocr.claude.api_key' => null, 'services.nota_ocr.gemini.api_key' => null]);
    }

    public function test_api_keys_are_stored_encrypted_and_kept_when_left_empty(): void
    {
        $settings = app(NotaOcrSettings::class);

        $settings->save(['claude_api_key' => 'sk-ant-rahasia-1234', 'provider' => 'claude']);

        $stored = AppSetting::getValue('nota_ocr.claude_api_key');
        $this->assertNotNull($stored);
        $this->assertStringNotContainsString('rahasia', $stored);
        $this->assertSame('sk-ant-rahasia-1234', $settings->apiKey('claude'));
        $this->assertSame('sk-ant…1234', $settings->maskedApiKey('claude'));

        // Form disimpan lagi tanpa mengisi key: key lama tetap
        $settings->save(['claude_api_key' => null, 'claude_model' => 'claude-sonnet-5-5']);
        $this->assertSame('sk-ant-rahasia-1234', $settings->apiKey('claude'));
        $this->assertSame('claude-sonnet-5-5', $settings->model('claude'));

        // Dihapus dari panel: jatuh ke .env
        config(['services.nota_ocr.claude.api_key' => 'sk-ant-dari-env']);
        $settings->forgetApiKey('claude');
        $this->assertSame('sk-ant-dari-env', $settings->apiKey('claude'));
        $this->assertSame('.env', $settings->apiKeySource('claude'));
    }

    public function test_only_the_selected_provider_is_used_and_each_keeps_its_own_key(): void
    {
        $settings = app(NotaOcrSettings::class);

        $settings->save(['claude_api_key' => 'sk-ant-key', 'provider' => 'gemini', 'gemini_api_key' => 'AIza-key', 'gemini_model' => 'gemini-x']);

        $this->assertInstanceOf(GeminiNotaExtractor::class, $this->activeExtractor());
        $this->assertSame('gemini-x', $settings->model());

        $settings->save(['provider' => 'claude']);

        $this->assertInstanceOf(ClaudeNotaExtractor::class, $this->activeExtractor());
        $this->assertSame('sk-ant-key', $settings->apiKey());
        $this->assertSame('AIza-key', $settings->apiKey('gemini'));
    }

    public function test_admin_saves_provider_and_mode_from_the_form(): void
    {
        $this->actingAs($this->admin());
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['name' => 'models/gemini-2.5-flash'])]);
        $settings = app(NotaOcrSettings::class);

        Livewire::test(NotaOcrSettingsPage::class)
            ->assertFormSet(['provider' => 'claude', 'mode' => NotaOcrSettings::MODE_MANUAL])
            ->fillForm([
                'provider' => 'gemini',
                'model' => 'gemini-2.5-flash',
                'api_key' => 'AIza-rahasia',
                'mode' => NotaOcrSettings::MODE_AUTO,
                'batch_size' => 5,
                'interval_minutes' => 30,
                'max_failed_attempts' => 2,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Tersimpan')
            ->assertFormSet(['api_key' => null]);

        $this->assertTrue($settings->isAutoEnabled());
        $this->assertSame('gemini', $settings->provider());
        $this->assertSame('AIza-rahasia', $settings->apiKey());
        $this->assertSame(5, $settings->batchSize());
        $this->assertSame(30, $settings->intervalMinutes());
        Http::assertSent(fn ($request): bool => $request->hasHeader('x-goog-api-key', 'AIza-rahasia'));

        // Pindah ke Claude yang belum punya key: tersimpan dengan peringatan, key Gemini tetap ada
        Livewire::test(NotaOcrSettingsPage::class)
            ->fillForm(['provider' => 'claude', 'model' => 'claude-haiku-5-5', 'claude_effort' => 'low', 'mode' => NotaOcrSettings::MODE_OFF])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Tersimpan, API key belum diisi');

        $this->assertSame('claude', $settings->provider());
        $this->assertSame('claude-haiku-5-5', $settings->model());
        $this->assertSame('low', $settings->claudeEffort());
        $this->assertSame('AIza-rahasia', $settings->apiKey('gemini'));
        $this->assertFalse($settings->isEnabled());
        $this->assertFalse($settings->isAutoEnabled());
    }

    public function test_saving_a_rejected_claude_key_shows_the_reason_not_the_raw_sdk_error(): void
    {
        $this->actingAs($this->admin());
        $claude = fn (?string $apiKey) => new ClaudeNotaExtractor(
            apiKey: $apiKey,
            model: 'claude-opus-5-5',
            transporter: $this->anthropicReturning(401, ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]),
        );
        $this->app->bind(NotaExtractor::class, fn () => $claude(app(NotaOcrSettings::class)->apiKey()));

        Livewire::test(NotaOcrSettingsPage::class)
            ->fillForm(['provider' => 'claude', 'api_key' => 'sk-ant-salah'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified(
                Notification::make()
                    ->title('Tersimpan, tapi gagal terhubung')
                    ->body('Claude (401): invalid x-api-key')
                    ->danger()
                    ->persistent(),
            );

        $this->assertSame('sk-ant-salah', app(NotaOcrSettings::class)->apiKey());
    }

    public function test_a_reachable_claude_model_connects(): void
    {
        $extractor = new ClaudeNotaExtractor(
            apiKey: 'sk-ant-benar',
            model: 'claude-opus-5-5',
            transporter: $this->anthropicReturning(200, ['type' => 'model', 'id' => 'claude-opus-5-5', 'display_name' => 'Claude Opus 5.5', 'created_at' => '2026-01-01T00:00:00Z']),
        );

        $extractor->testConnection();

        $this->addToAssertionCount(1);
    }

    public function test_switching_provider_in_the_form_loads_that_providers_model(): void
    {
        $this->actingAs($this->admin());
        app(NotaOcrSettings::class)->save(['gemini_model' => 'gemini-2.5-pro']);

        Livewire::test(NotaOcrSettingsPage::class)
            ->fillForm(['provider' => 'gemini'])
            ->assertFormSet(['model' => 'gemini-2.5-pro'])
            ->assertFormFieldHidden('claude_effort')
            ->assertFormFieldHidden('batch_size');
    }

    public function test_deleting_a_key_only_touches_the_provider_selected_in_the_form(): void
    {
        $this->actingAs($this->admin());
        $settings = app(NotaOcrSettings::class);
        $settings->save(['provider' => 'claude', 'claude_api_key' => 'sk-ant-key', 'gemini_api_key' => 'AIza-key']);

        Livewire::test(NotaOcrSettingsPage::class)
            ->fillForm(['provider' => 'gemini'])
            ->callAction(TestAction::make('forgetKey')->schemaComponent('api_key', schema: 'form'))
            ->assertNotified('Key dihapus');

        $this->assertNull($settings->apiKey('gemini'));
        $this->assertSame('sk-ant-key', $settings->apiKey('claude'));
        $this->assertSame('claude', $settings->provider());
    }

    public function test_flagged_count_links_to_the_filtered_surat_jalan_list(): void
    {
        $this->actingAs($this->admin());
        $order = $this->orderWithPhoto();
        $order->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_NEEDS_REVIEW, 'nota_verified_at' => now()])->saveQuietly();

        Livewire::test(NotaVerificationStatsWidget::class)
            ->assertSee('Perlu dicek')
            ->assertSee('filters%5Bnota_verification_status%5D%5Bvalue%5D=needs_review', escape: false);

        // Statistik ikut dirender bersama halaman, bukan placeholder lazy yang lalu mendorong form turun.
        $this->get(NotaOcrSettingsPage::getUrl())
            ->assertOk()
            ->assertSee('Provider AI')
            ->assertSee('Perlu dicek')
            ->assertDontSee('fi-loading-section', escape: false);
    }

    public function test_switching_the_feature_off_hides_the_button_and_stops_the_cron(): void
    {
        $this->actingAs($this->admin());
        $this->useFakeExtractor();
        $order = $this->orderWithPhoto();
        app(NotaOcrSettings::class)->save(['mode' => NotaOcrSettings::MODE_OFF]);

        Livewire::test(ViewTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('verifyNota');

        $this->artisan('surat-jalan:verify-nota --scheduled')->assertSuccessful();
        $this->assertNull($order->refresh()->nota_verified_at);
    }

    public function test_cron_processes_a_small_batch_newest_first_and_waits_for_the_interval(): void
    {
        $extractor = $this->useFakeExtractor();
        $orders = collect(range(1, 4))->map(fn (int $i): TrackingOrder => $this->orderWithPhoto("261100000{$i}"));
        $settings = app(NotaOcrSettings::class);

        // Otomatis belum dinyalakan: cron tidak bekerja
        $this->artisan('surat-jalan:verify-nota --scheduled')->assertSuccessful();
        $this->assertSame(0, $extractor->calls);

        $settings->save(['mode' => NotaOcrSettings::MODE_AUTO, 'batch_size' => 3, 'interval_minutes' => 15]);
        $this->artisan('surat-jalan:verify-nota --scheduled')->assertSuccessful();

        $this->assertSame(3, $extractor->calls);
        $this->assertNull($orders[0]->refresh()->nota_verified_at);
        $this->assertNotNull($orders[3]->refresh()->nota_verified_at);
        $this->assertNotNull($settings->lastRunAt());

        // Belum 15 menit: putaran berikutnya dilewati
        Carbon::setTestNow(now()->addMinutes(5));
        $this->artisan('surat-jalan:verify-nota --scheduled')->assertSuccessful();
        $this->assertSame(3, $extractor->calls);

        Carbon::setTestNow(now()->addMinutes(10));
        $this->artisan('surat-jalan:verify-nota --scheduled')->assertSuccessful();
        $this->assertSame(4, $extractor->calls);
        $this->assertNotNull($orders[0]->refresh()->nota_verified_at);
    }

    public function test_cron_retries_failed_photos_after_a_pause_up_to_the_limit(): void
    {
        $extractor = $this->useFakeExtractor();
        app(NotaOcrSettings::class)->save(['mode' => NotaOcrSettings::MODE_AUTO, 'batch_size' => 5, 'interval_minutes' => 5, 'max_failed_attempts' => 2]);

        $order = $this->orderWithPhoto();
        $order->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_FAILED, 'nota_verified_at' => now()->subHour()])->saveQuietly();
        $order->revisions()->create(['source' => TrackingOrderRevision::SOURCE_AI_VERIFICATION, 'status' => TrackingOrderRevision::STATUS_FAILED]);

        // Baru gagal 1 jam lalu: belum dicoba ulang
        $this->artisan('surat-jalan:verify-nota --scheduled')->assertSuccessful();
        $this->assertSame(0, $extractor->calls);

        Carbon::setTestNow(now()->addHours(6));
        $this->artisan('surat-jalan:verify-nota --scheduled')->assertSuccessful();
        $this->assertSame(1, $extractor->calls);

        // Sudah mencapai batas gagal: tidak dicoba lagi
        $exhausted = $this->orderWithPhoto('2611000009');
        $exhausted->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_FAILED, 'nota_verified_at' => now()->subDay()])->saveQuietly();
        $exhausted->revisions()->createMany(array_fill(0, 2, ['source' => TrackingOrderRevision::SOURCE_AI_VERIFICATION, 'status' => TrackingOrderRevision::STATUS_FAILED]));

        Carbon::setTestNow(now()->addMinutes(10));
        $this->artisan('surat-jalan:verify-nota --scheduled')->assertSuccessful();
        $this->assertSame(1, $extractor->calls);

        // Foto sudah dibaca tapi tidak terbaca: token sudah terpakai, tidak dicoba ulang
        $unreadable = $this->orderWithPhoto('2611000010');
        $unreadable->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_FAILED, 'nota_verified_at' => now()->subDay()])->saveQuietly();
        $unreadable->revisions()->create(['source' => TrackingOrderRevision::SOURCE_AI_VERIFICATION, 'status' => TrackingOrderRevision::STATUS_FAILED, 'extraction' => ['image_quality' => 'unreadable']]);

        Carbon::setTestNow(now()->addMinutes(10));
        $this->artisan('surat-jalan:verify-nota --scheduled')->assertSuccessful();
        $this->assertSame(1, $extractor->calls);
    }

    /**
     * PSR-18 client tiruan untuk SDK Anthropic: tidak ada request yang keluar ke api.anthropic.com.
     *
     * @param  array<string, mixed>  $body
     */
    private function anthropicReturning(int $status, array $body): ClientInterface
    {
        return new class($status, $body) implements ClientInterface
        {
            /** @param  array<string, mixed>  $body */
            public function __construct(private int $status, private array $body) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response($this->status, ['Content-Type' => 'application/json'], (string) json_encode($this->body));
            }
        };
    }

    private function useFakeExtractor(): FakeNotaExtractor
    {
        $extractor = new FakeNotaExtractor(FakeNotaExtractor::record2005Fields());
        $this->app->instance(NotaExtractor::class, $extractor);

        return $extractor;
    }

    private function activeExtractor(): object
    {
        return app(NotaExtractor::class);
    }

    private function orderWithPhoto(string $digits = '2611006208'): TrackingOrder
    {
        $path = "tracking-orders/nota/sj-{$digits}_nota.jpg";
        Storage::disk('public')->put($path, UploadedFile::fake()->image('nota.jpg', 800, 600)->getContent());

        return TrackingOrder::create([
            'no_sj' => "SJ-{$digits}",
            'nama_dealer' => 'RO cell',
            'jumlah_value_nota' => 20244000,
            'tanggal_nota' => '2025-11-30',
            'foto_nota_sj' => $path,
        ]);
    }

    private function admin(): User
    {
        $role = Role::findOrCreate('super_admin', 'web');

        foreach (['View:NotaOcrSettingsPage', 'ViewAny:TrackingOrder', 'View:TrackingOrder', 'Update:TrackingOrder'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $admin = User::factory()->create(['name' => 'Admin']);
        $admin->assignRole($role);

        return $admin;
    }
}
