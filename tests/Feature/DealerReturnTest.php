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
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

use function Illuminate\Support\defer;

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
        $data = ['dealer' => 'Jaya', 'pic' => 'Ayu', 'phone' => '081234567890', 'declaration' => '1', 'invoice' => 'INV-1', 'purchased_at' => today()->subDays(45)->toDateString(),
            'brand' => 'Xiaomi', 'product' => 'Redmi Note 14', 'imei' => '012345678901234', 'category' => 'DOA', 'complaint' => 'Tidak menyala'];
        foreach (['receipt', 'label', 'front', 'back', 'accessories'] as $key) {
            $data[$key] = UploadedFile::fake()->create($key.'.jpg', 10, 'image/jpeg');
        }
        foreach (['issue', 'unboxing'] as $key) {
            $data[$key] = UploadedFile::fake()->create($key.'.mp4', 120, 'video/mp4');
        }

        return $data;
    }

    /** @return array{imei_match: string, findings: string} */
    private function inspectionData(): array
    {
        return [
            'imei_match' => 'yes', 'findings' => 'Layar unit bergaris saat dinyalakan.',
        ];
    }

    private function approveShipment(DealerReturn $claim): void
    {
        $this->post(route('returns.confirm', $claim->token), [
            'decision' => 'approve',
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('returns.status', $claim->token);
        $this->assertSame('approved', $claim->refresh()->status);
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

        $expectedStatuses = array_values(array_diff(array_keys(DealerReturn::STATUSES), ['awaiting_handover', DealerReturn::AWAITING_DEALER, 'cancelled']));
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
        $expectedCount = count(array_diff(array_keys(DealerReturn::STATUSES), ['awaiting_handover', DealerReturn::AWAITING_DEALER, 'cancelled']));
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
        $this->get('/retur')->assertOk()->assertSee('Nama Dealer')
            ->assertSee(['Detail Kerusakan', 'Salinan invoice', 'Foto kerusakan', 'Video kerusakan', 'Foto label IMEI'])
            ->assertDontSee(['Kategori retur', 'Dead on Arrival', 'Dead at Purchase', 'Video unboxing', 'Nota konsumen'])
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
        $this->get(route('returns.status', $claim->token))->assertSee(['Unduh PDF', 'Konfirmasi pengiriman']);
        $this->approveShipment($claim);
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee('Silakan kirim unit ke alamat retur yang diberikan admin.')->assertSee('Ajukan retur baru');
        $this->post($url, $this->payload())->assertSessionHasErrors('imei');
        $this->assertDatabaseCount('dealer_returns', 1);
    }

    public function test_staff_can_review_the_dealer_answers_without_exposing_them_on_the_status_page(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $this->get(route('returns.create'))->assertSeeInOrder([
            'Formulir Retur Handphone Dealer', 'Data Dealer', 'Data Barang', 'Jenis Kerusakan',
            'Detail Kerusakan', 'Kondisi dan Kelengkapan Unit', 'Penyelesaian yang Diajukan', 'Pernyataan Dealer',
        ]);
        $answers = [
            'reported_dealer_code' => 'DLR-123', 'address' => 'Jl. Melati <Barat>', 'city' => 'Cirebon', 'sales_name' => 'Adit',
            'color' => 'Biru', 'memory' => '8/256 GB', 'serial_number' => 'SN-7788', 'imei_2' => '012345678901235',
            'activated_at' => today()->subDay()->toDateString(), 'damage_discovered_at' => today()->toDateString(),
            'damage_types' => ['Software (hang, restart, bootloop)', 'Lainnya'], 'other_damage' => 'Cepat panas',
            'unit_status' => 'Sudah dibuka, belum terjual', 'physical_condition' => ['Lecet', 'Penyok'],
            'included_items' => ['Unit', 'Dus'], 'serviced' => 'Pernah', 'service_location' => 'Servis Jaya',
            'account_checks' => ['Kunci layar sudah dihapus'], 'requested_resolution' => 'Pengembalian dana',
        ];

        $payload = $this->payload();
        unset($payload['category']);
        $response = $this->post(route('returns.store'), $payload + $answers + ['resolution' => 'refund', 'extra_unknown' => 'ignored']);

        $response->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $response->assertRedirectToRoute('returns.status', $claim->token);
        $this->assertNull($claim->dealer_code);
        $this->assertNull($claim->resolution);
        $this->assertArrayNotHasKey('extra_unknown', $claim->additional_data);
        foreach ($answers as $key => $value) {
            $this->assertSame($value, $claim->additional_data[$key]);
        }
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class);
        $this->get(route('returns.status', $claim->token))
            ->assertSee(['Biru · 8/256 GB', '•••• 1235', 'Cepat panas', 'Penyelesaian yang diajukan', 'Pengembalian dana'])
            ->assertDontSee(['SN-7788', '012345678901235', 'Jl. Melati', 'Kategori retur', 'Hasil retur']);
        $this->withSession(['dealer_return_phone' => $claim->phone])->get(route('returns.track'))
            ->assertOk()->assertSee([$claim->number(), 'Menunggu verifikasi', 'Cepat panas', 'Pengembalian dana'])
            ->assertDontSee(['Kategori retur', 'Hasil retur', '012345678901235']);
        $this->post(route('returns.track.logout'));
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee(['Menunggu verifikasi', 'Verifikasi WhatsApp'])
            ->assertDontSee(['Cepat panas', 'Pengembalian dana', 'Biru', '•••• 1235', 'Cetak formulir']);
        $this->actingAs($this->admin());
        Livewire::test(ManageDealerReturns::class)
            ->assertSee(['DLR-123 · Cirebon', 'Usulan · Pengembalian dana', 'Belum dinilai'])
            ->assertDontSee('Kategori lama')
            ->assertTableColumnStateSet('complaint', 'Software (hang, restart, bootloop), Cepat panas', $claim)
            ->searchTable('SN-7788')->assertCanSeeTableRecords([$claim])
            ->searchTable('012345678901235')->assertCanSeeTableRecords([$claim])
            ->searchTable('DLR-123')->assertCanSeeTableRecords([$claim])
            ->searchTable('Cepat panas')->assertCanSeeTableRecords([$claim])
            ->mountAction(TestAction::make('review')->table($claim))
            ->assertMountedActionModalSee(['Cetak formulir', 'Unduh Word', 'SN-7788', '012345678901235'])
            ->assertMountedActionModalSee(['DLR-123', 'Jl. Melati <Barat>', 'Lecet, Penyok', 'Servis Jaya', 'Pengembalian dana', 'Kami menyatakan data di atas benar.']);
    }

    public function test_only_the_dealer_can_confirm_once_after_warehouse_approval(): void
    {
        Queue::fake();
        $payload = $this->payload();
        unset($payload['category']);
        $this->post(route('returns.store'), $payload + ['signed_form' => UploadedFile::fake()->image('skip.jpg')])
            ->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $this->assertArrayNotHasKey('signed_form', $claim->evidence);
        $this->assertSame('pending', $claim->status);
        $this->get(route('returns.track'))->assertSee('Menunggu verifikasi')->assertDontSee(['Konfirmasi pengiriman', 'Unduh PDF']);
        foreach (['returns.pdf', 'returns.word', 'returns.print'] as $route) {
            $this->get(route($route, $claim->token))->assertForbidden();
        }
        $this->post(route('returns.confirm', $claim->token))->assertForbidden();
        $admin = $this->admin();
        $this->actingAs($admin);
        Livewire::test(ManageDealerReturns::class)->assertCanSeeTableRecords([$claim]);
        app(DealerReturnService::class)->review($claim, 'approved', 'Kirim ke depo Cirebon.', $admin);
        $claim->refresh();
        auth()->logout();
        $this->get(route('returns.track'))->assertOk()
            ->assertSee([$claim->number(), 'Konfirmasi pengiriman', route('returns.pdf', $claim->token)]);
        $files = Storage::disk('local')->allFiles();
        $decisionUrl = route('returns.confirm', $claim->token);
        $approval = ['decision' => 'approve'];
        $this->post($decisionUrl)->assertSessionHasErrors('decision');
        $this->post($decisionUrl, ['decision' => 'completed'])->assertSessionHasErrors('decision');
        $this->post($decisionUrl, ['signed_form' => UploadedFile::fake()->image('old.jpg'), 'confirmed' => 1])
            ->assertSessionHasErrors('decision');
        $this->post(route('returns.track.logout'));
        $this->get(route('returns.track'))->assertDontSee($claim->number());
        $this->post($decisionUrl, $approval)->assertForbidden();
        $this->withSession(['dealer_return_phone' => '628111111111'])->post($decisionUrl, $approval)->assertForbidden();
        $this->get(route('returns.status', $claim->token))->assertDontSee([$decisionUrl, route('returns.pdf', $claim->token)]);
        $this->actingAs($admin);
        $this->get(route('returns.pdf', $claim->token))->assertOk();
        $this->get(route('returns.evidence', [$claim, 'receipt']))->assertOk();
        $this->post($decisionUrl, $approval)->assertForbidden();
        $this->assertFalse($admin->can('update', $claim));
        Livewire::test(ManageDealerReturns::class)->assertCanSeeTableRecords([$claim])
            ->assertActionHidden(TestAction::make('receive')->table($claim));
        $this->assertSame(DealerReturn::AWAITING_DEALER, $claim->refresh()->status);
        $this->assertSame($files, Storage::disk('local')->allFiles());
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, 2);

        auth()->logout();
        $this->withSession(['dealer_return_phone' => $claim->phone])->post($decisionUrl, $approval)
            ->assertSessionHasNoErrors()->assertRedirectToRoute('returns.status', $claim->token);
        $this->get(route('returns.status', $claim->token))->assertSee('Siap dikirim')->assertDontSee('Konfirmasi pengiriman');
        $this->post($decisionUrl, ['decision' => 'decline'])->assertForbidden();
        $this->assertSame(['pending', DealerReturn::AWAITING_DEALER, 'approved'], array_column($claim->refresh()->history, 'status'));
        $this->assertSame($claim->dealer, last($claim->history)['by']);
        $this->assertSame($files, Storage::disk('local')->allFiles());
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, 3);
    }

    public function test_dealer_can_decline_once_and_release_the_imei_without_a_warehouse_rejection(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake(['https://wag.test/api/v1/messages' => Http::response(status: 200)]);
        $claim = DealerReturn::factory()->create();
        $admin = $this->admin();
        app(DealerReturnService::class)->review($claim, 'approved', 'Kirim ke depo.', $admin);
        $url = URL::temporarySignedRoute('returns.confirmation', now()->addDays(7), ['claim' => $claim->token]);
        $this->get($url)->assertOk()->assertSee(['Setuju', 'Tolak'])->assertDontSee('Unggah foto formulir');
        $this->assertSame(DealerReturn::AWAITING_DEALER, $claim->refresh()->status);
        $this->post($url, ['decision' => 'decline'])->assertRedirectToRoute('returns.status', $claim->token);
        $this->assertSame('cancelled', $claim->refresh()->status);
        $this->assertNull($claim->active_imei);
        $this->assertNull($claim->eligibility());
        $this->assertSame($claim->dealer, last($claim->history)['by']);
        $this->assertSame(now()->format('d/m/Y H:i'), last($claim->history)['at']);
        $this->get(route('returns.status', $claim->token))->assertSee(['Dibatalkan oleh dealer', 'Unit tidak perlu dikirim']);
        $this->post($url, ['decision' => 'approve'])->assertForbidden();
        $this->assertFalse($admin->can('receive', $claim));
        Http::assertSentCount(2);
        $message = Http::recorded()->last()[0]['message']['text'];
        $this->assertStringContainsString('Dibatalkan oleh dealer', $message);
        $this->assertStringNotContainsString('Kirim ke depo.', $message);
    }

    public function test_dealer_and_warehouse_complete_a_return_without_paperwork(): void
    {
        Queue::fake();
        $payload = $this->payload();
        unset($payload['category']);
        $this->post(route('returns.store'), $payload + ['sales_name' => 'Bayu Demo'])->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $status = route('returns.status', $claim->token);
        $this->get($status)->assertSee(['Menunggu verifikasi', 'Pengajuan retur Anda berhasil dikirim.']);
        $this->get(route('returns.track'))->assertSee('Menunggu verifikasi')->assertDontSee(['Unduh PDF', 'Konfirmasi pengiriman']);
        $this->actingAs($admin = $this->admin());
        Livewire::test(ManageDealerReturns::class)
            ->callAction(TestAction::make('review')->table($claim), data: ['status' => 'approved', 'note' => 'Sertakan dus unit.'])
            ->callMountedAction(['confirmed' => true])->assertHasNoActionErrors();
        auth()->logout();
        $this->get($status)->assertSee(['Menunggu konfirmasi dealer', 'Unduh PDF', 'Konfirmasi pengiriman']);
        $this->get(route('returns.pdf', $claim->token))->assertOk()->assertDownload($claim->number().'.pdf');
        $this->approveShipment($claim);
        $this->get($status)->assertSee(['Siap dikirim', 'Sertakan dus unit.']);
        $this->actingAs($admin);
        Livewire::test(ManageDealerReturns::class)
            ->callAction(TestAction::make('receive')->table($claim))->assertHasNoActionErrors();
        $this->get($status)->assertSee(['Barang diterima · Dalam pemeriksaan', 'sudah diterima di gudang dan sedang diperiksa']);
        Livewire::test(ManageDealerReturns::class)
            ->callAction(TestAction::make('inspect')->table($claim), data: ['resolution' => 'replacement'] + $this->inspectionData())
            ->callMountedAction(['confirmed' => true])->assertHasNoActionErrors();
        auth()->logout();
        $this->get($status)->assertSee(['Selesai', 'Diganti dengan unit baru']);
        $this->assertSame(['pending', DealerReturn::AWAITING_DEALER, 'approved', 'awaiting_inspection', 'completed'],
            array_column($claim->refresh()->history, 'status'));
        $this->assertArrayNotHasKey('signed_form', $claim->evidence);
        $this->assertArrayNotHasKey('final_form', $claim->evidence);
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, 5);
    }

    public function test_dealer_must_confirm_the_declaration_and_complete_conditional_answers(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $payload = $this->payload();
        unset($payload['declaration']);

        $response = $this->post(route('returns.store'), $payload + [
            'damage_types' => ['Lainnya'], 'serviced' => 'Pernah', 'imei_2' => $payload['imei'],
            'requested_resolution' => 'approved', 'included_items' => ['Palsu'],
            'damage_discovered_at' => today()->addDay()->toDateString(),
        ]);

        $response->assertSessionHasErrors([
            'declaration' => 'Setujui pernyataan dealer sebelum mengirim pengajuan.',
            'other_damage' => 'Kerusakan lainnya wajib diisi.',
            'service_location' => 'Tempat servis wajib diisi.',
            'imei_2' => 'IMEI 2 harus berbeda dari IMEI 1.',
            'requested_resolution' => 'Pilihan Penyelesaian yang diajukan tidak sesuai.',
            'included_items.0' => 'Pilihan Kelengkapan tidak sesuai.',
            'damage_discovered_at' => 'Tanggal Kerusakan Diketahui tidak boleh melebihi hari ini.',
        ]);
        $this->assertDatabaseEmpty('dealer_returns');
        Queue::assertNothingPushed();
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
            ->assertMountedActionModalSeeHtml(['<dialog', 'role="alertdialog"', 'showModal()', 'wire:click="callMountedAction({ confirmed: true })"'])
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
        $this->assertSame(DealerReturn::AWAITING_DEALER, $claim->refresh()->status);
        auth()->logout();
        $this->withSession(['dealer_return_phone' => $claim->phone]);
        $this->approveShipment($claim);
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee('Siap dikirim')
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
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, 1);
        $this->post(route('returns.track.logout'));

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
            ->assertSee('Menunggu verifikasi')->assertDontSee(['Konfirmasi pengiriman', route('returns.pdf', $claim->token)])
            ->assertDontSee($otherClaim->number())
            ->assertDontSee('POCO X7');
        app(DealerReturnService::class)->review($claim, 'approved', 'Kirim ke gudang.', $this->admin());
        $this->get('/retur/cek')->assertSee(['Konfirmasi pengiriman', route('returns.pdf', $claim->token)]);
        $this->approveShipment($claim);
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, fn (SendDealerReturnWhatsAppJob $job): bool => $job->dealerReturnId === $claim->id
            && $job->event === SendDealerReturnWhatsAppJob::EVENT_SUBMITTED);

        // Ganti nomor keluar dari sesi tracking
        $this->post(route('returns.track.logout'))->assertRedirectToRoute('returns.track');
        $this->get('/retur/cek')->assertOk()->assertSee('Masuk dengan WhatsApp')->assertDontSee($claim->number());
    }

    public function test_approval_only_authorizes_shipping_for_physical_inspection(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake([
            'https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202),
        ]);
        $this->post(route('returns.store'), $this->payload())->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $this->actingAs($this->admin());
        Livewire::test(ManageDealerReturns::class)
            ->assertActionVisible(TestAction::make('detail')->table($claim))
            ->callAction(TestAction::make('review')->table($claim), data: ['status' => 'approved', 'note' => 'Kirim ke gudang Cirebon.'])
            ->assertActionMounted(TestAction::make('review')->table($claim))
            ->callMountedAction(['confirmed' => true])
            ->assertHasNoActionErrors();

        $this->assertSame(['pending', DealerReturn::AWAITING_DEALER], array_column($claim->refresh()->history, 'status'));
        $this->assertSame(auth()->id(), last($claim->history)['user_id']);
        $this->assertFalse(auth()->user()->can('update', $claim));
        Livewire::test(ManageDealerReturns::class)
            ->assertActionHidden(TestAction::make('receive')->table($claim))
            ->assertActionVisible(TestAction::make('detail')->table($claim))
            ->assertActionHidden(TestAction::make('review')->table($claim))
            ->assertActionHidden(TestAction::make('inspect')->table($claim))
            ->assertSee('Menunggu konfirmasi dealer');
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee(['Menunggu konfirmasi dealer', 'Kirim ke gudang Cirebon.'])
            ->assertSeeInOrder(['Riwayat pengajuan', 'Menunggu konfirmasi dealer', 'Menunggu verifikasi'])
            ->assertSee(DealerReturn::APPROVAL_NOTICE)->assertDontSee('Simpan resi');
        Http::assertSentCount(2);
        $notification = Http::recorded()->last()[0];
        $this->assertSame('text', $notification['message']['type']);
        $this->assertSame($claim->phone, $notification['recipient']['value']);
        $message = $notification['message']['text'];
        $this->assertStringContainsString('Unit layak dikirim untuk pemeriksaan', $message);
        $this->assertStringNotContainsString('Silakan kirim unit', $message);
        $this->assertStringContainsString(DealerReturn::APPROVAL_NOTICE, $message);
        $this->assertStringContainsString('Kirim ke gudang Cirebon.', $message);
        $this->assertStringContainsString($claim->number(), $message);
        $this->assertStringContainsString('*Setuju*', $message);
        $this->assertStringContainsString('*Tolak*', $message);
        $this->assertStringNotContainsString('unggah', strtolower($message));
        $this->assertStringNotContainsString('cetak', strtolower($message));
        $this->assertStringNotContainsString(route('returns.pdf', $claim->token), $message);
        $confirmationUrl = URL::temporarySignedRoute('returns.confirmation', now()->addDays(7), ['claim' => $claim->token]);
        $this->assertStringContainsString($confirmationUrl, $message);
        $pdf = URL::temporarySignedRoute('returns.pdf', now()->addDays(7), ['claim' => $claim->token]);
        $this->post(route('returns.track.logout'));
        $this->get($pdf)->assertDownload($claim->number().'.pdf');
        $this->get($confirmationUrl)->assertOk()->assertSee(['Konfirmasi pengiriman', $confirmationUrl, 'Setuju', 'Tolak'])
            ->assertDontSee([$claim->imei, 'Unggah foto formulir', 'Cetak formulir']);
        $this->get($confirmationUrl.'x')->assertRedirectToRoute('returns.track');
        $this->get($pdf.'x')->assertRedirectToRoute('returns.track');
        $this->post($confirmationUrl.'x')->assertForbidden();
        $this->post($confirmationUrl)->assertSessionHasErrors('decision')->assertRedirect($confirmationUrl);
        $this->travel(8)->days();
        $this->get($pdf)->assertRedirectToRoute('returns.track');
        $this->get($confirmationUrl)->assertRedirectToRoute('returns.track');
        $this->post($confirmationUrl)->assertForbidden();
        $this->travelBack();
        $this->post($confirmationUrl, ['decision' => 'approve'])
            ->assertSessionHasNoErrors()->assertRedirectToRoute('returns.status', $claim->token);
        $this->get($confirmationUrl)->assertRedirectToRoute('returns.status', $claim->token);
        $this->post($confirmationUrl)->assertForbidden();
        Http::assertSentCount(3);
        $ready = Http::recorded()->last()[0]['message']['text'];
        $this->assertStringContainsString('Siap dikirim', $ready);
        $this->assertStringContainsString('Kirim ke gudang Cirebon.', $ready);
        $this->assertStringContainsString('Cantumkan nomor retur', $ready);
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
        Http::fake([
            'https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202),
        ]);
        $claim = DealerReturn::factory()->create(['category' => 'FRESH', 'status' => 'awaiting_inspection']);
        $this->actingAs($this->admin());
        $inspect = TestAction::make('inspect')->table($claim);
        $data = ['resolution' => $resolution, 'reason' => $note] + $this->inspectionData();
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
            $text = $request['message']['text'] ?? '';

            return $text !== '' && $request['recipient']['value'] === $claim->phone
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

    public function test_fresh_inspection_requires_notes_and_limits_results_by_category(): void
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
            ->callAction($inspect, data: ['resolution' => 'unchanged', 'reason' => 'Segel rusak.'] + $this->inspectionData())
            ->assertHasNoActionErrors()->assertMountedActionModalSee('Ya, kembalikan unit');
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
        Http::fake([
            'https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202),
        ]);
        $claim = DealerReturn::factory()->create(['category' => 'FRESH']);
        app(DealerReturnService::class)->review($claim, 'approved', 'Kirim ke depo Bandung.', $this->admin());
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee('kondisi unit, dus, dan segel')->assertDontSee('Keputusan penggantian unit');
        Http::assertSentCount(1);
        $text = Http::recorded()->last()[0]['message']['text'];
        $this->assertStringContainsString('kondisi unit, dus, dan segel', $text);
        $this->assertStringNotContainsString('Keputusan penggantian unit', $text);
    }

    public function test_approval_sends_one_confirmation_link_without_a_pdf(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test/api/v1/messages', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake([
            'https://wag.test/api/v1/messages' => Http::response(status: 201),
        ]);
        $claim = DealerReturn::factory()->create();

        app(DealerReturnService::class)->review($claim, 'approved', 'Kirim ke depo.', $this->admin());

        $this->assertSame(DealerReturn::AWAITING_DEALER, $claim->refresh()->status);
        Http::assertSentCount(1);
        $text = Http::recorded()->last()[0]['message']['text'];
        $this->assertStringNotContainsString('PDF', $text);
        $this->assertSame(1, substr_count($text, 'http'));
        $this->assertStringContainsString(route('returns.confirmation', $claim->token).'?', $text);
        $this->assertStringNotContainsString(route('returns.pdf', $claim->token), $text);
    }

    public function test_local_warehouse_receipt_notifies_the_dealer_once_without_a_database_worker(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');
        config([
            'queue.default' => 'database',
            'services.whatsapp_gateway.url' => 'https://wag.test',
            'services.whatsapp_gateway.token' => 'testing',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://wag.test/api/v1/messages' => Http::response(['ok' => true], 201)]);
        $claim = DealerReturn::factory()->create(['status' => 'approved']);
        $this->actingAs($this->admin($claim->depo_id));
        $action = TestAction::make('receive')->table($claim);
        $page = Livewire::test(ManageDealerReturns::class)->mountAction($action);
        Http::assertNothingSent();
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('awaiting_inspection', $claim->refresh()->status);
        $this->assertDatabaseEmpty('jobs');
        defer()->invoke();
        Livewire::test(ManageDealerReturns::class)->assertActionHidden($action);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['recipient']['value'] === $claim->phone
            && str_contains($request['message']['text'], $claim->number())
            && str_contains($request['message']['text'], $claim->unitName())
            && str_contains($request['message']['text'], 'sudah diterima di gudang dan sedang diperiksa')
            && str_contains($request['message']['text'], route('returns.status', $claim->token))
            && ! str_contains($request['message']['text'], 'Silakan kirim unit'));
    }

    public function test_physical_inspection_returns_the_original_unit_with_a_private_photo_and_completes(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake([
            'https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202),
        ]);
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
        Http::assertSent(fn ($request): bool => str_contains($request['message']['text'], 'Barang diterima · Dalam pemeriksaan'));
        $reason = 'Ada bekas benturan pada bodi yang tidak terlihat di video.';
        $page = Livewire::test(ManageDealerReturns::class)
            ->filterTable('status', 'awaiting_inspection')->assertCanSeeTableRecords([$claim])
            ->assertActionHidden($receive)
            ->callAction($inspect, data: [
                'resolution' => 'unchanged', 'reason' => $reason, 'photo' => UploadedFile::fake()->image('benturan.jpg'),
            ] + $this->inspectionData())->assertHasNoErrors()->assertActionMounted($inspect)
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
        Http::assertSent(fn ($request): bool => str_contains($request['message']['text'] ?? '', 'Selesai')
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

    public function test_physical_inspection_can_replace_the_unit_after_confirming_the_result(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create(['status' => 'awaiting_inspection']);
        $this->actingAs($this->admin());
        $inspect = TestAction::make('inspect')->table($claim);
        $page = Livewire::test(ManageDealerReturns::class)
            ->callAction($inspect, data: ['resolution' => 'replacement'] + $this->inspectionData())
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

    public function test_inspection_requires_imei_check_and_findings_before_notifying_the_dealer(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create(['status' => 'awaiting_inspection']);
        $this->actingAs($admin = $this->admin());
        $inspect = TestAction::make('inspect')->table($claim);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($inspect, data: ['resolution' => 'replacement'])
            ->assertHasActionErrors(['imei_match' => 'required', 'findings' => 'required']);

        foreach ([
            'findings' => '   ', 'imei_match' => 'unknown',
        ] as $field => $invalid) {
            try {
                app(DealerReturnService::class)->inspect($claim, $admin, 'replacement', inspection: [$field => $invalid] + $this->inspectionData());
                $this->fail('Pemeriksaan tidak valid tersimpan.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        $this->assertSame('awaiting_inspection', $claim->refresh()->status);
        $this->assertEmpty(Storage::disk('local')->allFiles());
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
    }

    public function test_inspection_sends_findings_as_text_and_preserves_older_dealer_evidence(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake([
            'https://wag.test/api/v1/messages' => Http::response(status: 201),
        ]);
        $claim = DealerReturn::factory()->create(['status' => 'awaiting_inspection', 'evidence' => ['signed_form' => 'dealer.jpg']]);
        Storage::disk('local')->put('dealer.jpg', 'dealer-original');
        $this->actingAs($admin = $this->admin($claim->depo_id));
        Livewire::test(ManageDealerReturns::class)
            ->callAction(TestAction::make('inspect')->table($claim), data: [
                'resolution' => 'replacement', 'reason' => 'Tunggu kabar dari depo.',
            ] + $this->inspectionData())
            ->assertMountedActionModalDontSee('Formulir final gudang')
            ->callMountedAction(['confirmed' => true])->assertHasNoActionErrors();
        $this->assertSame('completed', $claim->refresh()->status);
        $this->assertSame($this->inspectionData(), $claim->inspectionDetails());
        $this->assertSame('dealer-original', Storage::disk('local')->get($claim->evidence['signed_form']));
        $this->assertArrayNotHasKey('final_form', $claim->evidence);
        Http::assertSentCount(1);
        $message = Http::recorded()->last()[0];
        $this->assertSame($claim->phone, $message['recipient']['value']);
        $this->assertSame('text', $message['message']['type']);
        $this->assertStringContainsString('Layar unit bergaris', $message['message']['text']);
        $this->assertStringContainsString('Tunggu kabar dari depo.', $message['message']['text']);
        $this->assertStringNotContainsString('formulir final', $message['message']['text']);
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertDontSee('Layar unit bergaris');
        $this->withSession(['dealer_return_phone' => $claim->phone])->get(route('returns.status', $claim->token))
            ->assertSee(['IMEI unit dan faktur sesuai.', 'Layar unit bergaris']);
        $this->get(route('returns.print', $claim->token))->assertSeeInOrder(['IMEI Sesuai Unit dan Invoice?', 'Ya', 'Layar unit bergaris']);
    }

    public function test_existing_final_forms_remain_private_and_downloadable(): void
    {
        $claim = DealerReturn::factory()->create(['status' => 'completed', 'evidence' => ['final_form' => 'archive.pdf']]);
        Storage::disk('local')->put('archive.pdf', '%PDF-1.4');
        $this->actingAs($this->admin($claim->depo_id));
        $url = route('returns.final-form', $claim->token);
        $this->get($url)->assertDownload($claim->finalFormName());
        $this->actingAs($this->admin(Depo::factory()->create()->id))->get($url)->assertForbidden();
        auth()->logout();
        $this->get(route('returns.status', $claim->token))->assertDontSee($url);
        $this->withSession(['dealer_return_phone' => '628111111111'])->get($url)->assertForbidden();
        $this->withSession(['dealer_return_phone' => $claim->phone])->get($url)->assertDownload($claim->finalFormName());
    }

    public function test_warehouse_can_return_the_unit_without_a_file_and_notify_the_dealer(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::preventStrayRequests();
        Http::fake(['https://wag.test/api/v1/messages' => Http::response(status: 201)]);
        $claim = DealerReturn::factory()->create(['status' => 'awaiting_inspection']);
        app(DealerReturnService::class)->inspect($claim, $this->admin(), 'unchanged', 'Bodi retak.', inspection: $this->inspectionData());
        $this->assertSame('completed', $claim->refresh()->status);
        Http::assertSentCount(1);
        $message = Http::recorded()->last()[0]['message']['text'];
        $this->assertStringContainsString('Bodi retak.', $message);
        $this->assertStringNotContainsString('Foto hasil pemeriksaan', $message);
    }

    public function test_physical_inspection_requires_reason_and_validates_optional_photo_when_returning_without_replacement(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create(['status' => 'awaiting_inspection']);
        $this->actingAs($this->admin());
        $inspect = TestAction::make('inspect')->table($claim);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($inspect, data: ['resolution' => 'unchanged', 'reason' => '   '])
            ->assertHasActionErrors(['reason' => 'required']);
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
        $service->inspect($claim, $admin, 'replacement', inspection: $this->inspectionData());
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
            'category' => '', 'complaint' => 'Gambar buram', 'dealer_code' => null,
            'additional_data' => [
                'reported_dealer_code' => 'DL-01', 'city' => 'Cirebon', 'sales_name' => 'Rina',
                'imei_2' => '012345678901235', 'serial_number' => 'SN-01', 'damage_types' => ['Kamera'],
                'requested_resolution' => 'Ganti unit baru',
            ],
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
        $this->assertSame('012345678901235', $start['IMEI 2']);
        $this->assertSame('SN-01', $start['Nomor seri']);
        $this->assertSame('DL-01', $start['Kode dealer']);
        $this->assertSame('Cirebon', $start['Kota']);
        $this->assertSame('Rina', $start['Nama sales']);
        $this->assertSame('Kamera', $start['Jenis kerusakan']);
        $this->assertSame('Gambar buram', $start['Detail kerusakan']);
        $this->assertSame('Ganti unit baru', $start['Usulan dealer']);
        $this->assertSame('FRESH', $end['Kategori lama']);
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

    public function test_warehouse_can_read_details_alongside_each_processing_action_without_changing_status(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $this->actingAs($this->admin());

        foreach (['pending' => 'review', 'approved' => 'receive', 'awaiting_inspection' => 'inspect'] as $status => $action) {
            $claim = DealerReturn::factory()->create(['status' => $status]);
            $detail = TestAction::make('detail')->table($claim);

            Livewire::test(ManageDealerReturns::class)
                ->assertActionVisible(TestAction::make($action)->table($claim))
                ->assertActionVisible($detail)
                ->mountAction($detail)
                ->assertMountedActionModalSee(['Detail retur · '.$claim->number(), $claim->dealer, 'Riwayat retur', 'Tutup'])
                ->assertMountedActionModalDontSee(['Simpan keputusan', 'Ya, barang sudah diterima', 'Simpan hasil'])
                ->unmountAction();

            $this->assertSame($status, $claim->refresh()->status);
        }

        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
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
            ->assertOk()->assertSee(['Siap dikirim', 'Lihat detail'])->assertDontSee('Isi resi');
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
        Http::assertSentCount(1);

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
        Http::assertNotSent(fn ($request): bool => str_contains($request['message']['text'], 'signature='));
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
