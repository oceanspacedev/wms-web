<?php

namespace Tests\Feature;

use App\Filament\Resources\FreightInvoices\Actions\ExplainTotalsAction;
use App\Filament\Resources\FreightInvoices\Pages\CreateFreightInvoice;
use App\Filament\Resources\FreightInvoices\Pages\ListFreightInvoices;
use App\Filament\Resources\FreightInvoices\Pages\ViewFreightInvoice;
use App\Filament\Resources\FreightInvoices\RelationManagers\ItemsRelationManager;
use App\Jobs\ProcessFreightReconciliationJob;
use App\Models\CsaShipment;
use App\Models\Expedition;
use App\Models\ExpeditionRateCard;
use App\Models\FreightInvoice;
use App\Models\FreightInvoiceItem;
use App\Models\User;
use App\Services\FreightReconciliationExporter;
use App\Services\FreightReconciliationService;
use BezhanSalleh\FilamentShield\Support\Utils;
use Database\Seeders\ExpeditionRateCardSeeder;
use Database\Seeders\ExpeditionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class FreightReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected Expedition $expedition;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ExpeditionSeeder::class);
        $this->seed(ExpeditionRateCardSeeder::class);

        $this->expedition = Expedition::where('code', 'JNT')->firstOrFail();
        $this->user = User::factory()->create();
    }

    public function test_line_matching_the_contract_rate_is_paid_in_full(): void
    {
        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-TEST-001',
            'invoice_date' => now(),
            'status' => 'processing',
        ]);

        // Tarif Kontrak CIREBON -> INDRAMAYU Rp 8.000/kg; ditagih 2 kg × 8.000 + asuransi 2.000 = 18.000
        $rawItems = [
            [
                'no_resi_awb' => 'JNT12345678',
                'no_sj' => 'SJ-CRB-001',
                'origin_depo' => 'CIREBON',
                'destination_city' => 'INDRAMAYU',
                'billed_weight' => 2.0,
                'billed_rate' => 8000.0,
                'billed_insurance' => 2000.0,
                'billed_total' => 18000.0,
            ],
        ];

        $service = new FreightReconciliationService;
        $result = $service->reconcile($invoice, $rawItems);

        $this->assertEquals('audited', $result->status);
        $this->assertEquals(1, $result->total_items_count);
        $this->assertEquals(1, $result->matched_count);
        $this->assertEquals(0, $result->discrepancy_count);
        $this->assertEquals(18000.0, $result->total_billed_amount);
        $this->assertEquals(18000.0, $result->total_approved_amount);
        $this->assertEquals(0.0, $result->total_discrepancy_amount);

        $item = $result->items->first();
        $this->assertEquals('matched', $item->audit_status);
        $this->assertEquals(8000, $item->agreed_rate);
    }

    public function test_route_without_contract_rate_is_unverified(): void
    {
        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-GHOST-001',
            'invoice_date' => now(),
            'status' => 'processing',
        ]);

        $rawItems = [
            [
                'no_resi_awb' => 'FIKTIF-999999',
                'no_sj' => 'SJ-UNKNOWN',
                'origin_depo' => 'CIREBON',
                'destination_city' => 'JAKARTA',
                'billed_weight' => 5.0,
                'billed_rate' => 15000.0,
                'billed_total' => 75000.0,
            ],
        ];

        $service = new FreightReconciliationService;
        $result = $service->reconcile($invoice, $rawItems);

        // Tarif CIREBON -> JAKARTA belum ada di Tarif Kontrak: belum bisa dinilai, dipisah dari koreksi
        $this->assertEquals(1, $result->unrecognized_count);
        $this->assertEquals(75000.0, $result->total_billed_amount);
        $this->assertEquals(0.0, $result->total_approved_amount);
        $this->assertEquals(0.0, $result->total_discrepancy_amount);
        $this->assertEquals(75000.0, $result->total_unverified_amount);

        $item = $result->items->first();
        $this->assertEquals('missing_rate', $item->audit_status);
        $this->assertEquals(0.0, $item->discrepancy_amount);
    }

    public function test_detects_rate_overcharge_and_weight_markup(): void
    {
        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-DISC-001',
            'invoice_date' => now(),
            'origin_city' => 'CIREBON',
            'status' => 'processing',
        ]);

        // Tarif Kontrak CIREBON -> TASIKMALAYA Rp 10.000/kg (min 1 kg); timbang ekspedisi 2 kg
        // Ditagih 4 kg (+2 kg) × Rp 15.000/kg (+5.000) = 60.000; seharusnya 2 kg × 10.000 = 20.000
        $rawItems = [
            [
                'no_resi_awb' => 'JNT88889999',
                'no_sj' => 'SJ-CRB-DISC',
                'destination_city' => 'TASIKMALAYA',
                'gross_weight' => 2.0,
                'billed_weight' => 4.0,
                'billed_rate' => 15000.0,
                'billed_insurance' => 0.0,
                'billed_total' => 60000.0,
            ],
        ];

        $service = new FreightReconciliationService;
        $result = $service->reconcile($invoice, $rawItems);

        $this->assertEquals(1, $result->discrepancy_count);
        $this->assertEquals(60000.0, $result->total_billed_amount);
        $this->assertEquals(20000.0, $result->total_approved_amount);
        $this->assertEquals(40000.0, $result->total_discrepancy_amount);

        $item = $result->items->first();
        $this->assertEquals('discrepancy_both', $item->audit_status);
        $this->assertEquals('CIREBON', $item->origin_depo);
        $this->assertEquals(2.0, $item->weight_discrepancy);
        $this->assertEquals(40000.0, $item->discrepancy_amount);
    }

    public function test_expedition_invoice_file_is_checked_against_contract_rates(): void
    {
        $expedition = Expedition::create(['name' => '21 EXPRES', 'code' => '21EXPRES', 'is_active' => true]);
        foreach ([
            ['BOGOR', 'DARAT', 1500, 10],
            ['BEKASI', 'UDARA', 8000, 0],
            ['PALEMBANG', 'DARAT', 3000, 10],
        ] as [$city, $service, $rate, $minKg]) {
            ExpeditionRateCard::create([
                'expedition_id' => $expedition->id, 'origin_depo' => 'JAKARTA', 'destination_city' => $city,
                'destination_district' => $city, 'service_type' => $service, 'rate_per_kg' => $rate, 'min_kg' => $minKg,
                'insurance_rate_percent' => 0, 'is_active' => true,
            ]);
        }

        // Format invoice 21 Express: kolom CEK TARIF isian admin dan Tariff Total bukan tarif per kg
        $path = $this->invoiceFile([
            ['Date', 'Shipment No', 'Destination', 'Gross Weight', 'Chargeable Weight', 'Service Type', 'Tariff', 'CEK TARIF', 'Tariff Total', 'Total IDR', 'Nomor sj', 'Amount'],
            ['46266.24', 'R-BOGOR', 'BOGOR', 17.34, 18, 'DARAT', 1500, 'SESUAI', 27000, 27000, 'SJ-1', 13000000],
            ['46266.25', 'R-BEKASI', 'BEKASI', 1.46, 2, 'ECO', 7000, 'SESUAI', 14000, 14000, 'SJ-2', 568800],
            ['46266.24', 'R-PLG', 'PALEMBANG', 1, 1, 'ECO', 31000, 'REVISI DARAT', 31000, 31000, 'SJ-3', 0],
            ['46266.24', 'R-IDM', 'INDRAMAYU-INDRAMAYU JAWA BARAT', 3.34, 10, 'DARAT', 5000, 'SESUAI', 50000, 50000, 'SJ-4', 2019000],
            // Timbang 6 kg tapi ditagih 20 kg (minimum hanya 10 kg)
            ['46266.24', 'R-BERAT', 'BOGOR', 6, 20, 'DARAT', 1500, 'SESUAI', 30000, 30000, '-', 0],
            ['', '', '', '', '', '', '', '', '', 'Grand Total', '', 152000],
        ]);

        $service = new FreightReconciliationService;
        $rows = $service->parseInvoiceFile($path);
        @unlink($path);

        $this->assertCount(5, $rows);
        $this->assertSame(1500.0, $rows[0]['billed_rate']);
        $this->assertSame(27000.0, $rows[0]['billed_total']);
        $this->assertSame(18.0, $rows[0]['billed_weight']);
        $this->assertSame('ECO', $rows[1]['service_type']);

        // Invoice tidak mencantumkan kota asal: dipakai Kota Asal yang dipilih saat upload
        $invoice = FreightInvoice::create([
            'expedition_id' => $expedition->id,
            'invoice_number' => 'INV-21-SEP',
            'invoice_date' => now(),
            'origin_city' => 'JAKARTA',
            'status' => 'processing',
        ]);
        $items = $service->reconcile($invoice, $rows)->items->keyBy('no_resi_awb');

        $this->assertSame('matched', $items['R-BOGOR']->audit_status);
        $this->assertSame('JAKARTA', $items['R-BOGOR']->origin_depo);
        // Timbang 17,34 kg dibulatkan jadi 18 kg: sesuai berarti dibayar penuh
        $this->assertEquals(27000, $items['R-BOGOR']->expected_total);
        $this->assertEquals(0, $items['R-BOGOR']->discrepancy_amount);
        $this->assertEquals(17.34, $items['R-BOGOR']->actual_weight);
        // ECO dibandingkan ke tarif UDARA; lebih murah dari kontrak tetap sesuai
        $this->assertSame('matched', $items['R-BEKASI']->audit_status);
        $this->assertEquals(8000, $items['R-BEKASI']->agreed_rate);
        // ECO tanpa tarif UDARA, padahal DARAT (min 10 kg × Rp3.000 = Rp30.000) lebih murah
        $this->assertSame('revisi_darat', $items['R-PLG']->audit_status);
        $this->assertEquals(1000, $items['R-PLG']->discrepancy_amount);
        // Tarif rute belum ada: belum terverifikasi
        $this->assertSame('missing_rate', $items['R-IDM']->audit_status);
        $this->assertEquals(50000, $invoice->fresh()->total_unverified_amount);
        // Resi yang tarifnya belum ada tidak ikut dihitung "perlu dicek" (revisi darat + berat lebih saja)
        $this->assertSame(1, $invoice->fresh()->unrecognized_count);
        $this->assertSame(2, $invoice->fresh()->discrepancy_count);
        // Seharusnya max(6 kg, min 10 kg) = 10 kg × 1.500 = 15.000
        $this->assertSame('discrepancy_weight', $items['R-BERAT']->audit_status);
        $this->assertEquals(15000, $items['R-BERAT']->discrepancy_amount);

        // Halaman detail menampilkan kolom CEK TARIF per resi
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']));
        $this->actingAs($admin);

        Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $invoice, 'pageClass' => ViewFreightInvoice::class])
            ->assertCanSeeTableRecords($invoice->items)
            ->assertSee('REVISI DARAT')
            ->assertSee('TARIF BELUM ADA')
            ->filterTable('audit_status', 'revisi_darat')
            ->assertCanSeeTableRecords([$items['R-PLG']])
            ->assertCanNotSeeTableRecords([$items['R-BOGOR']]);
    }

    public function test_uploading_an_invoice_only_needs_the_expedition_and_file(): void
    {
        Queue::fake();
        Storage::fake('local');
        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        foreach (['ViewAny:FreightInvoice', 'View:FreightInvoice', 'Create:FreightInvoice'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        Livewire::test(CreateFreightInvoice::class)
            ->fillForm([
                'expedition_id' => $this->expedition->id,
                // Pilihan kota asal diambil dari Tarif Kontrak ekspedisi itu (seeder J&T: CIREBON & BANDUNG)
                'origin_city' => ['CIREBON'],
                'invoice_file' => UploadedFile::fake()->create('PT. Satu Media Indonesia September 2026 - 21 Express.xlsx', 50, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        // Nomor invoice kosong: diambil dari nama file
        $invoice = FreightInvoice::sole();
        $this->assertSame('PT. Satu Media Indonesia September 2026 - 21 Express', $invoice->invoice_number);
        $this->assertSame('CIREBON', $invoice->origin_city);
        $this->assertSame(now()->toDateString(), $invoice->invoice_date->toDateString());
        Queue::assertPushed(ProcessFreightReconciliationJob::class);
    }

    public function test_admin_approves_a_special_agreement_manually(): void
    {
        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-CHARTER',
            'invoice_date' => now(),
            'status' => 'processing',
        ]);
        $rows = [[
            'no_resi_awb' => '100239850235', 'no_sj' => '', 'origin_depo' => '', 'destination_city' => 'CIREBON',
            'billed_weight' => 4285.0, 'billed_rate' => 2900.0, 'billed_insurance' => 0.0, 'billed_total' => 12426500.0,
        ]];
        $service = new FreightReconciliationService;
        $item = $service->reconcile($invoice, $rows)->items->sole();
        $this->assertEquals(12426500, $invoice->fresh()->total_unverified_amount);

        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'Update:FreightInvoice', 'guard_name' => 'web']));
        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        // Charter disepakati Rp2,5 jt
        Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $invoice, 'pageClass' => ViewFreightInvoice::class])
            ->callTableAction('approveManually', $item, data: ['manual_approved_amount' => 2500000, 'manual_note' => 'Charter 2,5 jt'])
            ->assertHasNoTableActionErrors()
            ->assertSee('DISETUJUI MANUAL');

        $invoice->refresh();
        $this->assertEquals(2500000, $invoice->total_approved_amount);
        $this->assertEquals(9926500, $invoice->total_discrepancy_amount);
        $this->assertEquals(0, $invoice->total_unverified_amount);
        $this->assertSame(1, $invoice->matched_count);
        $this->assertSame($admin->id, $item->fresh()->manual_approved_by);

        // Audit ulang tidak menghapus persetujuan manual
        $service->reconcile($invoice, $rows);
        $this->assertEquals(2500000, $invoice->fresh()->total_approved_amount);
        $this->assertSame('Charter 2,5 jt', $invoice->items()->sole()->manual_note);

        Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $invoice, 'pageClass' => ViewFreightInvoice::class])
            ->callTableAction('cancelManualApproval', $invoice->items()->sole());

        $this->assertEquals(12426500, $invoice->fresh()->total_unverified_amount);
        $this->assertEquals(0, $invoice->fresh()->total_approved_amount);
    }

    public function test_reaudit_asks_for_the_origin_city(): void
    {
        Queue::fake();
        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'ViewAny:FreightInvoice', 'guard_name' => 'web']));
        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        // Invoice lama tanpa kota asal: semua tarif tidak bisa dicari
        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-TANPA-ASAL',
            'invoice_date' => now(),
            'status' => 'audited',
        ]);

        Livewire::test(ListFreightInvoices::class)
            ->callAction(TestAction::make('reAudit')->table($invoice), data: ['origin_city' => ['BANDUNG']])
            ->assertHasNoFormErrors()
            ->assertNotified('Audit Ulang Dimulai');

        $this->assertSame('BANDUNG', $invoice->fresh()->origin_city);
        Queue::assertPushed(ProcessFreightReconciliationJob::class, fn (ProcessFreightReconciliationJob $job): bool => $job->invoice->is($invoice));
    }

    public function test_detail_page_shows_the_invoice_header_and_only_the_resi_table(): void
    {
        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        foreach (['ViewAny:FreightInvoice', 'View:FreightInvoice'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-21-SEP',
            'invoice_date' => '2026-10-19',
            'origin_city' => 'JAKARTA',
            'status' => 'audited',
            'total_items_count' => 173,
            'matched_count' => 164,
            'discrepancy_count' => 3,
            'unrecognized_count' => 6,
            'total_billed_amount' => 42143250,
            'total_approved_amount' => 39996250,
            'total_discrepancy_amount' => 1881000,
            'total_unverified_amount' => 266000,
        ]);

        Livewire::test(ViewFreightInvoice::class, ['record' => $invoice->getRouteKey()])
            ->assertSee(['INV-21-SEP', $this->expedition->name, 'asal JAKARTA', '19/10/2026', 'Selesai Diaudit'])
            // Total tagihan cukup di daftar invoice dan Aksi › Penjelasan Angka
            ->assertDontSee(['Informasi Invoice', 'Ringkasan Tagihan', 'Total Ditagih', '164 resi sesuai Tarif Kontrak'])
            ->assertSeeLivewire(ItemsRelationManager::class);
    }

    public function test_explanation_menu_breaks_down_the_totals(): void
    {
        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'ViewAny:FreightInvoice', 'guard_name' => 'web']));
        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-PENJELASAN',
            'invoice_date' => now(),
            'status' => 'processing',
        ]);
        (new FreightReconciliationService)->reconcile($invoice, [[
            'no_resi_awb' => 'CHARTER-1', 'no_sj' => '', 'origin_depo' => '', 'destination_city' => 'CIREBON',
            'billed_weight' => 4285.0, 'billed_rate' => 2900.0, 'billed_insurance' => 0.0, 'billed_total' => 12426500.0,
        ]]);

        Livewire::test(ListFreightInvoices::class)
            ->mountAction(TestAction::make('explainTotals')->table($invoice))
            ->assertMountedActionModalSee(['Ditagih = Disetujui + Koreksi + Belum Terverifikasi', 'TARIF BELUM ADA', 'Rp 12.426.500', 'Tambah tarif / setujui manual']);
    }

    public function test_each_line_shows_a_short_reason(): void
    {
        $item = fn (array $attributes): FreightInvoiceItem => new FreightInvoiceItem($attributes + ['billed_insurance' => 0]);

        // ECO Jakarta → Palembang belum ada tarifnya; DARAT minimal 10 kg × Rp 3.000 = Rp 30.000
        $this->assertSame('Harusnya DARAT: 10 kg × Rp 3.000', $item(['audit_status' => 'revisi_darat', 'billed_rate' => 31000, 'agreed_rate' => 3000, 'billed_total' => 62000, 'expected_total' => 30000])->reason());
        $this->assertSame('Tarif lebih mahal Rp 500/kg dari kontrak', $item(['audit_status' => 'discrepancy_rate', 'billed_rate' => 2000, 'agreed_rate' => 1500, 'billed_total' => 20000, 'expected_total' => 15000])->reason());
        $this->assertSame('Berat harusnya 10 kg', $item(['audit_status' => 'discrepancy_weight', 'billed_rate' => 1500, 'agreed_rate' => 1500, 'billed_total' => 27000, 'expected_total' => 15000])->reason());
        $this->assertSame('Belum terverifikasi: tarif rute belum ada', $item(['audit_status' => 'missing_rate', 'billed_total' => 48000, 'expected_total' => 0])->reason());
        $this->assertSame('Disetujui manual: Charter 2,5 jt', $item(['audit_status' => 'missing_rate', 'manual_approved_at' => now(), 'manual_note' => 'Charter 2,5 jt'])->reason());

        // Yang sesuai juga diberi keterangan
        $this->assertSame('Sesuai kontrak: 14 kg × Rp 1.500', $item(['audit_status' => 'matched', 'billed_weight' => 14, 'billed_rate' => 1500, 'agreed_rate' => 1500, 'billed_total' => 21000, 'expected_total' => 21000])->reason());
        $this->assertSame('Sesuai: lebih murah dari kontrak Rp 8.000/kg', $item(['audit_status' => 'matched', 'billed_weight' => 1, 'billed_rate' => 7000, 'agreed_rate' => 8000, 'billed_total' => 7000, 'expected_total' => 7000])->reason());
        $this->assertSame('Sesuai: tidak lebih mahal dari tarif DARAT', $item(['audit_status' => 'matched', 'billed_weight' => 10, 'billed_rate' => 2500, 'agreed_rate' => 3000, 'billed_total' => 25000, 'expected_total' => 25000, 'audit_notes' => 'Tarif ECO JAKARTA → PALEMBANG belum ada di Tarif Kontrak; tagihan tidak lebih mahal dari DARAT'])->reason());
    }

    public function test_ujung_pandang_on_the_invoice_uses_the_makassar_contract_rate(): void
    {
        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-UPG-001',
            'invoice_date' => now(),
            'origin_city' => 'JAKARTA',
            'status' => 'processing',
        ]);
        ExpeditionRateCard::create([
            'expedition_id' => $this->expedition->id,
            'origin_depo' => 'JAKARTA',
            'destination_city' => 'MAKASSAR',
            'destination_district' => 'MAKASSAR',
            'service_type' => 'DARAT',
            'rate_per_kg' => 7000,
            'min_kg' => 50,
            'is_active' => true,
        ]);

        $result = (new FreightReconciliationService)->reconcile($invoice, [[
            'no_resi_awb' => '100239896516',
            'destination_city' => 'UJUNG PANDANG',
            'service_type' => 'DARAT',
            'billed_weight' => 30.0,
            'billed_rate' => 7000.0,
            'billed_total' => 210000.0,
        ]]);

        $item = $result->items->sole();
        $this->assertSame('matched', $item->audit_status);
        $this->assertEquals(7000, $item->agreed_rate);
        $this->assertSame('Sesuai kontrak: 30 kg × Rp 7.000', $item->reason());
    }

    public function test_duplicate_kota_columns_and_koli_fallback_are_parsed_correctly(): void
    {
        $path = $this->invoiceFile([
            ['TANGGAL', 'NO. RESI', 'PENERIMA', 'KOTA', 'PENGIRIM', 'KOTA', 'KOLI', 'BIAYA'],
            ['2026-09-02', '880', 'RASYA', 'PARAKAN', 'MEDIA SELULAR INDONESIA', 'SEMARANG', 1, 50000],
            ['2026-09-05', '885', 'CENTRA NUSA', 'SALATIGA', 'CV. TOP', 'SEMARANG', 2, 100000],
        ]);

        try {
            $rows = (new FreightReconciliationService)->parseInvoiceFile($path);

            $this->assertCount(2, $rows);
            $this->assertSame('SEMARANG', $rows[0]['origin_depo']);
            $this->assertSame('PARAKAN', $rows[0]['destination_city']);
            $this->assertSame(1.0, $rows[0]['billed_weight']);
            $this->assertSame(50000.0, $rows[0]['billed_total']);

            $this->assertSame('SEMARANG', $rows[1]['origin_depo']);
            $this->assertSame('SALATIGA', $rows[1]['destination_city']);
            $this->assertSame(2.0, $rows[1]['billed_weight']);
            $this->assertSame(100000.0, $rows[1]['billed_total']);
        } finally {
            @unlink($path);
        }
    }

    public function test_jnt_waybill_format_and_insurance_reason_are_parsed_and_matched(): void
    {
        ExpeditionRateCard::create([
            'expedition_id' => $this->expedition->id,
            'origin_depo' => 'CIREBON',
            'destination_city' => 'GARAWANGI',
            'service_type' => 'DARAT',
            'rate_per_kg' => 3000,
            'min_kg' => 1,
            'is_active' => true,
        ]);

        $path = $this->invoiceFile([
            ['STATEMENT PP PM REG CV.TOP SELULAR'],
            ['PERIODE OKTOBER 2026'],
            ['No', 'Tanggal Pengiriman', 'No. Waybill', 'Tempat Tujuan', 'Berat ', 'Biaya Asuransi', 'Total Biaya', 'Total Tagihan', 'Layanan', 'Nomor SJ'],
            [1, '2026-10-02', '1364424429', 'GARAWANGI', 3, 21056, 51056, 30056, 'EZ', '2610000063'],
        ]);

        try {
            $service = new FreightReconciliationService;
            $rows = $service->parseInvoiceFile($path);
            $this->assertCount(1, $rows);
            $this->assertSame('1364424429', $rows[0]['no_resi_awb']);

            $invoice = FreightInvoice::create([
                'expedition_id' => $this->expedition->id,
                'invoice_number' => 'INV-JNT-TEST',
                'invoice_date' => now(),
                'origin_city' => 'CIREBON',
                'status' => 'processing',
            ]);

            $result = $service->reconcile($invoice, $rows);
            $item = $result->items->sole();

            $this->assertSame('matched', $item->audit_status);
            $this->assertEquals(3000, $item->billed_rate);
            $this->assertSame('Sesuai kontrak: 3 kg × Rp 3.000 + asuransi Rp 21.056', $item->reason());
        } finally {
            @unlink($path);
        }
    }

    public function test_invoice_counts_a_sale_and_its_tax_inclusive_sheet_copy_once(): void
    {
        $data = [
            'kode_gudang' => 'GMCRB', 'target_sheet' => 'CIREBON', 'no_sj' => '2610000407',
            'no_resi_awb' => '1364514633', 'badan_usaha' => 'CV. TOP SELULAR',
            'tujuan_dealer' => 'ABADI JAYA', 'tanggal_kirim' => '2026-10-11',
        ];
        CsaShipment::create([...$data, 'source' => CsaShipment::SOURCE_SPREADSHEET, 'total_nominal_sj' => 1110000, 'berat' => 2]);
        $sale = CsaShipment::create([...$data, 'source' => CsaShipment::SOURCE_CSA, 'total_nominal_sj' => 1000000]);
        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id, 'invoice_number' => 'INV-SJ-0407',
            'invoice_date' => now(), 'origin_city' => 'CIREBON', 'status' => 'processing',
        ]);

        $result = app(FreightReconciliationService::class)->reconcile($invoice, [[
            'no_resi_awb' => '1364514633', 'destination_city' => 'INDRAMAYU',
            'service_type' => 'EZ', 'billed_weight' => 2, 'billed_rate' => 8000, 'billed_total' => 16000,
        ]]);

        $item = $result->items->sole();
        $this->assertSame($sale->id, $item->csa_shipment_id);
        $this->assertSame(1000000.0, (float) $item->shipment_nominal_sj);
        $this->assertSame(2.0, (float) $item->shipment_weight);
    }

    public function test_reconciliation_enriches_items_from_data_pengiriman_by_resi_and_checks_warehouse_weight(): void
    {
        // Dua SJ digabung dalam 1 resi (plus 1 baris duplikat identik yang tidak boleh terhitung ganda)
        $s1 = CsaShipment::create([
            'source' => CsaShipment::SOURCE_SPREADSHEET,
            'kode_gudang' => 'GMCRB',
            'nama_gudang' => 'GUDANG CIREBON',
            'no_sj' => '2610000406',
            'no_resi_awb' => '1364514632',
            'badan_usaha' => 'CV. TOP SELULAR',
            'reff_note' => 'REALME - DP CIREBON',
            'brand' => 'REALME',
            'total_nominal_sj' => 10000000,
            'berat' => 2.0,
            'nama_ekspedisi' => 'J&T EXPRESS',
            'target_sheet' => 'CIREBON',
        ]);
        CsaShipment::create([
            'source' => CsaShipment::SOURCE_SPREADSHEET,
            'kode_gudang' => 'GMCRB',
            'nama_gudang' => 'GUDANG CIREBON',
            'no_sj' => '2610000406',
            'no_resi_awb' => '1364514632',
            'badan_usaha' => 'CV. TOP SELULAR',
            'reff_note' => 'REALME - DP CIREBON',
            'brand' => 'REALME',
            'total_nominal_sj' => 10000000,
            'berat' => 2.0,
            'nama_ekspedisi' => 'J&T EXPRESS',
            'target_sheet' => 'CIREBON',
        ]);
        CsaShipment::create([
            'source' => CsaShipment::SOURCE_SPREADSHEET,
            'kode_gudang' => 'GMCRB',
            'nama_gudang' => 'GUDANG CIREBON',
            'no_sj' => '2610000450',
            'no_resi_awb' => '1364514632',
            'badan_usaha' => 'CV. TOP SELULAR',
            'reff_note' => 'REALME - DP CIREBON',
            'brand' => 'REALME',
            'total_nominal_sj' => 12723000,
            'berat' => 3.0,
            'nama_ekspedisi' => 'J&T EXPRESS',
            'target_sheet' => 'CIREBON',
        ]);

        // Satu resi dengan selisih berat (gudang 2 kg, ditagih ekspedisi 5 kg)
        CsaShipment::create([
            'source' => CsaShipment::SOURCE_SPREADSHEET,
            'kode_gudang' => 'GMCRB',
            'nama_gudang' => 'GUDANG CIREBON',
            'no_sj' => '2610000999',
            'no_resi_awb' => '1364999999',
            'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA',
            'reff_note' => 'IT - CIREBON',
            'brand' => 'ITEL',
            'total_nominal_sj' => 8000000,
            'berat' => 2.0,
            'nama_ekspedisi' => 'J&T',
            'target_sheet' => 'CIREBON',
        ]);

        // Resi placeholder '-' di Data Pengiriman tidak boleh ikut cocok
        CsaShipment::create([
            'source' => CsaShipment::SOURCE_SPREADSHEET,
            'kode_gudang' => 'GMCRB',
            'nama_gudang' => 'GUDANG CIREBON',
            'no_sj' => '2610008888',
            'no_resi_awb' => '-',
            'badan_usaha' => 'SHOULD NOT MATCH',
            'target_sheet' => 'CIREBON',
        ]);

        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-SHIP-001',
            'invoice_date' => now(),
            'origin_city' => 'CIREBON',
            'status' => 'processing',
        ]);

        $result = (new FreightReconciliationService)->reconcile($invoice, [
            [
                'no_resi_awb' => '1364514632',
                'destination_city' => 'INDRAMAYU',
                'service_type' => 'EZ',
                'billed_weight' => 5.0,
                'billed_rate' => 8000.0,
                'billed_total' => 40000.0,
            ],
            [
                'no_resi_awb' => '1364999999',
                'destination_city' => 'INDRAMAYU',
                'service_type' => 'EZ',
                'billed_weight' => 5.0,
                'billed_rate' => 8000.0,
                'billed_total' => 40000.0,
            ],
            [
                'no_resi_awb' => '-',
                'destination_city' => 'INDRAMAYU',
                'service_type' => 'EZ',
                'billed_weight' => 1.0,
                'billed_rate' => 8000.0,
                'billed_total' => 8000.0,
            ],
        ]);

        $items = $result->items->keyBy('no_resi_awb');

        $first = $items->get('1364514632');
        $this->assertSame($s1->id, $first->csa_shipment_id);
        $this->assertSame('matched', $first->shipment_match_status);
        $this->assertSame('resi', $first->shipment_matched_by);
        $this->assertSame('2610000406, 2610000450', $first->no_sj);
        $this->assertSame('CV. TOP SELULAR', $first->shipment_badan_usaha);
        $this->assertSame('REALME - DP CIREBON', $first->shipment_reff_note);
        $this->assertSame('REALME', $first->shipment_brand);
        $this->assertEquals(22723000.0, (float) $first->shipment_nominal_sj);
        $this->assertEquals(5.0, (float) $first->shipment_weight);

        $second = $items->get('1364999999');
        $this->assertSame('weight_mismatch', $second->shipment_match_status);
        $this->assertEquals(2.0, (float) $second->shipment_weight);
        $this->assertStringContainsString('Berat vs Data Pengiriman', $second->audit_notes);

        $placeholder = $items->get('-');
        $this->assertNull($placeholder->csa_shipment_id);
        $this->assertSame('unmatched', $placeholder->shipment_match_status);

        $summary = ExplainTotalsAction::shipmentSummary($result);
        $this->assertSame(['matched' => 1, 'weight_mismatch' => 1, 'expedition_mismatch' => 0, 'unmatched' => 1], $summary);

        $breakdown = ExplainTotalsAction::companyBreakdown($result);
        $this->assertCount(3, $breakdown);
    }

    public function test_sj_fallback_does_not_link_wrong_depo_when_sj_number_collides(): void
    {
        // Nomor SJ sama dipakai di depo BANDUNG (bukan CIREBON)
        CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA,
            'kode_gudang' => 'GMBDG',
            'nama_gudang' => 'GUDANG BANDUNG',
            'no_sj' => '2610000063',
            'no_resi_awb' => null,
            'badan_usaha' => 'PT Media Selular Indonesia',
            'reff_note' => 'IT-BANDUNG',
            'brand' => 'ITEL',
            'total_nominal_sj' => 4291891,
            'target_sheet' => 'BANDUNG',
        ]);

        // Nomor SJ sama di depo CIREBON (yang benar)
        $cirebon = CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA,
            'kode_gudang' => 'GMCRB',
            'nama_gudang' => 'GUDANG CIREBON',
            'no_sj' => '2610000063',
            'no_resi_awb' => null,
            'badan_usaha' => 'CV. TOP SELULAR',
            'reff_note' => 'REALME - DP CIREBON',
            'brand' => 'REALME',
            'total_nominal_sj' => 11686000,
            'berat' => 3.0,
            'target_sheet' => 'CIREBON',
        ]);

        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-SJ-DISAMBIGUATE',
            'invoice_date' => now(),
            'origin_city' => 'CIREBON',
            'status' => 'processing',
        ]);

        $result = (new FreightReconciliationService)->reconcile($invoice, [[
            'no_resi_awb' => '1364424429',
            'no_sj' => '2610000063',
            'destination_city' => 'INDRAMAYU',
            'billed_weight' => 3.0,
            'billed_rate' => 8000.0,
            'billed_total' => 24000.0,
        ]]);

        $item = $result->items->sole();
        $this->assertSame($cirebon->id, $item->csa_shipment_id);
        $this->assertSame('sj', $item->shipment_matched_by);
        $this->assertSame('CV. TOP SELULAR', $item->shipment_badan_usaha);
        $this->assertEquals(11686000.0, (float) $item->shipment_nominal_sj);
    }

    public function test_detects_expedition_mismatch_when_warehouse_records_different_carrier(): void
    {
        // Di gudang dicatat dikirim via KARYA MANDIRI
        $shipment = CsaShipment::create([
            'source' => CsaShipment::SOURCE_SPREADSHEET,
            'kode_gudang' => 'GMCRB',
            'nama_gudang' => 'GUDANG CIREBON',
            'no_sj' => '2610007777',
            'no_resi_awb' => '9999123456',
            'badan_usaha' => 'CV. TOP SELULAR',
            'reff_note' => 'REALME - DP CIREBON',
            'brand' => 'REALME',
            'total_nominal_sj' => 5000000,
            'berat' => 3.0,
            'nama_ekspedisi' => 'KARYA MANDIRI',
            'target_sheet' => 'CIREBON',
        ]);

        // Ditagih oleh invoice J&T Express
        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-JNT-MISMATCH',
            'invoice_date' => now(),
            'origin_city' => 'CIREBON',
            'status' => 'processing',
        ]);

        $result = (new FreightReconciliationService)->reconcile($invoice, [[
            'no_resi_awb' => '9999123456',
            'destination_city' => 'INDRAMAYU',
            'service_type' => 'EZ',
            'billed_weight' => 3.0,
            'billed_rate' => 8000.0,
            'billed_total' => 24000.0,
        ]]);

        $item = $result->items->sole();
        $this->assertSame($shipment->id, $item->csa_shipment_id);
        $this->assertSame('expedition_mismatch', $item->shipment_match_status);
        $this->assertStringContainsString('Beda Ekspedisi', $item->audit_notes);
        $this->assertSame('BEDA EKSPEDISI', $item->shipmentMatchLabel());
        $this->assertSame('danger', $item->shipmentMatchColor());
        $this->assertStringContainsString('Perhatian: Ekspedisi di catatan gudang berbeda', $item->shipmentMatchTooltip());
    }

    public function test_smart_fallback_matches_shipment_via_date_store_and_city_when_resi_and_sj_are_not_available(): void
    {
        $kmExpedition = Expedition::create([
            'name' => 'Karya Mandiri',
            'code' => 'KM',
            'is_active' => true,
        ]);

        ExpeditionRateCard::create([
            'expedition_id' => $kmExpedition->id,
            'origin_depo' => 'SEMARANG',
            'destination_city' => 'PARAKAN',
            'service_type' => 'DARAT',
            'rate_per_kg' => 50000.0,
            'min_kg' => 1.0,
            'is_active' => true,
        ]);

        // Catatan gudang belum diisi nomor resi ekspedisi oleh admin gudang
        $shipment = CsaShipment::create([
            'source' => CsaShipment::SOURCE_SPREADSHEET,
            'kode_gudang' => 'GMSMG',
            'nama_gudang' => 'SEMARANG',
            'no_sj' => '2609000545',
            'no_resi_awb' => '',
            'tujuan_dealer' => 'CV. RASYA ACCESSORIES',
            'nama_kota' => 'PARAKAN',
            'tanggal_kirim' => '2026-09-02',
            'nama_ekspedisi' => 'KARYA MANDIRI',
            'target_sheet' => 'SEMARANG',
            'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA',
            'reff_note' => 'IT-SEMARANG',
            'total_nominal_sj' => 5000000.0,
            'berat' => 1.0,
        ]);

        // Invoice ekspedisi hanya membawa nomor tanda terima ekspedisi (880), tanpa nomor SJ
        $invoice = FreightInvoice::create([
            'expedition_id' => $kmExpedition->id,
            'invoice_number' => 'INV-KM-TEST',
            'invoice_date' => '2026-09-30',
            'origin_city' => 'SEMARANG',
            'status' => 'processing',
        ]);

        $result = (new FreightReconciliationService)->reconcile($invoice, [[
            'no_resi_awb' => '880',
            'no_sj' => '',
            'shipment_date' => '2026-09-02',
            'recipient_name' => 'RASYA',
            'destination_city' => 'PARAKAN',
            'billed_weight' => 1.0,
            'billed_rate' => 50000.0,
            'billed_total' => 50000.0,
        ]]);

        $item = $result->items->sole();

        // 1. Berhasil terhubung ke Data Pengiriman
        $this->assertSame($shipment->id, $item->csa_shipment_id);
        $this->assertSame('matched', $item->shipment_match_status);
        $this->assertSame('dealer_date', $item->shipment_matched_by);

        // 2. Nomor SJ otomatis ditarik dari Data Pengiriman ke item invoice
        $this->assertSame('2609000545', $item->no_sj);
        $this->assertStringContainsString('Cocok via Toko [CV. RASYA ACCESSORIES]', $item->audit_notes);
        $this->assertStringContainsString('Cocok via Tanggal, Toko & Kota', $item->shipmentMatchTooltip());

        // 3. Win-win: Nomor resi ekspedisi otomatis di-backfill ke catatan pengiriman gudang
        $this->assertSame('880', $shipment->fresh()->no_resi_awb);
    }

    public function test_rax_style_deep_header_with_subheaders_and_awb_variations_are_parsed_correctly(): void
    {
        $rows = [
            ['PT. RESTU ABADI EKSPEDISI'],
            ['INVOICE'],
            ['NO. 0000/INV/RAE-BDG/KEU/IX/26'],
            ['Bandung, 30 September 2026'],
            ['Nama Customer', '', '', ': CV. COMPLETE SELULAR'],
            ['Alamat', '', '', ': Jl. Petratean No. 011'],
            ['Kota Cirebon'],
            ['NPWP', '', '', ': 31.282.101.0-426.000'],
            [], [], [], [], [], [], [], [], [], // Empty filler rows up to row 17
            ['No.', 'AWB', 'TGL', 'PENGIRIM', 'KOTA', 'PENERIMA', 'KOTA', 'KOLI', 'BERAT (Kg)', 'HARGA', 'JUMLAH'],
            ['', '', '', '', '', '', '', '', '', '1 Kg', 'Kg Minimum'],
            [1, 'IDY0262121', '2026-09-01', 'CV COMPLETE', 'CIREBON', 'SP JATIBARANG', 'JATIBARANG', 1, 8, 3300, 26400],
            [2, 'IDY0280754', '2026-09-01', 'CV COMPLETE', 'CIREBON', 'UNBOXING GS', 'JATIBARANG', 1, 3, 3300, 9900],
            ['Total', '', '', '', '', '', '', '', '', '', 36300],
            ['Ppn 1,1%', '', '', '', '', '', '', '', '', '', 399.3],
            ['Grand Total', '', '', '', '', '', '', '', '', '', 36699.3],
            ['Terbilang : # Tiga Puluh Enam Ribu #'],
        ];

        $path = $this->invoiceFile($rows);

        try {
            $service = new FreightReconciliationService;
            $items = $service->parseInvoiceFile($path);

            $this->assertCount(2, $items);
            $this->assertSame('IDY0262121', $items[0]['no_resi_awb']);
            $this->assertSame('2026-09-01', $items[0]['shipment_date']);
            $this->assertSame('CIREBON', $items[0]['origin_depo']);
            $this->assertSame('SP JATIBARANG', $items[0]['recipient_name']);
            $this->assertSame('JATIBARANG', $items[0]['destination_city']);
            $this->assertSame(8.0, $items[0]['billed_weight']);
            $this->assertSame(3300.0, $items[0]['billed_rate']);
            $this->assertSame(26400.0, $items[0]['billed_total']);

            $this->assertSame('IDY0280754', $items[1]['no_resi_awb']);
            $this->assertSame(9900.0, $items[1]['billed_total']);
        } finally {
            @unlink($path);
        }
    }

    public function test_rax_kulinari_awwy_abill_and_destination_subheaders_are_parsed(): void
    {
        $rows = [
            ['PT. RESTU ABADI EKSPEDISI'],
            ['INVOICE'],
            [], [], [], [], [], [], [], [], [], [], [], [], [], [], [],
            ['No.', 'AWWY ABILL', 'TANGGAL', 'PENGIRIM', 'TUJUAN', '', 'COLLY', 'BERAT (Kg)', 'HARGA', 'JUMLAH'],
            ['', '', '', '', 'PENERIMA', 'KOTA', '', '', 'PER KILO', ''],
            [1, '956070', '2026-09-04', 'MOMOYO TANGERANG', 'MOMOYO', 'CIREBON', 11, 196, 2000, 392000],
            ['Total', 392000],
        ];

        $path = $this->invoiceFile($rows);

        try {
            $service = new FreightReconciliationService;
            $items = $service->parseInvoiceFile($path);

            $this->assertCount(1, $items);
            $this->assertSame('956070', $items[0]['no_resi_awb']);
            $this->assertSame('2026-09-04', $items[0]['shipment_date']);
            $this->assertSame('MOMOYO', $items[0]['recipient_name']);
            $this->assertSame('CIREBON', $items[0]['destination_city']);
            $this->assertSame(196.0, $items[0]['billed_weight']);
            $this->assertSame(2000.0, $items[0]['billed_rate']);
            $this->assertSame(392000.0, $items[0]['billed_total']);
        } finally {
            @unlink($path);
        }
    }

    public function test_sentral_cargo_prefixed_destination_and_backtick_resi_are_matched_correctly(): void
    {
        $sentral = Expedition::firstOrCreate(
            ['code' => 'SENTRALCAR'],
            ['name' => 'SENTRAL CARGO', 'is_active' => true]
        );

        ExpeditionRateCard::create([
            'expedition_id' => $sentral->id,
            'origin_depo' => 'PURWOKERTO',
            'destination_city' => 'CIREBON',
            'destination_district' => 'CIREBON',
            'service_type' => 'DARAT',
            'rate_per_kg' => 4000,
            'min_kg' => 10,
            'is_active' => true,
        ]);

        $shipment = CsaShipment::create([
            'source' => CsaShipment::SOURCE_SPREADSHEET,
            'kode_gudang' => 'PWK',
            'nama_gudang' => 'PURWOKERTO',
            'target_sheet' => 'PURWOKERTO',
            'no_sj' => '2610000010',
            'no_resi_awb' => '`00740201326', // Stored with Excel backtick prefix in warehouse
            'nama_kota' => 'CIREBON',
            'tanggal_kirim' => '2026-10-09',
            'badan_usaha' => 'CV. TOP SELULAR',
            'tujuan_dealer' => 'CV TOP SELULAR CIREBON',
            'nama_ekspedisi' => 'SENTRAL CARGO',
            'berat' => 25.0,
            'qty_koli' => 5,
        ]);

        $invoice = FreightInvoice::create([
            'expedition_id' => $sentral->id,
            'invoice_number' => 'INV-SENTRAL-TEST',
            'invoice_date' => '2026-10-31',
            'origin_city' => 'PURWOKERTO',
            'status' => 'processing',
        ]);

        $service = new FreightReconciliationService;
        $result = $service->reconcile($invoice, [[
            'no_resi_awb' => '00740201326', // Clean resi from invoice
            'no_sj' => '',
            'shipment_date' => '2026-10-16',
            'origin_depo' => 'Purwokerto',
            'destination_city' => 'D-Pekalipan, Cirebon',
            'recipient_name' => 'CV TOP CIREBON',
            'billed_weight' => 25.0,
            'billed_rate' => 4000.0,
            'billed_insurance' => 196300.0,
            'billed_total' => 296300.0,
        ]]);

        $item = $result->items->sole();

        // 1. Tarif cocok ke CIREBON
        $this->assertSame('matched', $item->audit_status);
        $this->assertSame(4000.0, (float) $item->agreed_rate);
        $this->assertSame(0.0, (float) $item->discrepancy_amount);

        // 2. Terhubung ke data pengiriman gudang meskipun di database ada awalan backtick
        $this->assertSame($shipment->id, $item->csa_shipment_id);
        $this->assertSame('matched', $item->shipment_match_status);
        $this->assertSame('2610000010', $item->no_sj);
    }

    public function test_invoice_actions_export_clean_excel_files(): void
    {
        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View:FreightInvoice', 'guard_name' => 'web']));
        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        $invoice = FreightInvoice::create([
            'expedition_id' => $this->expedition->id,
            'invoice_number' => 'INV-TEST-EXP',
            'origin_depo' => 'JAKARTA',
            'invoice_date' => '2026-10-19',
            'total_items_count' => 1,
            'matched_count' => 0,
            'discrepancy_count' => 1,
            'unrecognized_count' => 0,
            'total_billed_amount' => 50000,
            'total_approved_amount' => 40000,
            'total_discrepancy_amount' => 10000,
            'total_unverified_amount' => 0,
        ]);

        $invoice->items()->create([
            'no_resi_awb' => '00740201326',
            'no_sj' => '2609000545',
            'shipment_nominal_sj' => 52404000,
            'origin_depo' => 'JAKARTA',
            'destination_city' => 'BANDUNG',
            'service_type' => 'DARAT',
            'billed_weight' => 10,
            'actual_weight' => 10,
            'shipment_weight' => 10,
            'weight_discrepancy' => 0,
            'billed_rate' => 5000,
            'agreed_rate' => 4000,
            'billed_insurance' => 0,
            'billed_total' => 50000,
            'discrepancy_amount' => 10000,
            'audit_status' => 'discrepancy_rate',
        ]);

        $exporter = new FreightReconciliationExporter;

        // 1. Full Reconciliation Export (.xlsx)
        $response = $exporter->downloadFull($invoice);
        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertStringContainsString('Hasil_Rekonsiliasi_INV-TEST-EXP.xlsx', (string) $response->headers->get('content-disposition'));

        ob_start();
        $response->sendContent();
        $content = (string) ob_get_clean();
        $this->assertSame('504b0304', bin2hex(substr($content, 0, 4)));

        $temp = tempnam(sys_get_temp_dir(), 'rec_full_');
        file_put_contents($temp, $content);
        $sheet = IOFactory::load($temp)->getActiveSheet();
        $this->assertSame('00740201326', $sheet->getCell('B2')->getValue());
        $this->assertSame('2609000545', $sheet->getCell('C2')->getValue());
        @unlink($temp);

        // 2. Dispute Export (.xlsx)
        $disputeResponse = $exporter->downloadDispute($invoice);
        $this->assertInstanceOf(StreamedResponse::class, $disputeResponse);
        $this->assertStringContainsString('Berita_Acara_Koreksi_Tagihan_INV-TEST-EXP.xlsx', (string) $disputeResponse->headers->get('content-disposition'));

        ob_start();
        $disputeResponse->sendContent();
        $disputeContent = (string) ob_get_clean();
        $this->assertSame('504b0304', bin2hex(substr($disputeContent, 0, 4)));

        $tempDispute = tempnam(sys_get_temp_dir(), 'rec_disp_');
        file_put_contents($tempDispute, $disputeContent);
        $sheetDispute = IOFactory::load($tempDispute)->getActiveSheet();
        $this->assertSame('00740201326', $sheetDispute->getCell('B2')->getValue());
        $this->assertSame('2609000545', $sheetDispute->getCell('C2')->getValue());
        @unlink($tempDispute);
    }

    public function test_sentral_cargo_separate_insurance_and_rax_flat_under_min_kg_and_doc_and_csv_subheader(): void
    {
        $sentral = Expedition::create(['name' => 'SENTRAL CARGO', 'code' => 'SENTRAL', 'is_active' => true]);
        ExpeditionRateCard::create([
            'expedition_id' => $sentral->id,
            'origin_depo' => 'PURWOKERTO',
            'destination_city' => 'CIREBON',
            'service_type' => 'DARAT',
            'rate_per_kg' => 4000,
            'min_kg' => 10,
            'is_active' => true,
        ]);

        $sentralInvoice = FreightInvoice::create([
            'expedition_id' => $sentral->id,
            'invoice_number' => '00863411',
            'invoice_date' => '2026-10-31',
            'origin_city' => 'PURWOKERTO',
            'status' => 'processing',
        ]);

        $service = new FreightReconciliationService;
        $sentralResult = $service->reconcile($sentralInvoice, [[
            'no_resi_awb' => '00740201326',
            'origin_depo' => 'Purwokerto',
            'destination_city' => 'D-Pekalipan, Cirebon',
            'billed_weight' => 25.0,
            'billed_rate' => 4000.0,
            'billed_insurance' => 196300.0,
            'billed_total' => 100000.0,
        ]]);

        $sentralItem = $sentralResult->items->sole();
        $this->assertSame('matched', $sentralItem->audit_status);
        $this->assertEquals(296300.0, (float) $sentralItem->billed_total);
        $this->assertEquals(296300.0, (float) $sentralResult->total_approved_amount);

        // RAX: paket 2 kg flat Rp 7.000 lebih murah dari minimal kontrak (3 kg × Rp 3.300 = Rp 9.900) → tetap matched
        $rax = Expedition::firstOrCreate(['code' => 'RAX'], ['name' => 'RAX', 'is_active' => true]);
        ExpeditionRateCard::create([
            'expedition_id' => $rax->id,
            'origin_depo' => 'BANDUNG',
            'destination_city' => 'KADUNGORA',
            'service_type' => 'DARAT',
            'rate_per_kg' => 3300,
            'min_kg' => 3,
            'is_active' => true,
        ]);

        $raxInvoice = FreightInvoice::create([
            'expedition_id' => $rax->id,
            'invoice_number' => 'INV-RAX-FLAT',
            'invoice_date' => '2026-09-30',
            'origin_city' => 'BANDUNG',
            'status' => 'processing',
        ]);

        $raxResult = $service->reconcile($raxInvoice, [[
            'no_resi_awb' => 'GRT0536680',
            'origin_depo' => 'BANDUNG',
            'destination_city' => 'KADUNGORA',
            'billed_weight' => 2.0,
            'billed_rate' => 0.0,
            'billed_total' => 7000.0,
        ]]);

        $raxItem = $raxResult->items->sole();
        $this->assertSame('matched', $raxItem->audit_status);
        $this->assertEquals(0.0, (float) $raxItem->discrepancy_amount);

        // RAX CSV: subheader 2 baris (AWWY ABILL + PENERIMA/KOTA) dan berat DOC
        $csvPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('rax_momoyo_').'.csv';
        file_put_contents($csvPath, implode("\n", [
            'No.,AWWY ABILL,TANGGAL,PENGIRIM,TUJUAN,,COLLY,BERAT (Kg),HARGA,JUMLAH',
            ',,,,PENERIMA,KOTA,,,PER KILO,',
            '1,956070,2026-09-04,MOMOYO TANGERANG,MOMOYO,CIREBON,11,196,2000,392000',
            '2,BDO0071331,2026-09-28,CV COMPLETE,GUDANG TOP,BANDUNG,1,DOC,0,10000',
            ',,,,,,,,Total,402000',
        ]));

        try {
            $parsed = $service->parseInvoiceFile($csvPath);
            $this->assertCount(2, $parsed);
            $this->assertSame('956070', $parsed[0]['no_resi_awb']);
            $this->assertSame('MOMOYO', $parsed[0]['recipient_name']);
            $this->assertSame('CIREBON', $parsed[0]['destination_city']);
            $this->assertSame('BDO0071331', $parsed[1]['no_resi_awb']);
            $this->assertSame(1.0, $parsed[1]['billed_weight']);
            $this->assertSame('DOC', $parsed[1]['service_type']);
        } finally {
            @unlink($csvPath);
        }
    }

    public function test_id_express_invoice_template_parses_after_discount_total_and_skips_summary_and_void_rows(): void
    {
        $idExpress = Expedition::create(['name' => 'ID EXPRES', 'code' => 'IDX', 'is_active' => true]);

        ExpeditionRateCard::create([
            'expedition_id' => $idExpress->id,
            'origin_depo' => 'PALEMBANG',
            'destination_city' => 'PAGAR ALAM SELATAN',
            'destination_district' => 'PAGAR ALAM SELATAN',
            'service_type' => 'DARAT',
            'pricing_type' => ExpeditionRateCard::PRICING_PER_KG,
            'rate_per_kg' => 15750,
            'min_kg' => 5,
            'is_active' => true,
        ]);

        $csvPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('id_express_').'.csv';
        file_put_contents($csvPath, implode("\n", [
            'PT. iDexpress Logistik Indonesia',
            'Laporan Rekon Periode 01-31 Oktober 2026 (POD REGULER)',
            '',
            'Waybill No.,Order No.,Waybill Source,Seller Name,Shipping Time,Void Status,Item Name,Item Description,Sender,Sender Handphone,Origin Branch,Origin City,Origin Province,Recipient,Recipient Address,Destination District,Destination City,Destination Province,Real Express Type,Payment Type,Actual Weight,Calculated Weight,Standard Shipping Fee,Insurance Fee,Total Shipping Fee,COD Amount,COD Fee - Rate (%),Shipping Fee - Disc. Rate (%),Shipping Fee - After Disc.,DPP Shipping Invoice,Shipping Invoice (incl. PPn),COD Invoice (incl. PPn),Reffnote,Badan Usaha,Nomor SJ,Total Nominal SJ,Brand,Biaya Per Kg',
            'IDV9002799063988,VIPN1,VIP Customer Portal,PTMEDIASELULLARHQPC,2026-10-08 09:00:00,Not Void,barang,,PT.MSI - Depo Palembang,0857,TH ILIR BARAT I,PALEMBANG,SUMATERA SELATAN,Syifana Cell,Jl Lettu Hamid,PAGAR ALAM SELATAN,PAGAR ALAM,SUMATERA SELATAN,iDtruck,Bulanan,7,7,24500,0,24500,0,2,10,22050,22050,22050,0,DEPO PLG,MSI,SJ-IDX-01,1500000,RAPA,',
            'IDV9002193193084,VIPN2,VIP Customer Portal,PTMEDIASELULLARHQPC,2026-10-08 10:00:00,Not Void,barang,,PT.MSI - Depo Palembang,0857,TH ILIR BARAT I,PALEMBANG,SUMATERA SELATAN,Syifana Cell,Jl Lettu Hamid,PAGAR ALAM SELATAN,PAGAR ALAM,SUMATERA SELATAN,STD,Bulanan,2,2,30200,0,30200,100000,2,30,21140,21140,21140,2220,DEPO PLG,,SJ-IDX-02,800000,RAPA,',
            'IDV9009999999999,VIPN3,VIP Customer Portal,PTMEDIASELULLARHQPC,2026-10-09 10:00:00,Void,barang,,PT.MSI - Depo Palembang,0857,TH ILIR BARAT I,PALEMBANG,SUMATERA SELATAN,Batal Cell,Jl Batal,PAGAR ALAM SELATAN,PAGAR ALAM,SUMATERA SELATAN,iDtruck,Bulanan,5,5,17500,0,17500,0,0,10,15750,15750,15750,0,,,,,',
            'Summary Amount,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,',
            'COD Billing,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,',
            'COD Invoice (Incl. Ppn),14443.32,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,',
            'Shipping Invoice (Incl. Ppn),43190,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,',
        ]));

        try {
            $service = new FreightReconciliationService;
            $parsed = $service->parseInvoiceFile($csvPath);

            $this->assertCount(2, $parsed);
            $this->assertSame('IDV9002799063988', $parsed[0]['no_resi_awb']);
            $this->assertSame('PALEMBANG', $parsed[0]['origin_depo']);
            $this->assertSame('PAGAR ALAM SELATAN', $parsed[0]['destination_district']);
            $this->assertSame('PAGAR ALAM', $parsed[0]['destination_city']);
            $this->assertSame('iDtruck', $parsed[0]['service_type']);
            $this->assertSame('2026-10-08', $parsed[0]['shipment_date']);
            $this->assertSame('SYIFANA CELL', $parsed[0]['recipient_name']);
            $this->assertSame('MSI', $parsed[0]['invoice_badan_usaha']);
            $this->assertEquals(22050.0, $parsed[0]['billed_total']);
            $this->assertEquals(0.0, $parsed[0]['billed_rate']);

            // Baris kedua tanpa Badan Usaha -> fallback ke Sender
            $this->assertSame('PT.MSI - Depo Palembang', $parsed[1]['invoice_badan_usaha']);
            $this->assertEquals(21140.0, $parsed[1]['billed_total']);

            $invoice = FreightInvoice::create([
                'expedition_id' => $idExpress->id,
                'invoice_number' => 'INV-IDX-OCT-2026',
                'invoice_date' => '2026-10-31',
                'origin_city' => 'PALEMBANG',
                'status' => 'processing',
            ]);

            $result = $service->reconcile($invoice, $parsed);

            $this->assertSame(2, $result->total_items_count);
            $this->assertSame(2, $result->matched_count);
            $this->assertSame(0, $result->discrepancy_count);
            $this->assertEquals(43190.0, (float) $result->total_billed_amount);
            $this->assertEquals(43190.0, (float) $result->total_approved_amount);
            $this->assertSame('PAGAR ALAM SELATAN, PAGAR ALAM', $result->items->first()->destination_city);
        } finally {
            @unlink($csvPath);
        }
    }

    public function test_jnt_cargo_fasttrack_template_reconciles_flat_and_per_kg_tiers_and_handles_revision_sheets(): void
    {
        $jntCargo = Expedition::create(['name' => 'J&T CARGO', 'code' => 'JNTCARGO', 'is_active' => true]);

        // Dual LTL tier: flat 0–10 KG dan per_kg 10+ KG
        foreach ([
            ['JAKARTA BARAT', 'KAB BULUKUMBA', ExpeditionRateCard::PRICING_FLAT, 0, 180000],
            ['JAKARTA BARAT', 'KAB BULUKUMBA', ExpeditionRateCard::PRICING_PER_KG, 10, 9000],
            ['JAKARTA BARAT', 'KAB BOLAANG MONGONDOW', ExpeditionRateCard::PRICING_FLAT, 0, 270000],
            ['JAKARTA BARAT', 'KAB BOLAANG MONGONDOW', ExpeditionRateCard::PRICING_PER_KG, 10, 13500],
            ['JAKARTA BARAT', 'KOTA TARAKAN', ExpeditionRateCard::PRICING_FLAT, 0, 319200],
            ['JAKARTA BARAT', 'KOTA TARAKAN', ExpeditionRateCard::PRICING_PER_KG, 10, 15960],
            ['JAKARTA UTARA', 'KAB BANGGAI', ExpeditionRateCard::PRICING_FLAT, 0, 375000],
            ['JAKARTA UTARA', 'KAB BANGGAI', ExpeditionRateCard::PRICING_PER_KG, 10, 18750],
        ] as [$origin, $dest, $pricingType, $minKg, $rate]) {
            ExpeditionRateCard::create([
                'expedition_id' => $jntCargo->id,
                'origin_depo' => $origin,
                'destination_city' => $dest,
                'service_type' => 'DARAT',
                'pricing_type' => $pricingType,
                'min_kg' => $minKg,
                'rate_per_kg' => $rate,
                'is_active' => true,
            ]);
        }

        $csvPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('jnt_cargo_').'.csv';
        file_put_contents($csvPath, implode("\n", [
            ',,,,,,,,,,,,,,,,,,,,,0.002',
            ',,,,,,,,,,,,,,,,,,,,,16283.32',
            'Waybill Number,Customer Name,Customer Code,Sending time,Receipt Time,Shipping Finance Center,Sending outlets,Origin,Destination outlet,Destination,Total Quantity,Package billable weight,Price per KG,Other fee,Protection fee,Waybill freight,Total freight,Insured amount,Recipient company,Recipient Name,Recipient Detail Address,Product Type,Reffnote,Badan Usaha,Nomor SJ,Ammount,Brand,Cek Asuransi',
            '201809070195,PT SATU MEDIA INDONESIA,J006,2026-10-06 16:14:40,2026-10-20 16:36:13,DKI Jakarta,JKT174A,Jakarta Barat,KTM003A,Kab Bolaang Mongondow,4,14,13500,0,16283.32,189000,205283,8141660,AH CORP,AH PHONE,Jl Raya,FastTrack,AGENT,SMI,2610001602,8141660,RAPA,OK',
            '201819917600,PT SATU MEDIA INDONESIA,J006,2026-10-12 18:26:36,2026-10-19 10:42:19,DKI Jakarta,JKT247A,Jakarta Barat,BXW001A,Kab Bulukumba,1,4,180000,0,7896,180000,187896,3948000,ALMECCA,ALMECCA GADGET,Jl Raya,FastTrack,AGENT,SMI,2610001036,3948000,RAPA,OK',
            '201819917699,PT SATU MEDIA INDONESIA,J006,2026-10-13 18:26:36,2026-10-19 10:42:19,DKI Jakarta,JKT247A,Jakarta Barat,BXW001A,Kab Bulukumba,1,4,200000,0,5000,200000,205000,2500000,OVER,OVER CELL,Jl Raya,FastTrack,AGENT,SMI,2610001099,2500000,RAPA,OK',
            '201849765798,PT SATU MEDIA INDONESIA,J006,2026-10-28 15:52:40,,DKI Jakarta,JKT174A,Jakarta Barat,TRK002A,Kota Tarakan,4,77,15640.5,0,89910.8,1204318.5,1294229,44955400,VARIA,VARIA CELL,Jl Raya,FastTrack,AGENT,SMI,2610002274,2313520,RAPA,OK',
            ',,,,,,,,,,,,,,,TOTAL FREIGHT,1892408,,,,,,,,,,,',
            ',,,,,,,,,,,,,,,PPN 1.1%,20816,,,,,,,,,,,',
            ',,,,,,,,,,,,,,,Stamp Fee,0,,,,,,,,,,,',
            ',,,,,,,,,,,,,,,Invoice Amount,1913224,,,,,,,,,,,',
            ',,,,,,,,,,,,,,,DIFFERENT,5000,,,,,,,,,,,',
        ]));

        $xlsxPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('jnt_rev_').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($xlsxPath);
        $writer->getCurrentSheet()->setName('ALL');
        $writer->addRow(Row::fromValues(['Waybill Number', 'Customer Name', 'Origin', 'Destination outlet', 'Destination', 'Package billable weight', 'Price per KG', 'Protection fee', 'Total freight', 'Product Type']));
        $writer->addRow(Row::fromValues(['201767834281', 'PT SATU MEDIA INDONESIA', 'Jakarta Utara', 'PLW022A', 'Kab Banggai', 82, 22050, 80477.5, 1888578, 'FastTrack']));
        $writer->addRow(Row::fromValues(['', '', '', '', '', '', '', '', 'TOTAL FREIGHT', 1888578]));

        $revSheet = $writer->addNewSheetAndMakeItCurrent();
        $revSheet->setName('RV12112026');
        $writer->addRow(Row::fromValues(['Waybill Number', 'Customer Name', 'Origin', 'Destination outlet', 'Destination', 'Package billable weight', 'Price per KG', 'Protection fee', 'Total freight', 'Product Type']));
        $writer->addRow(Row::fromValues(['201767834281', 'PT SATU MEDIA INDONESIA', 'Jakarta Utara', 'PLW022A', 'Kab Banggai', 82, 18375, 80477.5, 1587227.5, 'FastTrack']));

        $notesSheet = $writer->addNewSheetAndMakeItCurrent();
        $notesSheet->setName('Sheet1');
        $writer->addRow(Row::fromValues(['Resi', 'Tujuan', 'Berat', 'Harga/kg di rekapan', 'Harga/kg di pricelist']));
        $writer->addRow(Row::fromValues(['201767834281', 'Kab Banggai', 82, 18375, 18750]));
        $writer->close();

        try {
            $service = new FreightReconciliationService;
            $parsed = $service->parseInvoiceFile($csvPath);

            $this->assertCount(4, $parsed);
            $this->assertSame('Kab Bolaang Mongondow', $parsed[0]['destination_city']);
            $this->assertEquals(13500.0, $parsed[0]['billed_rate']);
            $this->assertEquals(16283.32, $parsed[0]['billed_insurance']);
            $this->assertEquals(205283.0, $parsed[0]['billed_total']);
            $this->assertSame('SMI', $parsed[0]['invoice_badan_usaha']);
            $this->assertSame('AH PHONE', $parsed[0]['recipient_name']);

            $invoice = FreightInvoice::create([
                'expedition_id' => $jntCargo->id,
                'invoice_number' => 'INV-JNT-OCT-2026',
                'invoice_date' => '2026-10-31',
                'origin_city' => 'JAKARTA BARAT',
                'status' => 'processing',
            ]);

            $result = $service->reconcile($invoice, $parsed);
            $byResi = $result->items->keyBy('no_resi_awb');

            $this->assertSame(4, $result->total_items_count);
            $this->assertSame(3, $result->matched_count);
            $this->assertSame(1, $result->discrepancy_count);

            // 14 kg -> per_kg tier (13.500/kg)
            $this->assertSame('matched', $byResi['201809070195']->audit_status);
            $this->assertEquals(13500.0, (float) $byResi['201809070195']->agreed_rate);

            // 4 kg -> flat tier (180.000 flat) + asuransi
            $this->assertSame('matched', $byResi['201819917600']->audit_status);
            $this->assertEquals(180000.0, (float) $byResi['201819917600']->agreed_rate);
            $this->assertSame('Sesuai kontrak flat: Rp 180.000 + asuransi Rp 7.896', $byResi['201819917600']->reason());

            // 4 kg overcharged flat (200.000 vs 180.000) -> koreksi Rp 20.000
            $this->assertSame('discrepancy_rate', $byResi['201819917699']->audit_status);
            $this->assertEquals(185000.0, (float) $byResi['201819917699']->expected_total);
            $this->assertEquals(20000.0, (float) $byResi['201819917699']->discrepancy_amount);
            $this->assertSame('Ongkir flat lebih mahal dari kontrak Rp 180.000', $byResi['201819917699']->reason());

            // 77 kg lebih murah dari kontrak (15.640,5 vs 15.960)
            $this->assertSame('matched', $byResi['201849765798']->audit_status);

            // Multi-sheet XLSX: RV12112026 menggantikan ALL dan Sheet1 (Pricelist) dilewati
            $parsedXlsx = $service->parseInvoiceFile($xlsxPath);
            $this->assertCount(1, $parsedXlsx);
            $this->assertSame('201767834281', $parsedXlsx[0]['no_resi_awb']);
            $this->assertEquals(18375.0, $parsedXlsx[0]['billed_rate']);
            $this->assertEquals(1587227.5, $parsedXlsx[0]['billed_total']);
        } finally {
            @unlink($csvPath);
            @unlink($xlsxPath);
        }
    }

    public function test_multiple_origin_cities_can_be_selected_and_reconciled_for_mixed_origin_invoice(): void
    {
        Queue::fake();
        Storage::fake('local');

        $role = Role::firstOrCreate(['name' => Utils::getSuperAdminName(), 'guard_name' => 'web']);
        foreach (['ViewAny:FreightInvoice', 'View:FreightInvoice', 'Create:FreightInvoice'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $admin = User::factory()->create();
        $admin->assignRole($role);
        $this->actingAs($admin);

        // Tambahkan rute asal BANDUNG & JAKARTA pada ekspedisi test
        ExpeditionRateCard::create([
            'expedition_id' => $this->expedition->id,
            'origin_depo' => 'JAKARTA',
            'destination_city' => 'SEMARANG',
            'service_type' => 'DARAT',
            'rate_per_kg' => 3500,
            'min_kg' => 1,
            'is_active' => true,
        ]);
        ExpeditionRateCard::create([
            'expedition_id' => $this->expedition->id,
            'origin_depo' => 'BANDUNG',
            'destination_city' => 'TASIKMALAYA',
            'service_type' => 'DARAT',
            'rate_per_kg' => 2500,
            'min_kg' => 1,
            'is_active' => true,
        ]);
        ExpeditionRateCard::create([
            'expedition_id' => $this->expedition->id,
            'origin_depo' => 'JAKARTA',
            'destination_city' => 'SURABAYA',
            'service_type' => 'DARAT',
            'rate_per_kg' => 5000,
            'min_kg' => 1,
            'is_active' => true,
        ]);
        ExpeditionRateCard::create([
            'expedition_id' => $this->expedition->id,
            'origin_depo' => 'BANDUNG',
            'destination_city' => 'SURABAYA',
            'service_type' => 'DARAT',
            'rate_per_kg' => 6000,
            'min_kg' => 1,
            'is_active' => true,
        ]);

        // 1. Form Create mendukung pilih lebih dari satu kota asal
        Livewire::test(CreateFreightInvoice::class)
            ->fillForm([
                'expedition_id' => $this->expedition->id,
                'origin_city' => ['JAKARTA', 'BANDUNG'],
                'invoice_file' => UploadedFile::fake()->create('Invoice Gabungan Multi Asal.xlsx', 50, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $invoice = FreightInvoice::where('invoice_number', 'Invoice Gabungan Multi Asal')->sole();
        $this->assertSame('JAKARTA, BANDUNG', $invoice->origin_city);
        $this->assertSame(['JAKARTA', 'BANDUNG'], $invoice->originCities());

        // 2. ReauditAction juga mendukung multi-origin
        Livewire::test(ListFreightInvoices::class)
            ->callAction(TestAction::make('reAudit')->table($invoice), data: ['origin_city' => ['JAKARTA', 'BANDUNG']])
            ->assertHasNoFormErrors();

        $this->assertSame('JAKARTA, BANDUNG', $invoice->fresh()->origin_city);

        // 3. Rekonsiliasi mencocokkan masing-masing baris tanpa kolom asal terhadap seluruh kota asal yang dipilih
        $service = new FreightReconciliationService;
        $result = $service->reconcile($invoice->fresh(), [
            ['no_resi_awb' => 'MULTI-01', 'origin_depo' => '', 'destination_city' => 'SEMARANG', 'billed_weight' => 10.0, 'billed_rate' => 3500.0, 'billed_total' => 35000.0],
            ['no_resi_awb' => 'MULTI-02', 'origin_depo' => '', 'destination_city' => 'TASIKMALAYA', 'billed_weight' => 10.0, 'billed_rate' => 2500.0, 'billed_total' => 25000.0],
            ['no_resi_awb' => 'MULTI-03', 'origin_depo' => '', 'destination_city' => 'SURABAYA', 'billed_weight' => 10.0, 'billed_rate' => 6000.0, 'billed_total' => 60000.0],
            ['no_resi_awb' => 'MULTI-04', 'origin_depo' => '', 'destination_city' => 'JAYAPURA', 'billed_weight' => 10.0, 'billed_rate' => 15000.0, 'billed_total' => 150000.0],
        ]);

        $byResi = $result->items->keyBy('no_resi_awb');

        $this->assertSame(4, $result->total_items_count);
        $this->assertSame(3, $result->matched_count);
        $this->assertSame(1, $result->unrecognized_count);
        $this->assertSame(0, $result->discrepancy_count);

        $this->assertSame('JAKARTA', $byResi['MULTI-01']->origin_depo);
        $this->assertSame('matched', $byResi['MULTI-01']->audit_status);

        $this->assertSame('BANDUNG', $byResi['MULTI-02']->origin_depo);
        $this->assertSame('matched', $byResi['MULTI-02']->audit_status);

        $this->assertSame('BANDUNG', $byResi['MULTI-03']->origin_depo);
        $this->assertSame('matched', $byResi['MULTI-03']->audit_status);

        $this->assertSame('missing_rate', $byResi['MULTI-04']->audit_status);
        $this->assertStringContainsString('JAKARTA / BANDUNG → JAYAPURA', (string) $byResi['MULTI-04']->audit_notes);
    }

    /**
     * @param  list<list<mixed>>  $rows
     */
    private function invoiceFile(array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('invoice_').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);

        foreach ($rows as $values) {
            $writer->addRow(Row::fromValues($values));
        }

        $writer->close();

        return $path;
    }
}
