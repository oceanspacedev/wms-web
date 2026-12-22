<?php

namespace Tests\Feature;

use App\Filament\Resources\DealerReturns\Pages\ManageDealerReturns;
use App\Jobs\SendDealerReturnWhatsAppJob;
use App\Models\DealerReturn;
use App\Models\Depo;
use App\Models\User;
use App\Models\WhatsappOtp;
use App\Services\DealerReturnService;
use App\Services\WhatsAppNotificationService;
use App\Support\WhatsAppNumber;
use Database\Seeders\DealerReturnSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DealerReturnTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->freezeTime();
    }

    private function payload(): array
    {
        $data = ['dealer' => 'Jaya', 'pic' => 'Ayu', 'phone' => '081234567890', 'invoice' => 'INV-1', 'purchased_at' => today()->subDays(45)->toDateString(),
            'brand' => 'Xiaomi', 'product' => 'Redmi Note 14', 'imei' => '012345678901234', 'category' => 'DOA', 'complaint' => 'Tidak menyala'];
        foreach (['receipt', 'label', 'front', 'back', 'accessories'] as $key) {
            $data[$key] = UploadedFile::fake()->create($key.'.jpg', 10, 'image/jpeg');
        }
        foreach (['issue', 'unboxing'] as $key) {
            $data[$key] = UploadedFile::fake()->create($key.'.mp4', 120, 'video/mp4');
        }

        return $data;
    }

    private function admin(?int $depo = null): User
    {
        $user = User::factory()->create(['depo_id' => $depo]);
        $user->givePermissionTo(['ViewAny:DealerReturn', 'View:DealerReturn', 'Update:DealerReturn', 'Create:DealerReturn']);

        return $user;
    }

    public function test_demo_returns_cover_each_status_without_duplicates_or_notifications(): void
    {
        $depo = Depo::factory()->create();
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $this->seed(DealerReturnSeeder::class);
        $this->seed(DealerReturnSeeder::class);
        $claims = DealerReturn::all();

        $expectedStatuses = array_values(array_diff(array_keys(DealerReturn::STATUSES), ['awaiting_handover']));
        $this->assertEqualsCanonicalizing($expectedStatuses, $claims->pluck('status')->all());
        $this->assertSame($depo->id, $claims->firstWhere('status', 'approved')->depo_id);
        foreach ($claims as $claim) {
            $this->assertFalse(WhatsAppNumber::isValid($claim->phone));
            $this->assertSame($claim->status, last($claim->history)['status']);
            $this->get(route('returns.status', $claim->token))->assertOk()->assertSee($claim->number());
        }
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
    }

    public function test_demo_evidence_is_private_playable_and_independent_for_each_claim(): void
    {
        $this->seed(DealerReturnSeeder::class);
        $claims = DealerReturn::all();
        $paths = [];
        foreach ($claims as $claim) {
            $extra = match ($claim->category) {
                'DOA' => ['unboxing', 'issue'],
                'DAP' => ['sale', 'issue'],
                'FISIK' => ['damage', 'unboxing'],
            };
            $this->assertEqualsCanonicalizing(['receipt', 'label', 'front', 'back', 'accessories', ...$extra], array_keys($claim->evidence));
            Storage::disk('local')->assertExists(array_values($claim->evidence));
            $paths = [...$paths, ...array_values($claim->evidence)];
        }
        $expectedCount = count(array_diff(array_keys(DealerReturn::STATUSES), ['awaiting_handover']));
        $this->assertCount(7 * $expectedCount, array_unique($paths));

        $claim = $claims->firstWhere('category', 'DOA');
        $video = route('returns.evidence', [$claim, 'unboxing']);
        $this->get($video)->assertForbidden();
        $this->actingAs($this->admin());
        $this->get(route('returns.evidence', [$claim, 'front']))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get($video, ['Range' => 'bytes=0-1023'])->assertStatus(206)
            ->assertHeader('Content-Type', 'video/mp4')->assertHeader('Content-Length', '1024');
        Livewire::test(ManageDealerReturns::class)
            ->mountAction(TestAction::make('detail')->table($claim))
            ->assertMountedActionModalSee(['Bukti foto', 'Bukti video', $video, 'Video kendala', 'Pratinjau bukti retur', 'Tutup pratinjau']);

        $claim->evidence = ['front' => 'dealer-returns/revision.jpg'] + $claim->evidence;
        $claim->save();
        $this->seed(DealerReturnSeeder::class);
        $this->assertSame('dealer-returns/revision.jpg', $claim->refresh()->evidence['front']);
    }

    public function test_dealer_can_submit_on_day_45_and_only_authorized_staff_can_open_evidence(): void
    {
        $url = route('returns.store');
        $this->get('/retur')->assertOk()->assertSee('Nama toko atau dealer')
            ->assertSee(['Detail kerusakan', 'Nota konsumen', 'Video unboxing', 'Video kendala'])
            ->assertSee(['Dead on Arrival — unit mati total', 'Dead at Purchase — unit mengalami kendala fungsi'])
            ->assertDontSee('Tambah bukti lainnya')
            ->assertDontSee('name="depo_id"', false)->assertDontSee('name="dealer_code"', false);
        $depo = Depo::factory()->create();
        $response = $this->post($url, $this->payload() + [
            'depo_id' => $depo->id, 'depo_name' => $depo->nama, 'dealer_code' => 'D01', 'status' => 'approved',
        ]);
        $response->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $this->assertSame('Jaya', $claim->dealer);
        $this->assertNull($claim->depo_id);
        $this->assertNull($claim->depo_name);
        $this->assertNull($claim->dealer_code);
        $this->assertSame('pending', $claim->status);
        $response->assertRedirectToRoute('returns.status', $claim->token);
        $this->get(route('returns.status', $claim->token))->assertOk()->assertSee($claim->number())->assertDontSee($claim->imei)
            ->assertSee('Terima kasih! Pengajuan retur Anda berhasil dikirim.')
            ->assertSee('Mohon tunggu verifikasi dari tim kami.');
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertDontSee('Pengajuan retur Anda berhasil dikirim.')
            ->assertSee('Langkah berikutnya');
        Storage::disk('local')->assertExists($claim->evidence['issue']);
        $proof = route('returns.evidence', [$claim, 'issue']);
        $this->get($proof)->assertForbidden();
        $this->actingAs($this->admin($depo->id))->get($proof)->assertForbidden();
        Livewire::test(ManageDealerReturns::class)->assertCanNotSeeTableRecords([$claim]);
        $this->actingAs($this->admin())->get($proof)->assertOk();
        Livewire::test(ManageDealerReturns::class)->assertCanSeeTableRecords([$claim])->assertSee('Form umum')
            ->callAction(TestAction::make('review')->table($claim), data: ['status' => 'approved', 'note' => 'Kirim ke gudang pusat.'])
            ->assertActionMounted(TestAction::make('review')->table($claim))
            ->callMountedAction(['confirmed' => true])
            ->assertHasNoActionErrors();
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee('Silakan kirim unit ke alamat retur yang diberikan admin.')->assertSee('Ajukan retur baru');
        $this->post($url, $this->payload())->assertSessionHasErrors('imei');
        $this->assertDatabaseCount('dealer_returns', 1);
    }

    public function test_return_table_shows_and_finds_the_contact_submitted_by_the_dealer(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $this->post(route('returns.store'), $this->payload())->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $other = DealerReturn::factory()->create(['pic' => 'Budi', 'phone' => '081222233334', 'dealer' => 'Dummy Cell']);
        $this->actingAs($this->admin());

        Livewire::test(ManageDealerReturns::class)
            ->assertSeeInOrder(['Dealer', 'Nama PIC', 'Produk'])
            ->assertTableColumnStateSet('pic', 'Ayu', $claim)
            ->assertSeeInOrder(['Jaya', 'Ayu', '081234567890'])
            ->searchTable('Ayu')->assertCanSeeTableRecords([$claim])->assertCanNotSeeTableRecords([$other])
            ->searchTable('081222233334')->assertCanSeeTableRecords([$other])->assertCanNotSeeTableRecords([$claim]);
    }

    public function test_staff_can_inspect_evidence_and_the_decision_in_return_dialogs(): void
    {
        $this->actingAs($this->admin());
        $claim = DealerReturn::factory()->create([
            'category' => 'DAP',
            'sold_at' => today(),
            'evidence' => ['sale' => 'sale.jpg', 'issue' => 'issue.mp4'],
        ]);

        Livewire::test(ManageDealerReturns::class)
            ->mountAction(TestAction::make('review')->table($claim))
            ->assertMountedActionModalSee([
                'Verifikasi retur · '.$claim->number(),
                'Tanggal penjualan ke konsumen', $claim->complaint,
                'Bukti foto', route('returns.evidence', [$claim, 'sale']),
                'Bukti video', route('returns.evidence', [$claim, 'issue']),
                'Setujui pengiriman ke depo', 'Tidak layak retur · Jangan kirim', 'Simpan keputusan',
            ])
            ->assertMountedActionModalDontSee('Video unboxing');

        $claim->transition('rejected', 'Nomor faktur tidak sesuai.', auth()->user());
        Livewire::test(ManageDealerReturns::class)
            ->mountAction(TestAction::make('detail')->table($claim))
            ->assertMountedActionModalSee([
                'Detail retur · '.$claim->number(),
                'Alasan penolakan', 'Nomor faktur tidak sesuai.',
                route('returns.status', $claim->token),
            ])
            ->assertMountedActionModalDontSee('Simpan keputusan');
    }

    public function test_legacy_links_redirect_to_the_common_form_without_dealer_details(): void
    {
        $this->get('/retur/form/1?dealer=Jaya&code=D01&expires=1&signature=old')->assertRedirect('/retur');
        $this->get('/retur?dealer=Jaya')->assertOk()->assertDontSee('Jaya');
    }

    public function test_public_submission_requires_a_dealer_name(): void
    {
        $payload = $this->payload();
        unset($payload['dealer']);
        $this->post(route('returns.store'), $payload)->assertSessionHasErrors(['dealer' => 'Nama toko atau dealer wajib diisi.']);
        $this->assertDatabaseEmpty('dealer_returns');
    }

    public static function invalidCases(): array
    {
        return [
            'terlambat' => [46, 'DOA', ['purchased_at']],
            'masa depan' => [-1, 'DOA', ['purchased_at']],
            'fisik' => [0, 'FISIK', ['damage']],
            'dap' => [1, 'DAP', ['sold_at', 'sale']],
            'kategori' => [1, 'OTHER', ['category']],
        ];
    }

    #[DataProvider('invalidCases')]
    public function test_rejects_invalid_dates_and_incomplete_evidence(int $days, string $category, array $errors): void
    {
        $payload = $this->payload();
        $payload['category'] = $category;
        $payload['purchased_at'] = today()->subDays($days)->toDateString();
        $payload['issue'] = UploadedFile::fake()->create('file.txt', 5, 'text/plain');
        $this->post(route('returns.store'), $payload)->assertSessionHasErrors([...$errors, 'issue']);
        $this->assertDatabaseEmpty('dealer_returns');
    }

    public function test_canceling_confirmation_preserves_the_review_and_sends_nothing_until_confirmed(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create();
        $this->actingAs($this->admin());
        $review = TestAction::make('review')->table($claim);
        $approval = ['status' => 'approved', 'note' => 'Kirim ke gudang.'];

        $page = Livewire::test(ManageDealerReturns::class)
            ->callAction($review, data: $approval)
            ->assertHasNoErrors()
            ->assertMountedActionModalSeeHtml(['role="alert"', 'wire:click="callMountedAction({ confirmed: true })"'])
            ->assertActionMounted($review)
            ->assertCount('mountedActions', 1)
            ->assertMountedActionModalSee(['Setujui pengiriman '.$claim->number().'?', $claim->dealer, 'Ya, setujui pengiriman', 'Kembali'])
            ->assertMountedActionModalDontSee('Simpan keputusan')
            ->callMountedAction()
            ->assertActionMounted($review)
            ->call('cancelDecisionConfirmation')
            ->assertMountedActionModalSee('Simpan keputusan')
            ->assertMountedActionModalDontSee('Ya, setujui pengiriman')
            ->assertActionMounted($review)
            ->assertActionDataSet($approval);

        $page->setActionData(['status' => 'rejected', 'note' => 'Segel sudah rusak.'])
            ->callMountedAction()
            ->assertActionMounted($review)
            ->assertCount('mountedActions', 1)
            ->assertMountedActionModalSee(['Tolak retur '.$claim->number().'?', 'tidak mengirim unit', 'Ya, tolak retur']);
        $this->assertSame('pending', $claim->refresh()->status);
        $this->assertSame([], $claim->history);
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);

        $page->callMountedAction(['confirmed' => true])->assertHasNoActionErrors()->assertSet('mountedActions', []);
        $this->assertSame('rejected', $claim->refresh()->status);
        $this->assertSame('Segel sudah rusak.', last($claim->history)['note']);
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, 1);
    }

    public function test_confirmation_is_reset_when_reopening_a_return(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create();
        $this->actingAs($this->admin());
        $review = TestAction::make('review')->table($claim);
        $data = ['status' => 'approved', 'note' => 'Kirim ke gudang.'];

        Livewire::test(ManageDealerReturns::class)
            ->callAction($review, data: $data)
            ->assertMountedActionModalSee('Ya, setujui pengiriman')
            ->unmountAction()
            ->mountAction($review)
            ->assertMountedActionModalSee('Simpan keputusan')
            ->assertSet('pendingDecision', null)
            ->setActionData($data)
            ->callMountedAction(['confirmed' => true])
            ->assertMountedActionModalSee('Ya, setujui pengiriman');

        $this->assertSame('pending', $claim->refresh()->status);
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
    }

    public function test_review_refuses_revision_and_requires_a_note_for_both_decisions(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create();
        $this->actingAs($this->admin());
        $review = TestAction::make('review')->table($claim);
        Livewire::test(ManageDealerReturns::class)->assertCanSeeTableRecords([$claim])
            ->callAction($review, data: ['status' => 'revision', 'note' => 'Lengkapi kronologi'])->assertHasActionErrors(['status']);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($review, data: ['status' => 'rejected', 'note' => ''])->assertHasActionErrors(['note']);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($review, data: ['status' => 'approved'])->assertHasActionErrors(['note' => 'required']);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($review, data: ['status' => 'approved', 'note' => '   '])->assertHasActionErrors(['note' => 'required']);
        $this->assertSame('pending', $claim->refresh()->status);
        $this->assertSame([], $claim->history);
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
    }

    public function test_approval_without_a_note_is_also_refused_outside_the_admin_form(): void
    {
        $claim = DealerReturn::factory()->create();
        $this->expectException(ValidationException::class);
        app(DealerReturnService::class)->review($claim, 'approved', null, $this->admin());
    }

    public function test_dealer_can_resubmit_an_existing_revision_once(): void
    {
        $claim = DealerReturn::factory()->create([
            'status' => 'revision',
            'history' => [['status' => 'revision', 'note' => 'Lengkapi kronologi', 'at' => now()->format('d/m/Y H:i'), 'by' => 'Admin']],
        ]);
        $url = route('returns.status', $claim->token);
        $this->get($url)->assertOk()->assertSee('Lengkapi kronologi');
        $changes = ['pic' => 'Ayu', 'phone' => '081234567890', 'complaint' => 'Mati sejak dibuka', 'imei' => '000000000000000'];
        $this->post($url, $changes)->assertRedirect($url);
        $this->post($url, $changes)->assertForbidden();
        $this->assertSame('pending', $claim->refresh()->status);
        $this->assertSame('Mati sejak dibuka', $claim->complaint);
        $this->assertNotSame($changes['imei'], $claim->imei);
        $this->assertCount(2, $claim->history);
    }

    public function test_approval_shows_shipping_instructions_to_the_dealer(): void
    {
        $claim = DealerReturn::factory()->create();
        $this->actingAs($this->admin());
        Livewire::test(ManageDealerReturns::class)
            ->callAction(TestAction::make('review')->table($claim), data: ['status' => 'approved', 'note' => 'Sertakan semua aksesori.'])
            ->assertActionMounted(TestAction::make('review')->table($claim))
            ->callMountedAction(['confirmed' => true])
            ->assertHasNoActionErrors();
        $this->assertSame('approved', $claim->refresh()->status);
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee('Disetujui untuk dikirim')
            ->assertSee('Kirim unit ke depo '.$claim->depo_name)
            ->assertDontSee('Jangan kirim unit');
    }

    public function test_rejection_releases_imei_for_new_dap_claim(): void
    {
        $payload = $this->payload();
        $claim = DealerReturn::factory()->create(['imei' => $payload['imei']]);
        $this->actingAs($this->admin());
        Livewire::test(ManageDealerReturns::class)
            ->callAction(TestAction::make('review')->table($claim), data: ['status' => 'rejected', 'note' => 'Faktur salah'])
            ->assertActionMounted(TestAction::make('review')->table($claim))
            ->callMountedAction(['confirmed' => true])
            ->assertHasNoActionErrors();
        $this->assertSame('rejected', $claim->refresh()->status);
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee('Jangan kirim unit ke depo')
            ->assertSee('Faktur salah')
            ->assertDontSee('Cantumkan nomor retur');
        $payload['category'] = 'DAP';
        $payload['sold_at'] = today()->toDateString();
        $payload['sale'] = UploadedFile::fake()->create('sale.png', 50, 'image/png');
        unset($payload['unboxing']);
        $this->post(route('returns.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('dealer_returns', ['category' => 'DAP', 'active_imei' => $claim->imei]);
    }

    public function test_combined_size_limit_prevents_partial_uploads(): void
    {
        $payload = $this->payload();
        $payload['issue'] = UploadedFile::fake()->create('issue.mp4', 99 * 1024, 'video/mp4');
        $this->post(route('returns.store'), $payload)->assertSessionHasErrors('evidence');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_admin_can_open_the_common_form_and_only_see_own_depo(): void
    {
        $claim = DealerReturn::factory()->create();
        $other = DealerReturn::factory()->create();
        $this->actingAs($this->admin($claim->depo_id));
        Livewire::test(ManageDealerReturns::class)->assertCanSeeTableRecords([$claim])->assertCanNotSeeTableRecords([$other])
            ->assertActionHasUrl('openForm', route('returns.create'))
            ->assertDontSee('Buat tautan dealer');
    }

    public function test_dealer_can_track_returns_using_whatsapp_number_and_otp(): void
    {
        Queue::fake();

        $this->get('/retur/cek')->assertOk()->assertSee('Masuk dengan WhatsApp');

        // Nomor WA yang belum pernah mengajukan retur ditolak tanpa membuat OTP
        $this->post(route('returns.track.otp'), ['phone' => '081200000000'])
            ->assertRedirectToRoute('returns.track')
            ->assertSessionHasErrors('phone');
        $this->assertDatabaseEmpty('whatsapp_otps');

        $payload = $this->payload();
        $payload['phone'] = '+6281234567890';
        $this->post(route('returns.store'), $payload)->assertSessionHasNoErrors();

        $claim = DealerReturn::sole();
        $this->assertSame('6281234567890', $claim->phone);
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, fn (SendDealerReturnWhatsAppJob $job): bool => $job->dealerReturnId === $claim->id
            && $job->event === SendDealerReturnWhatsAppJob::EVENT_SUBMITTED);

        // Pengajuan milik dealer lain dengan nomor berbeda tidak boleh muncul
        $otherClaim = DealerReturn::factory()->create([
            'dealer' => 'Toko Sebelah',
            'phone' => '628999999999',
            'product' => 'POCO X7',
        ]);

        // Dealer masuk pakai format lokal 08... tetap cocok dengan nomor tersimpan 628...
        $this->post(route('returns.track.otp'), ['phone' => '081234567890'])
            ->assertRedirectToRoute('returns.track')
            ->assertSessionHasNoErrors();

        $otp = WhatsappOtp::query()
            ->where('whatsapp_number', '6281234567890')
            ->where('purpose', WhatsappOtp::PURPOSE_DEALER_RETURN)
            ->firstOrFail();
        $this->assertNull($otp->user_id);

        $otp->forceFill([
            'otp_hash' => Hash::make('654321'),
            'expires_at' => now()->addMinutes(5),
        ])->save();

        // OTP salah ditolak
        $this->post(route('returns.track.verify'), ['otp' => '111111'])
            ->assertRedirectToRoute('returns.track')
            ->assertSessionHasErrors('otp');

        // OTP benar menampilkan seluruh pengajuan milik nomor WA tersebut saja
        $this->post(route('returns.track.verify'), ['otp' => '654321'])
            ->assertRedirectToRoute('returns.track')
            ->assertSessionHasNoErrors();

        $this->get('/retur/cek')->assertOk()
            ->assertSee($claim->number())
            ->assertSee('Redmi Note 14')
            ->assertDontSee($otherClaim->number())
            ->assertDontSee('POCO X7');

        // Ganti nomor keluar dari sesi tracking
        $this->post(route('returns.track.logout'))->assertRedirectToRoute('returns.track');
        $this->get('/retur/cek')->assertOk()->assertSee('Masuk dengan WhatsApp')->assertDontSee($claim->number());
    }

    public function test_approval_only_authorizes_shipping_for_physical_inspection(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake(['https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202)]);
        $this->post(route('returns.store'), $this->payload())->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $this->actingAs($this->admin());
        Livewire::test(ManageDealerReturns::class)
            ->assertActionHidden(TestAction::make('detail')->table($claim))
            ->callAction(TestAction::make('review')->table($claim), data: ['status' => 'approved', 'note' => 'Kirim ke gudang Cirebon.'])
            ->assertActionMounted(TestAction::make('review')->table($claim))
            ->callMountedAction(['confirmed' => true])
            ->assertHasNoActionErrors();

        $this->assertSame(['pending', 'approved'], array_column($claim->refresh()->history, 'status'));
        $this->assertSame(auth()->id(), last($claim->history)['user_id']);
        $this->assertFalse(auth()->user()->can('update', $claim));
        Livewire::test(ManageDealerReturns::class)
            ->assertActionVisible(TestAction::make('receive')->table($claim))
            ->assertActionHidden(TestAction::make('detail')->table($claim))
            ->assertActionHidden(TestAction::make('review')->table($claim))
            ->assertActionHidden(TestAction::make('inspect')->table($claim))
            ->assertSee('Disetujui untuk dikirim');
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee(['Disetujui untuk dikirim', 'Kirim ke gudang Cirebon.'])
            ->assertSee(DealerReturn::APPROVAL_NOTICE)->assertDontSee('Simpan resi');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains($request['message']['text'], 'Disetujui untuk dikirim')
            && str_contains($request['message']['text'], 'Silakan kirim unit')
            && str_contains($request['message']['text'], DealerReturn::APPROVAL_NOTICE)
            && str_contains($request['message']['text'], 'Kirim ke gudang Cirebon.')
            && str_contains($request['message']['text'], $claim->number())
            && ! str_contains(strtolower($request['message']['text']), 'resi'));
    }

    public static function freshResults(): array
    {
        return [
            'balik nota' => ['invoice_adjustment', 'Balik Nota', 'pengurang tagihan', 'Potong tagihan untuk faktur INV-123.'],
            'nota kredit' => ['credit', 'Nota Kredit', 'saldo kredit', 'Kredit dapat digunakan pada pemesanan bulan depan.'],
            'tukar barang' => ['exchange', 'Tukar Barang', 'barang lain', 'Tukar ke tipe A36 warna hitam.'],
            'kembali ke dealer' => ['unchanged', 'Kembalikan ke Dealer', 'tanpa penggantian', 'Segel dus sudah terbuka.'],
        ];
    }

    #[DataProvider('freshResults')]
    public function test_fresh_inspection_sends_the_confirmed_result_and_note_to_the_dealer(string $resolution, string $label, string $message, string $note): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake(['https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202)]);
        $claim = DealerReturn::factory()->create(['category' => 'FRESH', 'status' => 'awaiting_inspection']);
        $this->actingAs($this->admin());
        $inspect = TestAction::make('inspect')->table($claim);
        $data = ['resolution' => $resolution, 'reason' => $note];
        $returned = $resolution === 'unchanged';
        if ($returned) {
            $data['photo'] = UploadedFile::fake()->image('segel.jpg');
        }

        $page = Livewire::test(ManageDealerReturns::class)
            ->mountAction($inspect)
            ->assertMountedActionModalSee(['Balik Nota', 'Nota Kredit', 'Tukar Barang', 'Kembalikan ke Dealer'])
            ->assertMountedActionModalDontSee('Ganti unit baru')
            ->setActionData($data)->callMountedAction()->assertHasNoErrors()
            ->assertMountedActionModalSee($returned ? 'Ya, kembalikan unit' : 'Ya, pilih '.$label);
        Http::assertNothingSent();
        $this->assertSame('awaiting_inspection', $claim->refresh()->status);
        $page->callMountedAction(['confirmed' => true])->assertHasNoErrors()->assertSet('mountedActions', []);
        $this->assertSame('completed', $claim->refresh()->status);
        $this->assertSame($resolution, $claim->resolution);
        $this->assertSame($note, $claim->inspectionReason());
        $this->assertSame($returned, isset($claim->evidence['inspection']));
        $eligibility = $returned ? 'ineligible' : 'eligible';
        $this->assertSame($eligibility, $claim->eligibility());
        Livewire::test(ManageDealerReturns::class)->filterTable('eligibility', $eligibility)
            ->assertCanSeeTableRecords([$claim])->assertActionHidden($inspect);
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($claim, $label, $message, $note, $returned): bool {
            $text = $request['message']['text'];

            return $request['recipient']['value'] === $claim->phone
                && str_contains($text, $claim->number())
                && str_contains($text, 'Retur Fresh')
                && str_contains($text, $label)
                && str_contains($text, $message)
                && substr_count($text, $note) === 1
                && str_contains($text, 'Foto hasil pemeriksaan') === $returned
                && str_contains($text, route('returns.status', $claim->token))
                && ! str_contains($text, 'diganti dengan unit baru');
        });
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee(['Selesai', $message, $note])->assertDontSee('Diganti dengan unit baru');
    }

    public function test_fresh_inspection_requires_notes_and_return_photo_and_limits_results_by_category(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $admin = $this->admin();
        $this->actingAs($admin);
        $claim = DealerReturn::factory()->create(['category' => 'FRESH', 'status' => 'awaiting_inspection']);
        $inspect = TestAction::make('inspect')->table($claim);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($inspect, data: ['resolution' => 'credit', 'reason' => '   '])
            ->assertHasActionErrors(['reason' => 'required']);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($inspect, data: ['resolution' => 'unchanged', 'reason' => 'Segel rusak.'])
            ->assertHasActionErrors(['photo' => 'required']);
        $other = DealerReturn::factory()->create(['category' => 'DOA', 'status' => 'awaiting_inspection']);
        Livewire::test(ManageDealerReturns::class)->mountAction(TestAction::make('inspect')->table($other))
            ->assertMountedActionModalSee('Ganti unit baru')->assertMountedActionModalDontSee(['Balik Nota', 'Nota Kredit', 'Tukar Barang']);

        $service = app(DealerReturnService::class);
        foreach (['invoice_adjustment', 'credit', 'exchange'] as $choice) {
            try {
                $service->inspect($claim, $admin, $choice);
                $this->fail('Keterangan wajib untuk '.$choice);
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('reason', $exception->errors());
            }
            try {
                $service->inspect($other, $admin, $choice, 'Tes');
                $this->fail('Opsi FRESH tidak boleh digunakan untuk DOA.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('resolution', $exception->errors());
            }
        }
        $this->assertSame('awaiting_inspection', $claim->refresh()->status);
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
        $this->expectException(ValidationException::class);
        $service->inspect($claim, $admin, 'replacement', 'Tes');
    }

    public function test_fresh_approval_explains_inspection_without_promising_a_replacement(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake(['https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202)]);
        $claim = DealerReturn::factory()->create(['category' => 'FRESH']);
        app(DealerReturnService::class)->review($claim, 'approved', 'Kirim ke depo Bandung.', $this->admin());
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee('kondisi unit, dus, dan segel')->assertDontSee('Keputusan penggantian unit');
        Http::assertSent(fn ($request): bool => str_contains($request['message']['text'], 'kondisi unit, dus, dan segel')
            && ! str_contains($request['message']['text'], 'Keputusan penggantian unit'));
    }

    public function test_physical_inspection_returns_the_original_unit_with_a_private_photo_and_completes(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake(['https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202)]);
        $claim = DealerReturn::factory()->create(['status' => 'approved', 'evidence' => ['front' => 'front.jpg']]);
        $admin = $this->admin($claim->depo_id);
        $this->actingAs($admin);
        $receive = TestAction::make('receive')->table($claim);
        $inspect = TestAction::make('inspect')->table($claim);
        Livewire::test(ManageDealerReturns::class)
            ->mountAction($receive)->assertMountedActionModalSee('Ya, barang sudah diterima')
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('awaiting_inspection', $claim->refresh()->status);
        $this->assertSame($claim->imei, $claim->active_imei);
        $proof = route('returns.inspection-photo', $claim->token);
        $this->get($proof)->assertNotFound();
        Http::assertSent(fn ($request): bool => str_contains($request['message']['text'], 'Menunggu pemeriksaan'));
        $reason = 'Ada bekas benturan pada bodi yang tidak terlihat di video.';
        $page = Livewire::test(ManageDealerReturns::class)
            ->filterTable('status', 'awaiting_inspection')->assertCanSeeTableRecords([$claim])
            ->assertActionHidden($receive)
            ->callAction($inspect, data: [
                'resolution' => 'unchanged', 'reason' => $reason, 'photo' => UploadedFile::fake()->image('benturan.jpg'),
            ])->assertHasNoErrors()->assertActionMounted($inspect)
            ->assertMountedActionModalSee(['Ya, kembalikan unit', 'Kembali ke formulir']);
        $this->assertSame('awaiting_inspection', $claim->refresh()->status);
        $this->assertNull($claim->resolution);
        Http::assertSentCount(1);
        $page->callMountedAction(['confirmed' => true])->assertHasNoErrors()->assertSet('mountedActions', []);
        $this->assertSame('completed', $claim->refresh()->status);
        $this->assertSame('unchanged', $claim->resolution);
        $this->assertSame('front.jpg', $claim->evidence['front']);
        Storage::disk('local')->assertExists($claim->evidence['inspection']);
        $this->assertSame($reason, $claim->inspectionReason());
        $this->assertNull($claim->active_imei);
        $this->assertSame(['awaiting_inspection', 'completed'], array_column($claim->history, 'status'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains($request['message']['text'], 'Selesai')
            && str_contains($request['message']['text'], 'tanpa penggantian')
            && str_contains($request['message']['text'], $reason)
            && str_contains($request['message']['text'], route('returns.status', $claim->token)));
        Livewire::test(ManageDealerReturns::class)->filterTable('status', 'completed')
            ->assertCanSeeTableRecords([$claim])->assertActionHidden($inspect)
            ->mountAction(TestAction::make('detail')->table($claim))->assertMountedActionModalSee(['Foto hasil pemeriksaan', $reason]);
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertOk()->assertSee(['Selesai', $reason, $proof]);
        $this->get($proof)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get(route('returns.evidence', [$claim, 'inspection']))->assertForbidden();
        $this->get(route('returns.inspection-photo', DealerReturn::factory()->create()->token))->assertNotFound();
    }

    public function test_physical_inspection_can_replace_the_unit_without_extra_fields(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create(['status' => 'awaiting_inspection']);
        $this->actingAs($this->admin());
        $inspect = TestAction::make('inspect')->table($claim);
        $page = Livewire::test(ManageDealerReturns::class)
            ->callAction($inspect, data: ['resolution' => 'replacement'])
            ->assertMountedActionModalSee('Ya, ganti unit')
            ->call('cancelDecisionConfirmation');
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
        $page->callMountedAction(['confirmed' => true])->assertActionMounted($inspect)
            ->callMountedAction(['confirmed' => true])->assertHasNoActionErrors();
        $this->assertSame('replacement', $claim->refresh()->resolution);
        $this->assertSame('completed', $claim->status);
        $this->assertNull($claim->active_imei);
        $this->get(route('returns.status', $claim->token))->assertSee('Diganti dengan unit baru')->assertDontSee('Alasan pengembalian');
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, 1);
    }

    public function test_physical_inspection_requires_reason_and_photo_when_returning_without_replacement(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create(['status' => 'awaiting_inspection']);
        $this->actingAs($this->admin());
        $inspect = TestAction::make('inspect')->table($claim);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($inspect, data: ['resolution' => 'unchanged', 'reason' => '   '])
            ->assertHasActionErrors(['reason' => 'required', 'photo' => 'required']);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($inspect, data: ['resolution' => 'unchanged', 'reason' => 'Bodi retak.', 'photo' => UploadedFile::fake()->create('nota.pdf', 10, 'application/pdf')])
            ->assertHasActionErrors();
        $this->assertSame('awaiting_inspection', $claim->refresh()->status);
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
        $this->expectException(ValidationException::class);
        app(DealerReturnService::class)->inspect($claim, auth()->user(), 'unchanged', 'Bodi retak.');
    }

    public function test_physical_inspection_blocks_skipping_steps_cross_depo_and_duplicate_results(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create(['status' => 'approved']);
        $admin = $this->admin($claim->depo_id);
        $other = $this->admin(Depo::factory()->create()->id);
        $service = app(DealerReturnService::class);
        $this->assertFalse($other->can('receive', $claim));
        $this->assertFalse($admin->can('inspect', $claim));
        $service->receive($claim, $admin);
        $this->assertFalse($other->can('inspect', $claim->fresh()));
        $service->inspect($claim, $admin, 'replacement');
        $this->assertSame('completed', $claim->fresh()->status);
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, 2);
        $this->expectException(AuthorizationException::class);
        $service->inspect($claim, $admin, 'replacement');
    }

    public function test_result_filter_matches_multiple_results_and_combines_with_category_and_eligibility(): void
    {
        $this->actingAs($this->admin());
        $claims = [];
        foreach (['invoice_adjustment', 'credit', 'exchange', 'replacement', 'unchanged'] as $resolution) {
            $claims[$resolution] = DealerReturn::factory()->create([
                'category' => $resolution === 'replacement' ? 'DOA' : 'FRESH',
                'status' => 'completed', 'resolution' => $resolution,
            ]);
        }
        $pending = DealerReturn::factory()->create();
        Livewire::test(ManageDealerReturns::class)
            ->filterTable('resolution', ['exchange', 'replacement', 'unchanged'])
            ->assertCanSeeTableRecords([$claims['exchange'], $claims['replacement'], $claims['unchanged']])
            ->assertCanNotSeeTableRecords([$claims['credit'], $claims['invoice_adjustment'], $pending])
            ->filterTable('category', 'FRESH')
            ->filterTable('eligibility', 'eligible')
            ->assertCanSeeTableRecords([$claims['exchange']])
            ->assertCanNotSeeTableRecords([$claims['replacement'], $claims['unchanged'], $claims['credit']]);
    }

    public function test_return_export_includes_all_matching_pages_in_table_order_and_only_the_current_depo(): void
    {
        $depo = Depo::factory()->create();
        $this->actingAs($this->admin($depo->id));
        $data = [
            'depo_id' => $depo->id, 'depo_name' => $depo->label(), 'dealer' => 'Toko Cempaka',
            'category' => 'FRESH', 'status' => 'completed', 'resolution' => 'invoice_adjustment',
        ];
        $first = DealerReturn::factory()->create([
            'imei' => '012345678901234', 'phone' => '081234567890', 'pic' => '=1+1',
            'history' => [['status' => 'completed', 'note' => 'Kurangi tagihan faktur terkait.']],
        ] + $data);
        DealerReturn::factory()->count(10)->create($data);
        $last = DealerReturn::factory()->create(['resolution' => 'credit'] + $data);
        DealerReturn::factory()->create(['resolution' => 'exchange'] + $data);
        DealerReturn::factory()->create(['dealer' => 'Toko Melati'] + $data);
        DealerReturn::factory()->create(['depo_id' => Depo::factory()->create()->id] + $data);

        $page = Livewire::test(ManageDealerReturns::class)
            ->filterTable('resolution', ['invoice_adjustment', 'credit'])
            ->searchTable('Cempaka')->sortTable('id', 'asc')
            ->callAction('export')
            ->assertFileDownloaded('Pengajuan Retur '.now()->format('Y-m-d H-i-s').'.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'retur');
        $reader = new Reader;
        try {
            file_put_contents($path, base64_decode($page->effects['download']['content'], true));
            $reader->open($path);
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
            }
        } finally {
            $reader->close();
            unlink($path);
        }

        $headers = array_shift($rows);
        $this->assertCount(12, $rows);
        $start = array_combine($headers, $rows[0]);
        $end = array_combine($headers, last($rows));
        $this->assertSame($first->number(), $start['No. retur']);
        $this->assertSame($last->number(), $end['No. retur']);
        $this->assertSame('=1+1', $start['Nama PIC']);
        $this->assertSame('081234567890', $start['WhatsApp']);
        $this->assertSame('012345678901234', $start['IMEI']);
        $this->assertSame('Selesai', $start['Riwayat']);
        $this->assertSame('Layak diretur', $start['Status']);
        $this->assertSame('Balik Nota', $start['Hasil retur']);
        $this->assertSame('Kurangi tagihan faktur terkait.', $start['Catatan admin']);
        $this->assertSame('Nota Kredit', $end['Hasil retur']);
    }

    public function test_return_export_requires_permission_to_view_return_details(): void
    {
        $viewer = $this->admin();
        $viewer->revokePermissionTo('View:DealerReturn');
        $this->actingAs($viewer);
        Livewire::test(ManageDealerReturns::class)->assertActionHidden('export');
    }

    public function test_admin_table_separates_process_history_from_return_eligibility(): void
    {
        $this->actingAs($this->admin());
        $pending = DealerReturn::factory()->create();
        $approved = DealerReturn::factory()->create(['status' => 'approved']);
        $inspection = DealerReturn::factory()->create(['status' => 'awaiting_inspection']);
        $service = DealerReturn::factory()->create(['status' => 'service']);
        $rejected = DealerReturn::factory()->create(['status' => 'rejected']);
        $replaced = DealerReturn::factory()->create(['status' => 'completed', 'resolution' => 'replacement']);
        $returned = DealerReturn::factory()->create(['status' => 'completed', 'resolution' => 'unchanged']);

        Livewire::test(ManageDealerReturns::class)
            ->assertSeeInOrder(['Riwayat', 'Status'])
            ->assertTableColumnFormattedStateSet('status', 'Menunggu keputusan', $pending)
            ->assertTableColumnFormattedStateSet('status', 'Menunggu pemeriksaan', $inspection)
            ->assertTableColumnFormattedStateSet('status', 'Diarahkan ke Service Center', $service)
            ->assertTableColumnFormattedStateSet('status', 'Ditolak', $rejected)
            ->assertTableColumnFormattedStateSet('status', 'Selesai', $returned)
            ->assertTableColumnStateSet('eligibility', null, $pending)
            ->assertTableColumnStateSet('eligibility', null, $approved)
            ->assertTableColumnStateSet('eligibility', null, $inspection)
            ->assertTableColumnStateSet('eligibility', null, $service)
            ->assertTableColumnFormattedStateSet('eligibility', 'Tidak layak diretur', $rejected)
            ->assertTableColumnFormattedStateSet('eligibility', 'Tidak layak diretur', $returned)
            ->assertTableColumnFormattedStateSet('eligibility', 'Layak diretur', $replaced)
            ->filterTable('eligibility', 'ineligible')
            ->assertCanSeeTableRecords([$rejected, $returned])
            ->assertCanNotSeeTableRecords([$pending, $approved, $inspection, $service, $replaced])
            ->filterTable('status', 'completed')
            ->assertCanSeeTableRecords([$returned])
            ->assertCanNotSeeTableRecords([$rejected, $replaced])
            ->filterTable('eligibility', 'eligible')
            ->assertCanSeeTableRecords([$replaced])
            ->assertCanNotSeeTableRecords([$returned]);
    }

    public function test_old_inspection_results_keep_their_final_decision_without_further_actions(): void
    {
        $replaced = DealerReturn::factory()->create(['status' => 'resolved', 'resolution' => 'replacement']);
        $returned = DealerReturn::factory()->create(['status' => 'resolved', 'resolution' => 'unchanged']);
        $this->actingAs($this->admin());

        Livewire::test(ManageDealerReturns::class)
            ->filterTable('eligibility', 'eligible')
            ->assertCanSeeTableRecords([$replaced])
            ->assertCanNotSeeTableRecords([$returned])
            ->assertActionHidden(TestAction::make('review')->table($replaced))
            ->assertDontSee(['Terima barang', 'Isi hasil pemeriksaan'])
            ->mountAction(TestAction::make('detail')->table($replaced))
            ->assertMountedActionModalSee(['Hasil retur tersedia', 'Diganti dengan unit baru']);

        Livewire::test(ManageDealerReturns::class)
            ->filterTable('eligibility', 'ineligible')
            ->assertCanSeeTableRecords([$returned])
            ->assertCanNotSeeTableRecords([$replaced])
            ->assertActionHidden(TestAction::make('review')->table($returned))
            ->mountAction(TestAction::make('detail')->table($returned))
            ->assertMountedActionModalSee(['Hasil retur tersedia', 'Dikembalikan tanpa penggantian']);
    }

    public function test_dealer_only_sees_shipping_instructions_and_cannot_submit_tracking(): void
    {
        $claim = DealerReturn::factory()->create(['status' => 'approved']);
        $url = route('returns.status', $claim->token);
        $this->withSession(['dealer_return_phone' => $claim->phone])->get(route('returns.track'))
            ->assertOk()->assertSee(['Disetujui untuk dikirim', 'Lihat detail'])->assertDontSee('Isi resi');
        $this->get($url)->assertOk()->assertSee(['Petunjuk pengiriman', $claim->number()])
            ->assertDontSee(['Konfirmasi pengiriman', 'tracking_number', 'Simpan resi']);
        $this->post($url.'/kirim', ['carrier' => 'JNE', 'tracking_number' => 'AWB-001'])->assertNotFound();
        $this->assertSame('approved', $claim->refresh()->status);
        $this->assertNull($claim->inbound_tracking_number);
    }

    public function test_admin_filters_old_records_by_history_without_reopening_them(): void
    {
        $pending = DealerReturn::factory()->create();
        $legacy = DealerReturn::factory()->create(['status' => 'received', 'inbound_tracking_number' => 'AWB-002']);
        $rejected = DealerReturn::factory()->create(['status' => 'rejected']);
        $this->actingAs($this->admin());

        Livewire::test(ManageDealerReturns::class)
            ->filterTable('status', 'received')
            ->assertCanSeeTableRecords([$legacy])
            ->assertCanNotSeeTableRecords([$pending, $rejected])
            ->assertActionHidden(TestAction::make('review')->table($legacy))
            ->mountAction(TestAction::make('detail')->table($legacy))
            ->assertMountedActionModalSee(['AWB-002'])
            ->assertMountedActionModalDontSee('Simpan keputusan');
        Livewire::test(ManageDealerReturns::class)
            ->filterTable('status', 'rejected')
            ->assertCanSeeTableRecords([$rejected])
            ->assertCanNotSeeTableRecords([$pending, $legacy])
            ->assertActionHidden(TestAction::make('review')->table($rejected));
        $notifications = $this->mock(WhatsAppNotificationService::class);
        $notifications->shouldNotReceive('sendDealerReturnReviewed');
        $delayed = new SendDealerReturnWhatsAppJob($legacy->id, SendDealerReturnWhatsAppJob::EVENT_REVIEWED, null, 'shipped');
        $delayed->handle($notifications);
    }

    public function test_staff_without_update_permission_can_only_view_the_return(): void
    {
        $claim = DealerReturn::factory()->create();
        $viewer = $this->admin($claim->depo_id);
        $viewer->revokePermissionTo('Update:DealerReturn');
        $this->actingAs($viewer);
        Livewire::test(ManageDealerReturns::class)
            ->assertActionVisible(TestAction::make('detail')->table($claim))
            ->assertActionHidden(TestAction::make('review')->table($claim));
    }

    public function test_review_refuses_operational_steps(): void
    {
        $claim = DealerReturn::factory()->create();
        $this->expectException(ValidationException::class);
        app(DealerReturnService::class)->review($claim, 'received', 'Unit diterima.', $this->admin());
    }

    public function test_other_depo_cannot_review_a_return(): void
    {
        $claim = DealerReturn::factory()->create();
        $other = $this->admin(Depo::factory()->create()->id);
        $this->expectException(AuthorizationException::class);
        app(DealerReturnService::class)->review($claim, 'approved', 'Kirim ke depo.', $other);
    }

    public function test_a_second_reviewer_cannot_overwrite_a_decision_with_a_stale_record(): void
    {
        $claim = DealerReturn::factory()->create();
        $service = app(DealerReturnService::class);
        $service->review($claim, 'approved', 'Kirim ke depo.', $this->admin());
        $this->expectException(AuthorizationException::class);
        $service->review($claim, 'rejected', 'Faktur salah', $this->admin());
    }

    public function test_whatsapp_notifications_are_sent_on_submit_and_admin_review(): void
    {
        config([
            'services.whatsapp_gateway.url' => 'https://wag.test',
            'services.whatsapp_gateway.token' => 'secret-token',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202)]);

        $this->post(route('returns.store'), $this->payload())->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();

        Http::assertSent(function ($request) use ($claim): bool {
            $text = $request['message']['text'];

            return $request['recipient']['value'] === '6281234567890'
                && str_contains($text, $claim->number())
                && str_contains($text, route('returns.status', $claim->token))
                && str_contains($text, route('returns.track'));
        });

        $this->actingAs($this->admin());
        Livewire::test(ManageDealerReturns::class)
            ->callAction(TestAction::make('review')->table($claim), data: ['status' => 'rejected', 'note' => 'Layar retak bekas jatuh'])
            ->assertActionMounted(TestAction::make('review')->table($claim))
            ->callMountedAction(['confirmed' => true])
            ->assertHasNoActionErrors();

        Http::assertSentCount(2);
        Http::assertSent(function ($request) use ($claim): bool {
            $text = $request['message']['text'];

            return $request['recipient']['value'] === '6281234567890'
                && str_contains($text, $claim->number())
                && str_contains($text, 'Ditolak')
                && str_contains($text, 'Jangan kirim unit ke depo')
                && str_contains($text, 'Layar retak bekas jatuh')
                && str_contains($text, route('returns.status', $claim->token));
        });
    }
}
