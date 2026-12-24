<?php

namespace Tests\Feature;

use App\Filament\Resources\PurchaseOrders\Pages\EditPurchaseOrder;
use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Filament\Resources\PurchaseOrders\Pages\ViewPurchaseOrder;
use App\Jobs\SendPurchaseOrderToArsipJob;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderArsipLink;
use App\Models\User;
use App\Services\ScmArsipClient;
use Filament\Actions\Testing\TestAction;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PurchaseOrderArsipTest extends TestCase
{
    use RefreshDatabase;

    private const SEARCH_URL = 'arsip.test/api/integrations/whms/purchase-orders?*';

    private const DOCUMENTS_URL = 'arsip.test/api/integrations/whms/purchase-orders/documents';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.scm_arsip.url' => 'https://arsip.test',
            'services.scm_arsip.token' => 'token-test',
        ]);

        Storage::fake();
    }

    public function test_search_returns_only_the_contract_fields_without_amounts(): void
    {
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return Http::response(['success' => true, 'purchase_orders' => [
                $this->arsipRow('935', '2612000274', 'CV. TOP SELULAR', 'GTBDG'),
            ]]);
        });
        $this->actAsWarehouseStaff();

        $response = $this->getJson('/api/arsip-purchase-orders');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', [[
                'program_id' => '935',
                'no_po' => '2612000274',
                'nama_supplier' => 'PT ARIS KEEP GOING',
                'badan_usaha' => 'CV. TOP SELULAR',
                'kode_gudang' => 'GTBDG',
                'judul' => 'PO REALME WEST JAVA',
            ]]);
        $this->assertStringNotContainsString('125000000', (string) $response->getContent());
        $this->assertSame([8], $timeouts);

        Http::assertSent(function (Request $request): bool {
            $query = $this->sentQuery($request);

            // Pencarian tidak dibatasi gudang petugas: satu petugas menerima barang untuk beberapa gudang
            return $request->hasHeader('Authorization', 'Bearer token-test')
                && $query === ['limit' => '20'];
        });
    }

    public function test_search_uses_only_the_po_digits_when_the_text_contains_them(): void
    {
        Http::fake([self::SEARCH_URL => Http::response(['success' => true, 'purchase_orders' => []])]);
        $this->actAsWarehouseStaff();

        $this->getJson('/api/arsip-purchase-orders?search=PO2609000008&limit=5')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/arsip-purchase-orders?search='.urlencode('2612000260 (2)'))->assertOk();
        $this->getJson('/api/arsip-purchase-orders?search=realme')->assertOk();

        $sentQueries = Http::recorded()->map(fn (array $pair): array => $this->sentQuery($pair[0]))->all();

        $this->assertSame([
            ['q' => '2609000008', 'limit' => '5'],
            ['q' => '2612000260', 'limit' => '20'],
            ['q' => 'realme', 'limit' => '20'],
        ], $sentQueries);
    }

    public function test_search_limit_must_be_between_1_and_50(): void
    {
        Http::fake();
        $this->actAsWarehouseStaff();

        $this->getJson('/api/arsip-purchase-orders?limit=0')->assertUnprocessable()->assertJsonValidationErrors(['limit']);
        $this->getJson('/api/arsip-purchase-orders?limit=51')->assertUnprocessable()->assertJsonValidationErrors(['limit']);
        Http::assertNothingSent();
    }

    public function test_search_answers_503_when_the_archive_times_out_errors_or_is_not_configured(): void
    {
        $this->actAsWarehouseStaff();
        $unavailable = [
            'success' => false,
            'message' => 'Daftar PO sedang tidak bisa dimuat. Penerimaan tetap bisa disimpan tanpa memilih PO.',
            'data' => null,
        ];

        Http::fake([self::SEARCH_URL => Http::failedConnection('cURL error 28: Operation timed out')]);
        $this->getJson('/api/arsip-purchase-orders')->assertStatus(503)->assertExactJson($unavailable);

        Http::fake([self::SEARCH_URL => Http::response('Server Error', 500)]);
        $this->getJson('/api/arsip-purchase-orders')->assertStatus(503)->assertExactJson($unavailable);

        config(['services.scm_arsip.token' => null]);
        Http::fake();
        $this->getJson('/api/arsip-purchase-orders')->assertStatus(503)->assertExactJson($unavailable);
        Http::assertNothingSent();
    }

    public function test_receipt_with_a_chosen_po_is_linked_and_its_photos_are_queued(): void
    {
        Queue::fake();
        Http::fake();
        $this->actAsWarehouseStaff();

        $response = $this->postJson('/api/purchase-orders', $this->receiptPayload(['no_po' => '2612000274', 'arsip_program_id' => '935']));

        $response->assertCreated()->assertJsonPath('data.no_po', '2612000274');
        $this->assertSame($this->receiptResponseKeys(), array_keys($response->json('data')));

        $order = PurchaseOrder::where('no_do', 'DO-0001')->sole();
        $link = $order->arsipLinks()->sole();
        $this->assertSame(['935', '2612000274', PurchaseOrderArsipLink::STATUS_PENDING], [$link->arsip_program_id, $link->po_sj_number, $link->status]);
        $this->assertTrue(str($link->uuid)->isUuid());
        $this->assertNull($order->total_nominal);

        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, fn (SendPurchaseOrderToArsipJob $job): bool => $job->link->is($link));
        // Arsip dihubungi di antrean, bukan saat menyimpan
        Http::assertNothingSent();
    }

    public function test_receipt_without_a_chosen_po_works_as_before(): void
    {
        Queue::fake();
        $this->actAsWarehouseStaff();

        $this->postJson('/api/purchase-orders', $this->receiptPayload(['no_po' => '2612000274']))->assertCreated();

        $this->assertSame(0, PurchaseOrderArsipLink::count());
        Queue::assertNothingPushed();
    }

    public function test_the_same_po_can_arrive_in_several_dos(): void
    {
        Queue::fake();
        $this->actAsWarehouseStaff();

        $this->postJson('/api/purchase-orders', $this->receiptPayload(['no_do' => 'DO-0001', 'no_po' => '2612000260', 'arsip_program_id' => '935']))->assertCreated();
        $this->postJson('/api/purchase-orders', $this->receiptPayload(['no_do' => 'DO-0002', 'no_po' => '2612000260', 'arsip_program_id' => '935']))->assertCreated();

        $this->assertSame(2, PurchaseOrder::where('no_po', '2612000260')->count());
        $this->assertSame(2, PurchaseOrderArsipLink::where('arsip_program_id', '935')->count());
    }

    public function test_a_retried_post_from_the_offline_outbox_is_still_refused_by_the_do_number(): void
    {
        Queue::fake();
        $this->actAsWarehouseStaff();
        $payload = $this->receiptPayload(['arsip_program_id' => '935']);

        $this->postJson('/api/purchase-orders', $payload)->assertCreated();
        $this->postJson('/api/purchase-orders', $this->receiptPayload(['arsip_program_id' => '935']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.no_do.0', 'DO ini sudah pernah dicatat diterima.');

        $this->assertSame(1, PurchaseOrderArsipLink::count());
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, 1);
    }

    public function test_saving_a_receipt_does_not_wait_for_an_archive_that_is_down(): void
    {
        Queue::fake();
        Http::fake([self::DOCUMENTS_URL => Http::response('Service Unavailable', 503)]);
        $this->actAsWarehouseStaff();

        $this->postJson('/api/purchase-orders', $this->receiptPayload(['arsip_program_id' => '935']))
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertSame(PurchaseOrderArsipLink::STATUS_PENDING, PurchaseOrderArsipLink::sole()->status);
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class);
        Http::assertNothingSent();
    }

    public function test_photo_types_the_archive_refuses_are_refused_when_saving(): void
    {
        Queue::fake();
        $this->actAsWarehouseStaff();

        $this->postJson('/api/purchase-orders', $this->receiptPayload(['foto_do' => UploadedFile::fake()->image('do.webp')]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.foto_do.0', 'File foto DO harus JPG atau PNG.');

        $this->postJson('/api/purchase-orders', $this->receiptPayload(['foto_penerimaan' => UploadedFile::fake()->image('penerimaan.png')]))
            ->assertCreated();
    }

    public function test_job_sends_the_photos_with_the_link_uuid_and_marks_the_link_sent(): void
    {
        Http::fake([self::DOCUMENTS_URL => Http::response(['success' => true, 'program_id' => '935'], 201)]);
        $link = $this->makeLink(['no_do' => 'DLIDN26122100027', 'penerima_gudang' => 'Dedi Gudang', 'foto_resi' => null]);

        $this->runJob($link);

        $link->refresh();
        $this->assertSame(PurchaseOrderArsipLink::STATUS_SENT, $link->status);
        $this->assertNull($link->error_message);
        $this->assertNotNull($link->sent_at);

        Http::assertSent(function (Request $request) use ($link): bool {
            $parts = collect($request->data())->keyBy('name');

            return $request->isMultipart()
                && $request->hasHeader('Authorization', 'Bearer token-test')
                && $parts['program_id']['contents'] === '935'
                && $parts['purchase_order_id']['contents'] === $link->uuid
                && $parts['no_do']['contents'] === 'DLIDN26122100027'
                && $parts['uploaded_by']['contents'] === 'Dedi Gudang'
                && $parts['replace']['contents'] === '1'
                && $parts->has(['foto_do', 'foto_penerimaan'])
                && ! $parts->has('foto_resi')
                && ! $parts->has('kode_gudang');
        });
    }

    public function test_job_marks_the_link_failed_with_the_archive_message_on_a_client_error(): void
    {
        Http::fake([self::DOCUMENTS_URL => Http::response(['success' => false, 'message' => 'Program/PO tidak ditemukan di SCM Arsip.'], 404)]);
        $link = $this->makeLink();

        $this->runJob($link);

        $link->refresh();
        $this->assertSame(PurchaseOrderArsipLink::STATUS_FAILED, $link->status);
        $this->assertSame('Program/PO tidak ditemukan di SCM Arsip.', $link->error_message);
        $this->assertNull($link->sent_at);
    }

    public function test_job_retries_on_server_errors_rate_limits_and_lost_connections(): void
    {
        foreach ([Http::response('Service Unavailable', 503), Http::response('Too Many Requests', 429), Http::failedConnection()] as $answer) {
            Http::fake([self::DOCUMENTS_URL => $answer]);
            $link = $this->makeLink();

            try {
                $this->runJob($link);
                $this->fail('Job seharusnya melempar exception agar dicoba ulang oleh antrean.');
            } catch (RequestException|ConnectionException) {
                // diharapkan: worker antrean mencoba ulang dengan jeda
            }

            $link->refresh();
            $this->assertSame(PurchaseOrderArsipLink::STATUS_PENDING, $link->status);
            $this->assertStringContainsString('dicoba ulang', $link->error_message);
        }
    }

    public function test_job_marks_the_link_failed_when_all_retries_are_used_up(): void
    {
        $link = $this->makeLink();

        (new SendPurchaseOrderToArsipJob($link))->failed(new RequestException(new \Illuminate\Http\Client\Response(new Response(503))));

        $link->refresh();
        $this->assertSame(PurchaseOrderArsipLink::STATUS_FAILED, $link->status);
        $this->assertStringStartsWith('Gagal dikirim ke SCM Arsip', $link->error_message);
    }

    public function test_job_fails_clearly_when_a_photo_file_is_missing(): void
    {
        Http::fake();
        $link = $this->makeLink();
        Storage::delete($link->purchaseOrder->foto_penerimaan);

        $this->runJob($link);

        $link->refresh();
        $this->assertSame(PurchaseOrderArsipLink::STATUS_FAILED, $link->status);
        $this->assertSame('Foto Penerimaan tidak ditemukan di WMS. Unggah ulang fotonya.', $link->error_message);
        Http::assertNothingSent();
    }

    public function test_job_fails_when_the_archive_is_not_configured(): void
    {
        config(['services.scm_arsip.url' => null]);
        Http::fake();
        $link = $this->makeLink();

        $this->runJob($link);

        $this->assertSame(PurchaseOrderArsipLink::STATUS_FAILED, $link->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_a_job_whose_link_changed_or_vanished_while_waiting_sends_nothing(): void
    {
        Http::fake();
        $link = $this->makeLink();
        $staleJob = new SendPurchaseOrderToArsipJob($link);

        $link->update(['arsip_program_id' => '936']);
        $staleJob->handle(app(ScmArsipClient::class));

        $photoJob = new SendPurchaseOrderToArsipJob($link->fresh());
        $link->purchaseOrder->update(['foto_do' => $this->storePhoto('purchase-orders/do/baru.jpg')]);
        $photoJob->handle(app(ScmArsipClient::class));

        $goneJob = new SendPurchaseOrderToArsipJob($link->fresh());
        $link->delete();
        $goneJob->handle(app(ScmArsipClient::class));

        Http::assertNothingSent();
    }

    public function test_two_runs_for_one_link_do_not_overlap(): void
    {
        Http::fake([self::DOCUMENTS_URL => Http::response(['success' => true], 201)]);
        $link = $this->makeLink();
        $job = new SendPurchaseOrderToArsipJob($link);
        $running = Cache::lock($job->middleware()[0]->getLockKey($job), 60);
        $running->get();

        dispatch(new SendPurchaseOrderToArsipJob($link));

        Http::assertNothingSent();
        $this->assertSame(PurchaseOrderArsipLink::STATUS_PENDING, $link->fresh()->status);

        $running->release();
        dispatch(new SendPurchaseOrderToArsipJob($link));

        Http::assertSentCount(1);
        $this->assertSame(PurchaseOrderArsipLink::STATUS_SENT, $link->fresh()->status);
    }

    public function test_photos_are_sent_only_after_the_saving_transaction_commits(): void
    {
        Http::fake([self::DOCUMENTS_URL => Http::response(['success' => true], 201)]);
        $link = $this->makeLink();

        DB::transaction(function () use ($link): void {
            $link->queueSending();

            Http::assertNothingSent();
        });

        Http::assertSentCount(1);
        $this->assertSame(PurchaseOrderArsipLink::STATUS_SENT, $link->fresh()->status);
    }

    public function test_archive_column_shows_the_worst_state_and_filters_by_it(): void
    {
        $this->actAsAdmin();
        $none = PurchaseOrder::factory()->create();
        $sent = PurchaseOrderArsipLink::factory()->sent()->create()->purchaseOrder;
        $pending = PurchaseOrderArsipLink::factory()->create()->purchaseOrder;
        PurchaseOrderArsipLink::factory()->sent()->create(['purchase_order_id' => $pending->id]);
        $failed = PurchaseOrderArsipLink::factory()->failed('Program/PO tidak ditemukan di SCM Arsip.')->create(['po_sj_number' => '2612000274'])->purchaseOrder;
        PurchaseOrderArsipLink::factory()->create(['purchase_order_id' => $failed->id]);

        $list = Livewire::test(ListPurchaseOrders::class)
            ->assertTableColumnFormattedStateSet('arsip_status', 'Belum pilih PO', $none)
            ->assertTableColumnFormattedStateSet('arsip_status', 'Terkirim', $sent)
            ->assertTableColumnFormattedStateSet('arsip_status', 'Menunggu', $pending)
            ->assertTableColumnFormattedStateSet('arsip_status', 'Gagal', $failed)
            ->assertSee('2612000274: Program/PO tidak ditemukan di SCM Arsip.');

        Livewire::test(ViewPurchaseOrder::class, ['record' => $failed->id])
            ->assertSee('Gagal')
            ->assertSee('2612000274: Program/PO tidak ditemukan di SCM Arsip.');

        foreach (['none' => $none, 'sent' => $sent, 'pending' => $pending, 'failed' => $failed] as $state => $order) {
            $list->filterTable('arsip_status', $state)
                ->assertCanSeeTableRecords([$order])
                ->assertCountTableRecords(1);
        }
    }

    public function test_choose_po_starts_from_the_typed_number_and_links_one_do_to_two_pos(): void
    {
        Queue::fake();
        $this->fakeSearch([
            $this->arsipRow('935', '2612000260', 'CV. TOP SELULAR', 'GTBDG'),
            $this->arsipRow('7001', 'PO 2612000260', 'PT. MSI', 'MSIBDG'),
            $this->arsipRow('936', '2612000261', 'CV. TOP SELULAR', 'GTBDG'),
        ]);
        $this->actAsAdmin();
        $order = PurchaseOrder::factory()->create(['no_po' => '2612000260 (2)', 'total_nominal' => null]);

        $component = Livewire::test(ListPurchaseOrders::class)
            ->mountAction(TestAction::make('chooseArsipPurchaseOrders')->table($order));
        $options = $this->openPoDropdown($component);

        $this->assertSame([
            '935' => '2612000260 · PT ARIS KEEP GOING · CV. TOP SELULAR · GTBDG',
            '7001' => 'PO 2612000260 · PT ARIS KEEP GOING · PT. MSI · MSIBDG',
            '936' => '2612000261 · PT ARIS KEEP GOING · CV. TOP SELULAR · GTBDG',
        ], $options);
        Http::assertSent(fn (Request $request): bool => ($this->sentQuery($request)['q'] ?? null) === '2612000260');

        $component->setActionData(['programs' => ['935', '936']])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('PO disimpan');

        $order->refresh();
        $this->assertSame('2612000260, 2612000261', $order->no_po);
        $this->assertNull($order->total_nominal);
        $this->assertSame(['935', '936'], $order->arsipLinks()->orderBy('id')->pluck('arsip_program_id')->all());
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, 2);
    }

    public function test_swapping_a_sent_po_keeps_the_link_uuid_and_moves_the_photos(): void
    {
        Queue::fake();
        $this->fakeSearch([$this->arsipRow('7001', 'PO 2612000260', 'PT. MSI', 'MSIBDG')]);
        $this->actAsAdmin();
        $link = PurchaseOrderArsipLink::factory()->sent()->create(['arsip_program_id' => '935', 'po_sj_number' => '2612000260']);
        $order = $link->purchaseOrder;

        $component = Livewire::test(ListPurchaseOrders::class)
            ->mountAction(TestAction::make('chooseArsipPurchaseOrders')->table($order));
        $this->openPoDropdown($component);
        $component->setActionData(['programs' => ['7001'], 'reason' => 'PO sebelumnya salah pilih'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $swapped = $order->arsipLinks()->sole();
        $this->assertSame([$link->id, $link->uuid, '7001', 'PO 2612000260', PurchaseOrderArsipLink::STATUS_PENDING], [$swapped->id, $swapped->uuid, $swapped->arsip_program_id, $swapped->po_sj_number, $swapped->status]);
        $this->assertSame('PO 2612000260', $order->fresh()->no_po);
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, fn (SendPurchaseOrderToArsipJob $job): bool => $job->link->is($link));
    }

    public function test_a_sent_po_cannot_be_removed_but_an_unsent_one_can(): void
    {
        Queue::fake();
        Http::fake();
        $this->actAsAdmin();
        $sent = PurchaseOrderArsipLink::factory()->sent()->create(['po_sj_number' => '2612000260']);
        $order = $sent->purchaseOrder;
        $unsent = PurchaseOrderArsipLink::factory()->failed()->create(['purchase_order_id' => $order->id]);

        Livewire::test(ListPurchaseOrders::class)
            ->callAction(TestAction::make('chooseArsipPurchaseOrders')->table($order), data: ['programs' => [], 'reason' => 'PO tidak jadi dipakai'])
            ->assertNotified('PO belum disimpan');

        $this->assertSame(2, $order->arsipLinks()->count());

        Livewire::test(ListPurchaseOrders::class)
            ->callAction(TestAction::make('chooseArsipPurchaseOrders')->table($order), data: ['programs' => [$sent->arsip_program_id], 'reason' => 'PO kedua tidak terkait DO ini'])
            ->assertHasNoActionErrors();

        $this->assertSame([$sent->id], $order->arsipLinks()->pluck('id')->all());
        $this->assertModelMissing($unsent);
        Queue::assertNothingPushed();
    }

    public function test_view_page_shows_the_new_status_right_after_choosing_or_resending(): void
    {
        Queue::fake();
        $this->actAsAdmin();
        $this->fakeSearch([$this->arsipRow('935', '2612000260', 'CV. TOP SELULAR', 'GTBDG')]);
        $order = PurchaseOrder::factory()->create(['no_po' => '2612000260']);

        $page = Livewire::test(ViewPurchaseOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Belum pilih PO')
            ->mountAction('chooseArsipPurchaseOrders');
        $this->openPoDropdown($page);
        $page->setActionData(['programs' => ['935']])
            ->callMountedAction()
            ->assertNotified('PO disimpan')
            ->assertSee('Menunggu')
            ->assertDontSee('Belum pilih PO');

        $order->arsipLinks()->update(['status' => PurchaseOrderArsipLink::STATUS_FAILED, 'error_message' => 'SCM Arsip menolak foto.']);

        Livewire::test(ViewPurchaseOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('SCM Arsip menolak foto.')
            ->callAction('resendArsipPhotos')
            ->assertSee('Menunggu')
            ->assertDontSee('SCM Arsip menolak foto.');
    }

    public function test_resend_queues_only_the_failed_links_again(): void
    {
        Queue::fake();
        $this->actAsAdmin();
        $failed = PurchaseOrderArsipLink::factory()->failed()->create();
        $sent = PurchaseOrderArsipLink::factory()->sent()->create(['purchase_order_id' => $failed->purchase_order_id]);
        $allSent = PurchaseOrderArsipLink::factory()->sent()->create()->purchaseOrder;

        Livewire::test(ListPurchaseOrders::class)
            ->assertActionHidden(TestAction::make('resendArsipPhotos')->table($allSent))
            ->callAction(TestAction::make('resendArsipPhotos')->table($failed->purchaseOrder))
            ->assertNotified('Foto dikirim ulang');

        $this->assertSame([PurchaseOrderArsipLink::STATUS_PENDING, null], [$failed->fresh()->status, $failed->fresh()->error_message]);
        $this->assertSame(PurchaseOrderArsipLink::STATUS_SENT, $sent->fresh()->status);
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, fn (SendPurchaseOrderToArsipJob $job): bool => $job->link->is($failed));
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, 1);
    }

    public function test_changing_a_photo_on_the_edit_page_resends_and_other_fields_do_not(): void
    {
        Queue::fake();
        $this->actAsAdmin();
        $link = $this->makeLink();
        $link->update(['status' => PurchaseOrderArsipLink::STATUS_SENT, 'sent_at' => now()]);
        $order = $link->purchaseOrder;

        Livewire::test(EditPurchaseOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['catatan_gudang' => 'Segel utuh', 'correction_reason' => 'Catatan gudang terlewat'])
            ->call('save')
            ->assertHasNoFormErrors();

        Queue::assertNothingPushed();

        Livewire::test(EditPurchaseOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['foto_do' => [UploadedFile::fake()->image('do-baru.jpg')], 'correction_reason' => 'Foto DO sebelumnya buram'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNotSame($order->foto_do, $order->fresh()->foto_do);
        $this->assertSame(PurchaseOrderArsipLink::STATUS_PENDING, $link->fresh()->status);
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, fn (SendPurchaseOrderToArsipJob $job): bool => $job->link->is($link));
    }

    public function test_correcting_the_do_number_resends_the_photos_named_after_it(): void
    {
        Queue::fake();
        $this->actAsAdmin();
        $link = $this->makeLink(['no_do' => 'TMW2612/00917']);
        $link->update(['status' => PurchaseOrderArsipLink::STATUS_SENT, 'sent_at' => now()]);

        Livewire::test(EditPurchaseOrder::class, ['record' => $link->purchaseOrder->getRouteKey()])
            ->fillForm(['no_do' => 'TMI2612/00917', 'correction_reason' => 'No. DO salah ketik'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotNotified('Foto DO lama masih ada di SCM Arsip');

        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, fn (SendPurchaseOrderToArsipJob $job): bool => $job->link->is($link));
    }

    public function test_panel_upload_accepts_only_jpg_and_png(): void
    {
        $this->actAsAdmin();
        $order = $this->makeLink()->purchaseOrder;

        Livewire::test(EditPurchaseOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['foto_do' => [UploadedFile::fake()->image('do.webp')]])
            ->call('save')
            ->assertHasFormErrors(['foto_do']);
    }

    public function test_choosing_a_po_needs_the_update_permission(): void
    {
        $staff = User::factory()->create();
        $staff->assignRole(Role::findOrCreate('panel_user', 'web'));
        $staff->givePermissionTo(collect(['ViewAny', 'View'])->map(fn (string $ability): Permission => Permission::findOrCreate("{$ability}:PurchaseOrder", 'web')));
        $order = PurchaseOrderArsipLink::factory()->failed()->create()->purchaseOrder;
        $order->update(['user_id' => $staff->id]);
        $this->actingAs($staff);

        Livewire::test(ListPurchaseOrders::class)
            ->assertActionHidden(TestAction::make('chooseArsipPurchaseOrders')->table($order))
            ->assertActionHidden(TestAction::make('resendArsipPhotos')->table($order));
    }

    public function test_a_send_that_fails_for_good_shows_a_plain_reason_without_the_server_address(): void
    {
        $link = $this->makeLink();
        $failures = [
            'tidak bisa dihubungi' => new ConnectionException('cURL error 7: Failed to connect to arsip.internal port 443 for https://arsip.internal/api/integrations/whms/purchase-orders/documents'),
            'error HTTP 503' => new RequestException(new \Illuminate\Http\Client\Response(new Response(503))),
            'antrean terhenti' => new RuntimeException('App\Jobs\SendPurchaseOrderToArsipJob has been attempted too many times.'),
        ];

        foreach ($failures as $reason => $exception) {
            (new SendPurchaseOrderToArsipJob($link))->failed($exception);

            $this->assertSame("Gagal dikirim ke SCM Arsip: {$reason}. Tekan Kirim Ulang untuk mencoba lagi.", $link->fresh()->error_message);
        }
    }

    public function test_a_po_search_without_results_shows_an_empty_list(): void
    {
        $this->fakeSearch([]);
        $this->actAsAdmin();
        $order = PurchaseOrder::factory()->create(['no_po' => '9999999999']);

        $component = Livewire::test(ListPurchaseOrders::class)
            ->mountAction(TestAction::make('chooseArsipPurchaseOrders')->table($order));

        $this->assertSame([], $this->openPoDropdown($component));

        $component->call('callSchemaComponentMethod', 'mountedActionSchema0.programs', 'getSearchResultsForJs', ['search' => 'tidak ada']);
        $this->assertSame([], $component->effects['returns'][0]);
    }

    public function test_choosing_a_po_is_refused_when_someone_else_changed_the_pos_meanwhile(): void
    {
        Queue::fake();
        $this->fakeSearch([$this->arsipRow('931', '2612000262', 'CV. TOP SELULAR', 'GTP')]);
        $this->actAsAdmin();
        $order = PurchaseOrder::factory()->create(['no_po' => '2612000259 (2)']);

        $component = Livewire::test(ViewPurchaseOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('chooseArsipPurchaseOrders');
        $this->openPoDropdown($component);

        // Orang lain menyimpan PO untuk penerimaan yang sama selagi modal ini masih terbuka
        PurchaseOrderArsipLink::factory()->create(['purchase_order_id' => $order->id, 'arsip_program_id' => '932', 'po_sj_number' => '2612000259']);

        $component->setActionData(['programs' => ['931']])
            ->callMountedAction()
            ->assertNotified('PO sudah diubah orang lain');

        $this->assertSame(['932'], $order->arsipLinks()->pluck('arsip_program_id')->all());
        $this->assertSame('2612000259 (2)', $order->fresh()->no_po);
    }

    public function test_deleting_receipts_whose_photos_are_in_the_archive_says_they_stay_there(): void
    {
        $admin = $this->actAsAdmin();
        $admin->givePermissionTo(collect(['Delete', 'DeleteAny'])->map(fn (string $ability): Permission => Permission::findOrCreate("{$ability}:PurchaseOrder", 'web')));
        $sent = PurchaseOrderArsipLink::factory()->sent()->create()->purchaseOrder;
        $unlinked = PurchaseOrder::factory()->create();

        Livewire::test(EditPurchaseOrder::class, ['record' => $sent->getRouteKey()])
            ->mountAction('delete')
            ->assertMountedActionModalSee('Foto penerimaan ini sudah ada di SCM Arsip dan tidak ikut terhapus di sana.');

        Livewire::test(EditPurchaseOrder::class, ['record' => $unlinked->getRouteKey()])
            ->mountAction('delete')
            ->assertMountedActionModalDontSee('tidak ikut terhapus di sana');

        Livewire::test(ListPurchaseOrders::class)
            ->selectTableRecords([$sent->id, $unlinked->id])
            ->mountAction(TestAction::make('delete')->table()->bulk())
            ->assertMountedActionModalSee('Foto dari 1 penerimaan sudah ada di SCM Arsip dan tidak ikut terhapus di sana.');
    }

    public function test_the_po_number_of_a_linked_receipt_is_changed_only_through_choosing_the_po(): void
    {
        $this->actAsAdmin();
        $linked = $this->makeLink(['no_po' => '2612000260'])->purchaseOrder;
        $unlinked = $this->makeLink(['no_po' => '2612000260 (2)', 'no_do' => 'DO-0002'])->purchaseOrder;
        $unlinked->arsipLinks()->delete();

        Livewire::test(EditPurchaseOrder::class, ['record' => $linked->getRouteKey()])
            ->assertFormFieldDisabled('no_po')
            ->fillForm(['no_po' => '2612000999'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('2612000260', $linked->fresh()->no_po);

        Livewire::test(EditPurchaseOrder::class, ['record' => $unlinked->getRouteKey()])
            ->assertFormFieldEnabled('no_po')
            ->fillForm(['no_po' => '2612000261', 'correction_reason' => 'Nomor PO dari purchasing'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('2612000261', $unlinked->fresh()->no_po);
    }

    public function test_removing_a_photo_that_was_sent_says_it_stays_in_the_archive(): void
    {
        Queue::fake();
        $this->actAsAdmin();
        $link = $this->makeLink();
        $link->update(['status' => PurchaseOrderArsipLink::STATUS_SENT, 'sent_at' => now()]);
        $order = $link->purchaseOrder;

        Livewire::test(EditPurchaseOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['foto_resi' => null, 'correction_reason' => 'Foto resi salah unggah'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Foto Resi lama masih ada di SCM Arsip');

        $this->assertNull($order->fresh()->foto_resi);
        Queue::assertPushed(SendPurchaseOrderToArsipJob::class, 1);
    }

    /**
     * Buka dropdown PO di modal "Pilih PO" seperti di browser, lalu kembalikan pilihannya.
     *
     * @return array<string, string>
     */
    private function openPoDropdown(Testable $component): array
    {
        $component->call('callSchemaComponentMethod', 'mountedActionSchema0.programs', 'getOptionsForJs');

        return collect($component->effects['returns'][0] ?? [])->pluck('label', 'value')->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function fakeSearch(array $rows): void
    {
        Http::fake([self::SEARCH_URL => Http::response(['success' => true, 'purchase_orders' => $rows])]);
    }

    /**
     * Satu baris SCM Arsip seperti yang dikirim hari ini, termasuk nominal yang tidak boleh ikut ke WMS.
     *
     * @return array<string, mixed>
     */
    private function arsipRow(string $id, string $poNumber, string $company, string $kodeGudang): array
    {
        return [
            'id' => $id,
            'po_sj_number' => $poNumber,
            'title' => 'PO REALME WEST JAVA',
            'supplier' => 'PT ARIS KEEP GOING',
            'company_name' => $company,
            'kode_gudang' => $kodeGudang,
            'brand' => 'REALME',
            'category' => 'PURCHASE ORDER',
            'total_amount' => 125000000,
            'status' => 'Belum Lengkap',
            'created_at' => '2026-12-20T08:00:00.000000Z',
            'memo_count' => 0,
            'has_memo' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sentQuery(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function receiptPayload(array $overrides = []): array
    {
        return [
            'no_do' => 'DO-0001',
            'nama_supplier' => 'PT ARIS KEEP GOING',
            'status_penerimaan' => 'Lengkap',
            'foto_do' => UploadedFile::fake()->image('do.jpg'),
            'foto_penerimaan' => UploadedFile::fake()->image('penerimaan.jpg'),
            ...$overrides,
        ];
    }

    /**
     * @return list<string>
     */
    private function receiptResponseKeys(): array
    {
        return [
            'id', 'no_po', 'no_do', 'tanggal_do', 'tanggal_datang', 'nama_supplier', 'nama_gudang', 'alamat_gudang',
            'nama_kurir_ekspedisi', 'no_resi', 'penerima_gudang', 'qty_koli', 'qty_unit', 'keterangan_barang',
            'status_penerimaan', 'catatan_gudang', 'foto_do_url', 'foto_resi_url', 'foto_penerimaan_url',
            'address', 'latitude', 'longitude', 'created_at', 'updated_at',
        ];
    }

    /**
     * @param  array<string, mixed>  $orderAttributes
     */
    private function makeLink(array $orderAttributes = []): PurchaseOrderArsipLink
    {
        $order = PurchaseOrder::factory()->create([
            'foto_do' => $this->storePhoto('purchase-orders/do/do-0001_do.jpg'),
            'foto_resi' => $this->storePhoto('purchase-orders/resi/do-0001_resi.jpg'),
            'foto_penerimaan' => $this->storePhoto('purchase-orders/penerimaan/do-0001_penerimaan.jpg'),
            ...$orderAttributes,
        ]);

        return PurchaseOrderArsipLink::factory()->create(['purchase_order_id' => $order->id, 'arsip_program_id' => '935']);
    }

    private function storePhoto(string $path): string
    {
        Storage::put($path, UploadedFile::fake()->image(basename($path))->getContent());

        return $path;
    }

    private function runJob(PurchaseOrderArsipLink $link): void
    {
        (new SendPurchaseOrderToArsipJob($link))->handle(app(ScmArsipClient::class));
    }

    private function actAsWarehouseStaff(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function actAsAdmin(): User
    {
        $role = Role::findOrCreate('super_admin', 'web');
        $role->givePermissionTo(collect(['ViewAny', 'View', 'Update'])->map(fn (string $ability): Permission => Permission::findOrCreate("{$ability}:PurchaseOrder", 'web')));

        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        return $admin;
    }
}
