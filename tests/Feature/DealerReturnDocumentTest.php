<?php

namespace Tests\Feature;

use App\Jobs\SendDealerReturnWhatsAppJob;
use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use App\Models\Depo;
use App\Models\User;
use App\Services\WhatsAppMessageBuilder;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class DealerReturnDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_dealer_can_submit_without_categories_and_print_the_original_two_page_form(): void
    {
        $this->travelTo('2026-12-26 09:00:00');
        Storage::fake('local');
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        DealerReturnCategory::query()->update(['is_active' => false]);
        $this->get(route('returns.create'))->assertDontSee(['Kategori', 'Subkategori', 'A. Data Dealer', 'Tanggal penjualan']);
        $payload = [
            'dealer' => 'Jaya & Putra', 'reported_dealer_code' => 'DL-001', 'address' => 'Jl. Melati 12', 'city' => 'Bandung',
            'pic' => 'Ayu', 'phone' => '081234567890', 'sales_name' => 'Dian', 'invoice' => 'INV-123',
            'brand' => 'Xiaomi', 'product' => 'Redmi Note 14', 'color' => 'Hitam', 'memory' => '8 / 256 GB',
            'serial_number' => 'SN-11223', 'purchased_at' => '2026-12-17', 'activated_at' => '2026-12-18',
            'damage_discovered_at' => '2026-12-20', 'imei' => '012345678901234', 'imei_2' => '012345678901235',
            'damage_types' => ['Kamera', 'Lainnya'], 'other_damage' => 'Ponsel panas',
            'complaint' => "Kamera gagal dibuka.\nBaterai < 10% setelah satu jam.",
            'unit_status' => 'Sudah dipakai konsumen', 'physical_condition' => ['Mulus'],
            'included_items' => ['Unit', 'Dus', 'Kabel data'], 'serviced' => 'Pernah', 'service_location' => 'Bandung',
            'account_checks' => ['Kunci layar sudah dihapus'], 'requested_resolution' => 'Perbaikan (servis)', 'declaration' => '1',
            'receipt' => UploadedFile::fake()->create('invoice.jpg', 10, 'image/jpeg'),
            'label' => UploadedFile::fake()->create('imei.jpg', 10, 'image/jpeg'),
        ];
        $this->post(route('returns.store'), $payload)->assertSessionHasErrors(['damage' => 'Lampirkan foto atau video kerusakan.']);
        $this->assertDatabaseEmpty('dealer_returns');

        $this->post(route('returns.store'), $payload + ['damage' => UploadedFile::fake()->create('kamera.png', 10, 'image/png')])
            ->assertSessionHasNoErrors();
        $claim = DealerReturn::sole();
        $this->assertSame('', $claim->category);
        $this->assertNull($claim->subcategory);
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class);
        $this->get(route('returns.pdf', $claim->token))->assertForbidden();
        $claim->transition('approved', 'Sertakan formulir asli.', User::factory()->create());
        $pdf = $this->get(route('returns.pdf', $claim->token))->assertOk()->assertDownload($claim->number().'.pdf')
            ->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(2, preg_match_all('~/Type\s*/Page\b~', $pdf));
        Storage::disk('local')->assertExists($claim->evidence['damage']);
        $this->get(route('returns.status', $claim->token))->assertSee(['Cetak formulir', 'Unduh Word'])->assertDontSee('Kategori retur');
        $this->get(route('returns.print', $claim->token))->assertOk()->assertViewHas('pages', fn (array $pages): bool => count($pages) === 2)
            ->assertSee([$claim->number(), '26/12/2026', 'Jaya & Putra', '18/12/2026', '☑ Kamera', '☑ Lainnya: Ponsel panas',
                $payload['complaint'], '☑ Unit', '☐ Charger', '☑ Pernah, di: Bandung', '☑ Perbaikan (servis)', 'Hasil Pemeriksaan'])
            ->assertDontSee(['A. Data Dealer', 'H. Hasil Pemeriksaan', '{{', 'Kategori retur']);

        $response = $this->get(route('returns.word', $claim->token))->assertOk()->assertDownload($claim->number().'.docx');
        $path = tempnam(sys_get_temp_dir(), 'word-');
        try {
            file_put_contents($path, $response->getContent());
            $archive = new ZipArchive;
            $this->assertTrue($archive->open($path));
            $xml = $archive->getFromName('word/document.xml');
            $archive->close();
            $document = new DOMDocument;
            $this->assertTrue($document->loadXML($xml));
            $this->assertStringNotContainsString('{{', $xml);
            $this->assertStringContainsString('Jaya & Putra', $document->textContent);
            $this->assertStringContainsString('☑ Kunci layar sudah dihapus', $document->textContent);
            $tables = $document->getElementsByTagName('tbl');
            $this->assertSame(11, $tables->length);
            $this->assertSame('IMEI 1012345678901234', $tables->item(3)->textContent);
            $this->assertSame('IMEI 2012345678901235', $tables->item(4)->textContent);
        } finally {
            unlink($path);
        }
    }

    public function test_a_video_can_replace_the_damage_photo_and_the_purchase_window_still_applies(): void
    {
        $this->travelTo('2026-12-26 09:00:00');
        Storage::fake('local');
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $payload = [
            'dealer' => 'Toko Cahaya', 'pic' => 'Budi', 'phone' => '081234567890', 'invoice' => 'SJ-001',
            'brand' => 'Samsung', 'product' => 'Galaxy A36', 'imei' => '123456789012345', 'complaint' => 'Mati total',
            'receipt' => UploadedFile::fake()->create('invoice.jpg', 10, 'image/jpeg'),
            'label' => UploadedFile::fake()->create('imei.jpg', 10, 'image/jpeg'),
            'issue' => UploadedFile::fake()->create('rusak.mp4', 20, 'video/mp4'), 'declaration' => '1',
        ];
        $this->post(route('returns.store'), $payload + ['purchased_at' => '2026-11-10'])
            ->assertSessionHasErrors(['purchased_at' => 'Pembelian sudah melewati batas 45 hari.']);

        $this->post(route('returns.store'), $payload + ['purchased_at' => '2026-11-11'])->assertSessionHasNoErrors();

        $claim = DealerReturn::sole();
        Storage::disk('local')->assertExists($claim->evidence['issue']);
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class);
        $message = app(WhatsAppMessageBuilder::class)->dealerReturnSubmittedMessage($claim);
        $this->assertStringContainsString("Unit: *Samsung Galaxy A36*\n", $message);
    }

    public function test_completed_returns_print_the_recorded_inspection_without_inventing_an_imei_check(): void
    {
        $claim = DealerReturn::factory()->create([
            'status' => 'completed', 'resolution' => 'unchanged', 'history' => [
                ['status' => 'awaiting_inspection', 'at' => '21/12/2026 12:00', 'by' => 'Penerima Satu'],
                ['status' => 'completed', 'at' => '23/12/2026 12:00', 'by' => 'Pemeriksa Dua', 'note' => 'Segel rusak'],
            ],
        ]);

        $this->withSession(['dealer_return_phone' => $claim->phone])->get(route('returns.print', $claim->token))
            ->assertSeeInOrder(['Penerima Satu', '21/12/2026', 'IMEI Sesuai Unit dan Invoice?', 'Dikembalikan tanpa penggantian',
                'Ditolak', 'Segel rusak', 'Pemeriksa Dua'])
            ->assertDontSee('IMEI sesuai.');
    }

    public function test_printing_requires_the_owning_session_a_matching_verified_phone_or_access_to_the_return(): void
    {
        $claim = DealerReturn::factory()->create(['status' => DealerReturn::AWAITING_SIGNATURES]);
        $print = route('returns.print', $claim->token);
        $word = route('returns.word', $claim->token);
        $this->get(route('returns.status', $claim->token))->assertDontSee([$print, $word]);
        $this->get($print)->assertForbidden();
        $this->get(route('returns.pdf', $claim->token))->assertForbidden();
        $this->withSession(['dealer_return_phone' => '628111111111'])->get($word)->assertForbidden();
        $this->withSession(['dealer_return_phone' => $claim->phone])->get($print)->assertOk();
        $this->post(route('returns.track.logout'));
        $this->get($print)->assertForbidden();

        $admin = User::factory()->create(['depo_id' => Depo::factory()]);
        $admin->givePermissionTo(['ViewAny:DealerReturn', 'View:DealerReturn']);
        $this->actingAs($admin)->get($word)->assertForbidden();
        $admin->depo_id = $claim->depo_id;
        $this->get($print)->assertOk();
        $this->get($word)->assertDownload($claim->number().'.docx');
    }
}
