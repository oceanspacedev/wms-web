<?php

namespace Tests\Feature;

use App\Filament\Resources\BadanUsahas\Pages\ManageBadanUsahas;
use App\Filament\Resources\TrackingOrders\Pages\ListTrackingOrders;
use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\BadanUsahaResolver;
use App\Services\FreightReconciliationService;
use App\Services\GoogleSheetWebhookService;
use App\Services\TrackingOrderShipmentSyncService;
use App\Support\ShipmentOptions;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\ImportsCsaReports;
use Tests\TestCase;

class BadanUsahaTest extends TestCase
{
    use ImportsCsaReports, RefreshDatabase;

    public function test_spelling_variants_resolve_to_the_official_badan_usaha(): void
    {
        $resolver = app(BadanUsahaResolver::class);

        $this->assertSame('MSI', $resolver->resolve('PT. MEDIA SELULLER INDONESIA')?->kode);
        $this->assertSame('MSI', $resolver->resolve('PT Media Selular Indonesia')?->kode);
        $this->assertSame('MSI', $resolver->resolve('PT. MDIA SELULAR INDONESIA')?->kode);
        $this->assertSame('TOP', $resolver->resolve('CV . TOP')?->kode);
        $this->assertSame('TOP', $resolver->resolve('CVTOP')?->kode);
        $this->assertSame('TOP', $resolver->resolve('CV. TOP SELUALR')?->kode);
        $this->assertSame('SMI', $resolver->resolve('PT. SATU MEDIA INODNESIA')?->kode);
        $this->assertSame('MTK', $resolver->resolve('CV. MAJU TECNOLOGI')?->kode);
        // Potongan ejaan terpanjang menang
        $this->assertSame('CSN', $resolver->resolve('PT. COMPLETE SOLUSI NUSANTARA')?->kode);
        $this->assertSame('CPL', $resolver->resolve('CV.COMPLETE SELULAR')?->kode);

        $this->assertNull($resolver->resolve('BADAN USAHA'));
        $this->assertNull($resolver->resolve('PT. TIDAK TERDAFTAR'));
        $this->assertSame('', $resolver->canonicalName('BADAN USAHA'));
        $this->assertSame('PT. TIDAK TERDAFTAR', $resolver->canonicalName('pt. tidak  terdaftar'));
    }

    public function test_badan_usaha_is_inferred_from_shipment_when_the_surat_jalan_number_belongs_to_one_badan_usaha(): void
    {
        $this->shipment('2611000001', 'PT. MEDIA SELULLER INDONESIA', 'TOKO ABADI JAYA', 1500000);

        $order = TrackingOrder::create(['no_sj' => '2611000001', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000]);

        $this->assertSame($this->badanUsaha('MSI')->id, $order->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_CSA_MATCH, $order->badan_usaha_source);

        // No SJ cocok tapi dealer & nominal beda jauh: kemungkinan No SJ salah ketik, jangan ditebak
        $typo = TrackingOrder::create(['no_sj' => '2611000001', 'nama_dealer' => 'Aditya Cell', 'jumlah_value_nota' => 5000]);
        $this->assertNull($typo->badan_usaha_id);
    }

    public function test_shared_surat_jalan_number_is_resolved_by_dealer_and_nominal_or_left_empty_when_unsure(): void
    {
        $this->shipment('2610002233', 'PT. MEDIA SELULAR INDONESIA', 'LEVI CELL', 8175000);
        $this->shipment('2610002233', 'PT. SATU MEDIA INDONESIA', 'PT. PULSA PERSADA PERKASA', 4027000);

        $matching = TrackingOrder::create(['no_sj' => '2610002233', 'nama_dealer' => 'Levi Cell', 'jumlah_value_nota' => 8175000]);
        $this->assertSame($this->badanUsaha('MSI')->id, $matching->badan_usaha_id);

        $unsure = TrackingOrder::create(['no_sj' => '2610002233', 'nama_dealer' => 'Toko Lain', 'jumlah_value_nota' => 1000]);
        $this->assertNull($unsure->badan_usaha_id);
        $this->assertNull($unsure->badan_usaha_source);
    }

    /**
     * Kasus dari data produksi. Dealer dan harga harus sama-sama cocok; salah satu saja tidak cukup.
     *
     * @return array<string, array{0: string, 1: int, 2: string, 3: int, 4: bool}>
     */
    public static function dealerEvidenceCases(): array
    {
        return [
            'salah ketik satu huruf' => ['MTRA ABADI SEJAHTERA', 1500000, 'CV MITRA ABADI SEJAHTERA', 1500000, true],
            'kurir menulis nama pokoknya saja' => ['TK Tuparev', 1500000, 'TOKO TUPAREV CIREBON/TTVB', 1500000, true],
            'nama pokok hanya dua huruf' => ['ND ponsel', 1500000, 'ND PONSEL PALEMBANG', 1500000, true],
            'nama toko ditulis di belakang garis miring' => ['Ak phone', 1500000, 'PT ARTHA MULIA ENERGI/AK PHONE', 1500000, true],
            'nama toko ditulis di dalam kurung' => ['kospin sms', 1500000, 'KOP SIMPAN PINJAM SINAR MERAK ( KOSPIN SMS)', 1500000, true],
            'kata jenis usaha beda untuk toko yang sama' => ['Dewi Sri Ponsel', 1500000, 'DEWI SRI CELL', 1500000, true],
            'laporan CSA tanpa PPN' => ['Levi Cell', 8175000, 'LEVI CELL', 7364865, true],
            'nominal sama walau nama dealer lain' => ['ENDARVK', 8175000, 'OMEGA CELL', 8175000, false],
            'dealer sama tapi kurir kelebihan satu nol' => ['Erafone', 15698000, 'ERAFONE', 1569800, false],
            'dealer sama tapi nominal laporan kosong' => ['CV Trijaya Tech', 15932030, 'CV. TRIJAYA TECH', 0, false],
            'nama dealer hanya kata umum meski nominal persis' => ['TOKO CELL', 1500000, 'CELL', 1500000, false],
            'dealer sama tapi kurir tidak mengisi nominal' => ['Abadi Jaya', 0, 'TOKO ABADI JAYA', 1500000, false],
            'hanya kata jenis usaha yang sama' => ['RAFLY CELL', 1500000, 'GIBRAN CELL', 1500000, false],
            'nama pendek lain dengan kata jenis usaha yang sama' => ['Setia cell', 1500000, 'SINAR CELL', 1500000, false],
            'kata umum di tengah nama lain' => ['JAYA CELL', 1500000, 'SUMBER JAYA ABADI', 1500000, false],
            'awalan yang bukan satu kata utuh' => ['KING CELL', 1500000, 'KINGCOM ACC', 1500000, false],
            'cabang lain dari toko yang sama' => ['DAZZLE GEJAYAN', 1500000, 'DAZZLE JAKAL', 1500000, false],
        ];
    }

    #[DataProvider('dealerEvidenceCases')]
    public function test_surat_jalan_is_linked_only_when_dealer_and_price_both_match(string $courierDealer, int $courierNominal, string $shipmentDealer, int $shipmentNominal, bool $isGuessed): void
    {
        $this->shipment('2611000100', 'PT. MEDIA SELULAR INDONESIA', $shipmentDealer, $shipmentNominal);

        $order = TrackingOrder::create(['no_sj' => '2611000100', 'nama_dealer' => $courierDealer, 'jumlah_value_nota' => $courierNominal]);

        $this->assertSame($isGuessed ? $this->badanUsaha('MSI')->id : null, $order->badan_usaha_id);
        $this->assertSame($isGuessed ? 1 : 0, $order->linkedShipments()->count());
    }

    public function test_guessed_badan_usaha_is_guessed_again_when_the_surat_jalan_number_is_corrected(): void
    {
        $this->shipment('2611000301', 'CV. TOP SELULAR', 'TOKO ABADI JAYA', 1500000);
        $this->shipment('2611000302', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', 1500000);
        $order = TrackingOrder::create(['no_sj' => '2611000301', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000]);
        $this->assertSame($this->badanUsaha('TOP')->id, $order->badan_usaha_id);

        $order->update(['no_sj' => '2611000302']);

        $this->assertSame($this->badanUsaha('MSI')->id, $order->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_CSA_MATCH, $order->badan_usaha_source);
    }

    public function test_guessed_badan_usaha_is_cleared_when_the_corrected_number_has_no_shipment_data(): void
    {
        $this->shipment('2611000301', 'CV. TOP SELULAR', 'TOKO ABADI JAYA');
        $order = TrackingOrder::create(['no_sj' => '2611000301', 'nama_dealer' => 'Abadi Jaya']);

        $order->update(['no_sj' => '2611000399']);

        $this->assertNull($order->badan_usaha_id);
        $this->assertNull($order->badan_usaha_source);
    }

    public function test_badan_usaha_chosen_by_a_person_is_kept_when_the_surat_jalan_number_is_corrected(): void
    {
        $this->shipment('2611000302', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA');
        $order = TrackingOrder::create(['no_sj' => '2611000301', 'nama_dealer' => 'Abadi Jaya', 'badan_usaha_id' => $this->badanUsaha('TOP')->id]);

        $order->update(['no_sj' => '2611000302']);

        $this->assertSame($this->badanUsaha('TOP')->id, $order->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_ADMIN, $order->badan_usaha_source);
    }

    public function test_sync_only_fills_the_shipment_of_the_same_badan_usaha(): void
    {
        // Dealer sama di kedua baris: yang membedakan hanya badan usaha
        $msi = $this->shipment('2611000777', 'PT. MEDIA SELULAR INDONESIA', 'TOKO TOP', 1500000);
        $top = $this->shipment('2611000777', 'CV. TOP SELULAR', 'TOKO TOP', 1500000);

        TrackingOrder::create([
            'no_sj' => '2611000777',
            'badan_usaha_id' => $this->badanUsaha('TOP')->id,
            'nama_dealer' => 'Toko Top',
            'jumlah_value_nota' => 1500000,
            'alamat_dealer' => 'Jl. Top No. 1',
        ]);

        $this->assertNull($msi->refresh()->alamat_kirim);
        $this->assertSame('Jl. Top No. 1', $top->refresh()->alamat_kirim);
    }

    public function test_surat_jalan_without_badan_usaha_does_not_touch_shipments_of_several_badan_usaha(): void
    {
        $msi = $this->shipment('2611000888', 'PT. MEDIA SELULAR INDONESIA', null);
        $top = $this->shipment('2611000888', 'CV. TOP SELULAR', null);

        $order = TrackingOrder::create(['no_sj' => '2611000888', 'nama_dealer' => 'Siapa Ini', 'alamat_dealer' => 'Jl. Entah No. 1']);

        $this->assertNull($order->badan_usaha_id);
        $this->assertNull($msi->refresh()->alamat_kirim);
        $this->assertNull($top->refresh()->alamat_kirim);
        $this->assertSame(2, CsaShipment::query()->where('no_sj', '2611000888')->count());
    }

    public function test_surat_jalan_of_another_badan_usaha_neither_fills_nor_creates_a_shipment_row(): void
    {
        $msi = $this->shipment('2611000999', 'PT. MEDIA SELULAR INDONESIA', 'TOKO MSI');

        TrackingOrder::create([
            'no_sj' => '2611000999',
            'badan_usaha_id' => $this->badanUsaha('CPL')->id,
            'nama_dealer' => 'Toko Complete',
            'alamat_dealer' => 'Jl. Complete No. 1',
            'nama_penerima' => 'Rudi',
        ]);

        // Data Pengiriman hanya masuk dari upload laporan / input admin
        $this->assertSame(1, CsaShipment::query()->where('no_sj', '2611000999')->count());
        $this->assertNull($msi->refresh()->alamat_kirim);
        $this->assertNull($msi->status_pengiriman);
    }

    public function test_app_lists_active_badan_usaha_and_records_the_chosen_one(): void
    {
        $courier = User::factory()->create();
        $courier->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($courier, 'sanctum');
        $this->badanUsaha('DST')->update(['is_active' => false]);

        $this->getJson('/api/badan-usaha')
            ->assertOk()
            ->assertJsonCount(8, 'data')
            ->assertJsonMissing(['kode' => 'DST']);

        Storage::fake();
        $payload = [
            'no_sj' => ' SJ-2611001234 ',
            'nama_dealer' => 'Toko Baru',
            'nama_penerima' => 'Siti',
            'foto_nota_sj' => UploadedFile::fake()->image('nota.jpg'),
            'foto_penerima' => UploadedFile::fake()->image('penerima.jpg'),
        ];

        $this->postJson('/api/tracking-orders', [...$payload, 'badan_usaha_id' => $this->badanUsaha('DST')->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('badan_usaha_id');

        $this->postJson('/api/tracking-orders', [...$payload, 'badan_usaha_id' => $this->badanUsaha('SMI')->id])
            ->assertCreated()
            ->assertJsonPath('data.badan_usaha', 'PT. SATU MEDIA INDONESIA');

        $order = TrackingOrder::query()->sole();
        $this->assertSame(BadanUsaha::SOURCE_APP, $order->badan_usaha_source);
        // No SJ dirapikan, ketikan kurir tetap tersimpan, nama file foto memakai nomor yang sudah rapi
        $this->assertSame('2611001234', $order->no_sj);
        $this->assertSame('SJ-2611001234', $order->no_sj_input);
        $this->assertStringContainsString('2611001234', $order->foto_nota_sj);
        $this->assertStringNotContainsString('SJ-', $order->foto_nota_sj);
    }

    public function test_admin_manages_badan_usaha_and_used_ones_cannot_be_deleted(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(ManageBadanUsahas::class)
            ->callAction('create', data: ['kode' => ' abc ', 'nama' => 'pt. abadi  cell', 'aliases' => ['abadi cel', 'ABADI CEL']])
            ->assertHasNoFormErrors();

        $abadi = BadanUsaha::query()->where('kode', 'ABC')->sole();
        $this->assertSame('PT. ABADI CELL', $abadi->nama);
        $this->assertSame(['ABADI CEL'], $abadi->aliases);
        $this->assertSame('ABC', app(BadanUsahaResolver::class)->resolve('CV Abadi Celular')?->kode);

        $used = $this->badanUsaha('MSI');
        TrackingOrder::create(['no_sj' => 'SJ-1', 'badan_usaha_id' => $used->id]);

        Livewire::test(ManageBadanUsahas::class)
            ->assertActionHidden(TestAction::make('delete')->table($used))
            ->callAction(TestAction::make('delete')->table($abadi));

        $this->assertModelMissing($abadi);
        $this->assertFalse($used->delete());
    }

    public function test_sync_all_guesses_badan_usaha_of_old_surat_jalan_before_filling_shipments(): void
    {
        $order = TrackingOrder::withoutEvents(fn (): TrackingOrder => TrackingOrder::create(['no_sj' => '2611005555', 'nama_dealer' => 'Toko Lama', 'jumlah_value_nota' => 1500000, 'alamat_dealer' => 'Jl. Lama No. 5']));
        // Masuk lewat proses massal (seperti upload), jadi belum dicocokkan per baris
        $shipment = CsaShipment::bulkWrite(fn (): CsaShipment => $this->shipment('2611005555', 'CV. TOP SELLULAR', 'TOKO LAMA', 1500000));
        $this->assertNull($order->refresh()->badan_usaha_id);

        $stats = app(TrackingOrderShipmentSyncService::class)->syncAll();

        $this->assertSame(['linked' => 1, 'unlinked' => 0, 'guessed' => 1], $stats);
        $this->assertSame($order->id, $shipment->refresh()->tracking_order_id);
        $this->assertSame(CsaShipment::LINK_AUTO, $shipment->link_source);
        $this->assertSame($this->badanUsaha('TOP')->id, $order->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_CSA_MATCH, $order->badan_usaha_source);
        $this->assertSame('Jl. Lama No. 5', $shipment->refresh()->alamat_kirim);
    }

    public function test_branch_sync_preserves_other_branches_and_considers_competing_companies_outside_the_branch(): void
    {
        $outside = $this->shipment('2611005556', 'CV . TOP', 'TOKO LAMA', 1500000);
        $outside->update(['target_sheet' => 'BANDUNG']);
        $data = ['nama_dealer' => 'Toko Lama', 'jumlah_value_nota' => 1500000];
        $bandungOrder = TrackingOrder::create([...$data, 'no_sj' => $outside->no_sj]);

        $local = $this->shipment('2611005557', 'CV . TOP', 'TOKO LAMA', 1500000);
        $other = $this->shipment('2611005557', 'PT. MEDIA SELULAR INDONESIA', 'TOKO LAMA', 1500000);
        $other->update(['target_sheet' => 'BANDUNG']);
        $ambiguous = TrackingOrder::create([...$data, 'no_sj' => $local->no_sj]);

        app(TrackingOrderShipmentSyncService::class)->syncAll('CIREBON');

        $this->assertSame($this->badanUsaha('TOP')->id, $bandungOrder->refresh()->badan_usaha_id);
        $this->assertSame($bandungOrder->id, $outside->refresh()->tracking_order_id);
        $this->assertNull($ambiguous->refresh()->badan_usaha_id);
        $this->assertNull($local->refresh()->tracking_order_id);
        $this->assertNull($other->refresh()->tracking_order_id);
    }

    public function test_sync_all_does_not_run_a_query_per_surat_jalan_without_badan_usaha(): void
    {
        foreach (range(1, 10) as $number) {
            TrackingOrder::create(['no_sj' => '26110077'.str_pad((string) $number, 2, '0', STR_PAD_LEFT), 'nama_dealer' => 'Toko Tanpa Laporan']);
        }
        DB::enableQueryLog();

        app(TrackingOrderShipmentSyncService::class)->syncAll();

        $this->assertLessThan(10, count(DB::getQueryLog()));
    }

    public function test_surat_jalan_is_never_linked_without_a_known_badan_usaha_on_both_sides(): void
    {
        $withBadanUsaha = $this->shipment('2611006666', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', 1500000);
        $withoutBadanUsaha = $this->shipment('2611006667', 'PT. EJAAN ANEH', 'TOKO ABADI JAYA', 1500000);

        // Dealer & nominal beda jauh: No SJ kemungkinan salah ketik, badan usaha tidak ditebak
        $typo = TrackingOrder::create(['no_sj' => '2611006666', 'nama_dealer' => 'Aditya Cell', 'jumlah_value_nota' => 5000, 'alamat_dealer' => 'Jl. Salah No. 1']);
        // Dealer & harga cocok, tapi badan usaha baris laporan tidak dikenal master: tidak bisa dipastikan sama
        TrackingOrder::create(['no_sj' => '2611006667', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000, 'alamat_dealer' => 'Jl. Benar No. 2']);
        app(TrackingOrderShipmentSyncService::class)->syncNoSj(['2611006666', '2611006667']);

        $this->assertNull($typo->refresh()->badan_usaha_id);
        $this->assertNull($withBadanUsaha->refresh()->alamat_kirim);
        $this->assertNull($withoutBadanUsaha->refresh()->alamat_kirim);
        $this->assertSame([], TrackingOrder::query()->matchStatus(TrackingOrder::MATCH_MATCHED)->pluck('id')->all());
    }

    public function test_shipment_keeps_the_badan_usaha_id_of_its_free_text_spelling(): void
    {
        $shipment = $this->shipment('2611000900', 'PT. MEDIA SELULLER INDONESIA', 'TOKO A');
        $this->assertSame($this->badanUsaha('MSI')->id, $shipment->badan_usaha_id);

        $shipment->update(['badan_usaha' => 'CV . TOP']);
        $this->assertSame($this->badanUsaha('TOP')->id, $shipment->badan_usaha_id);

        // Ejaan yang belum dikenal baru terisi setelah aliasnya ditambahkan di master
        $unknown = $this->shipment('2611000901', 'PT. EJAAN ANEH', 'TOKO B');
        $this->assertNull($unknown->badan_usaha_id);

        $msi = $this->badanUsaha('MSI');
        $msi->update(['aliases' => [...$msi->aliases, 'EJAAN ANEH']]);
        $this->assertSame($msi->id, $unknown->refresh()->badan_usaha_id);
    }

    public function test_csa_report_with_another_spelling_updates_the_same_shipment_instead_of_adding_a_row(): void
    {
        $this->importCsaReport([['no_sj' => '2611000950', 'badan_usaha' => 'CV. TOP SELULAR', 'total_nominal_sj' => 1000]]);
        $this->importCsaReport([['no_sj' => '2611000950', 'badan_usaha' => 'CV TOP SELLULAR', 'total_nominal_sj' => 2000]]);
        // No SJ sama di badan usaha lain tetap baris sendiri
        $this->importCsaReport([['no_sj' => '2611000950', 'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA', 'total_nominal_sj' => 3000]]);

        $rows = CsaShipment::query()->where('no_sj', '2611000950')->orderBy('id')->get();

        $this->assertCount(2, $rows);
        $this->assertSame($this->badanUsaha('TOP')->id, $rows[0]->badan_usaha_id);
        $this->assertEquals(2000, $rows[0]->total_nominal_sj);
        $this->assertSame($this->badanUsaha('MSI')->id, $rows[1]->badan_usaha_id);
    }

    public function test_freight_invoice_matches_shipment_badan_usaha_through_the_master(): void
    {
        $service = app(FreightReconciliationService::class);
        $matches = fn (string $invoiceBadanUsaha, CsaShipment $shipment): bool => (fn (): bool => $this->shipmentMatchesContext($shipment, null, ['invoice_badan_usaha' => $invoiceBadanUsaha], null))->call($service);

        $top = $this->shipment('2611000960', 'CV. TOP SELULAR', 'TOKO A');

        $this->assertTrue($matches('CV TOP SELLULAR', $top));
        // Teks "COMPLETE SELULAR" terkandung dalam "CV. COMPLETE SELULAR INDONESIA" dsb., tapi badan usaha beda tetap beda
        $this->assertFalse($matches('PT. MEDIA SELULAR INDONESIA', $top));
        $this->assertFalse($matches('PT. COMPLETE SOLUSI NUSANTARA', $this->shipment('2611000961', 'CV. COMPLETE SELULAR', 'TOKO B')));
        // Ejaan yang belum dikenal master tetap dicocokkan sebagai teks
        $this->assertTrue($matches('PT ABADI', $this->shipment('2611000962', 'PT. ABADI JAYA', 'TOKO C')));
    }

    public function test_google_sheet_receives_the_badan_usaha_spelling_of_its_tab_dropdown(): void
    {
        $service = new GoogleSheetWebhookService('https://example.test/webhook');
        $badanUsahaCell = fn (string $badanUsaha, string $tab): string => $service->transformShipmentToRow(
            $this->shipment('2611000970', $badanUsaha, 'TOKO A')->forceFill(['target_sheet' => $tab]),
        )[2];

        $this->assertSame('PT. MEDIA SELULAR INDONESIA', $badanUsahaCell('PT MEDIA SELULLER INDONESIA', 'CIREBON'));
        // Dropdown CIREBON hanya punya ejaan "TECNOLOGI"
        $this->assertSame('CV. MAJU TECNOLOGI', $badanUsahaCell('CV MAJU TEKNOLOGI', 'CIREBON'));
        // Tab tanpa ejaan itu di dropdown: nama master
        $this->assertSame('CV. MAJU TEKNOLOGI', $badanUsahaCell('CV MAJU TECNOLOGI', 'TAB BARU'));
        $this->assertSame('PT. EJAAN ANEH', $badanUsahaCell('PT. EJAAN ANEH', 'CIREBON'));
    }

    public function test_data_pengiriman_badan_usaha_options_come_from_the_active_master(): void
    {
        BadanUsaha::factory()->create(['kode' => 'BARU', 'nama' => 'PT. BADAN USAHA BARU']);
        $this->badanUsaha('DST')->update(['is_active' => false]);

        $options = array_values(ShipmentOptions::badanUsaha('CIREBON'));

        $this->assertContains('PT. BADAN USAHA BARU', $options);
        $this->assertNotContains('PT. DATA SELULAR TEKNOLOGI', $options);
        $this->assertNotContains('CV. MAJU TECNOLOGI', $options);
        // Badan usaha yang biasa dipakai cabang ini di urutan atas
        $this->assertSame('PT. MEDIA SELULAR INDONESIA', $options[0]);
        // Nilai lama tetap muncul saat diedit walau tidak aktif
        $this->assertContains('PT. DATA SELULAR TEKNOLOGI', ShipmentOptions::badanUsaha('CIREBON', 'PT. DATA SELULAR TEKNOLOGI'));
    }

    public function test_editing_a_shipment_row_pairs_its_surat_jalan_again(): void
    {
        $order = TrackingOrder::create(['no_sj' => '2611005600', 'nama_dealer' => 'Toko Sentosa', 'alamat_dealer' => 'Jl. Sentosa No. 1', 'jumlah_value_nota' => 500000]);
        // Admin salah ketik No SJ di Data Pengiriman: surat jalan belum punya pasangan
        $shipment = $this->shipment('2611005609', 'CV. TOP SELULAR', 'TOKO SENTOSA', 500000);
        $this->assertNull($order->refresh()->badan_usaha_id);

        $shipment->update(['no_sj' => '2611005600']);

        $this->assertSame($this->badanUsaha('TOP')->id, $order->refresh()->badan_usaha_id);
        $this->assertSame(TrackingOrder::MATCH_MATCHED, $order->currentMatchStatus());
        $this->assertSame('Jl. Sentosa No. 1', $shipment->refresh()->alamat_kirim);

        // Badan usaha baris dibetulkan: tebakan lama ikut ditebak ulang
        $shipment->update(['badan_usaha' => 'PT. MEDIA SELULAR INDONESIA']);
        $this->assertSame($this->badanUsaha('MSI')->id, $order->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_CSA_MATCH, $order->badan_usaha_source);
    }

    public function test_badan_usaha_chosen_by_a_person_is_not_reguessed_when_a_shipment_row_changes(): void
    {
        $order = TrackingOrder::create(['no_sj' => '2611005700', 'nama_dealer' => 'Toko Sentosa', 'jumlah_value_nota' => 500000, 'badan_usaha_id' => $this->badanUsaha('CPL')->id]);
        $shipment = $this->shipment('2611005700', 'CV. TOP SELULAR', 'TOKO SENTOSA', 500000);

        $shipment->update(['tujuan_dealer' => 'TOKO SENTOSA JAYA']);

        $this->assertSame($this->badanUsaha('CPL')->id, $order->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_ADMIN, $order->badan_usaha_source);
    }

    public function test_new_spelling_in_the_master_guesses_badan_usaha_of_waiting_surat_jalan(): void
    {
        $shipment = $this->shipment('2611005800', 'PT. EJAAN BARU SEKALI', 'TOKO MAKMUR', 750000);
        $order = TrackingOrder::create(['no_sj' => '2611005800', 'nama_dealer' => 'Toko Makmur', 'alamat_dealer' => 'Jl. Makmur', 'jumlah_value_nota' => 750000]);
        $this->assertNull($order->badan_usaha_id);

        $msi = $this->badanUsaha('MSI');
        $msi->update(['aliases' => [...$msi->aliases, 'EJAAN BARU SEKALI']]);

        $this->assertSame($msi->id, $order->refresh()->badan_usaha_id);
        $this->assertSame('Jl. Makmur', $shipment->refresh()->alamat_kirim);
    }

    public function test_surat_jalan_number_is_normalized_to_its_ten_digits(): void
    {
        $this->assertSame('2610006866', TrackingOrder::normalizeNoSj('SJ-2610006866'));
        $this->assertSame('2610006808', TrackingOrder::normalizeNoSj(' sj 2610006808 '));
        $this->assertSame('2611000084', TrackingOrder::normalizeNoSj(',2611000084'));
        // Bukan nomor SJ penjualan: nota manual, nomor TO, dan nomor bertanda hubung di tengah dibiarkan
        $this->assertSame('036213', TrackingOrder::normalizeNoSj('036213'));
        $this->assertSame('2601000006-01', TrackingOrder::normalizeNoSj('2601000006-01'));
        $this->assertSame('SJ-20262810-01', TrackingOrder::normalizeNoSj('SJ-20262810-01'));

        $this->shipment('2611000902', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', 1500000);
        $order = TrackingOrder::create(['no_sj' => 'SJ-2611000902', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000]);

        $this->assertSame('2611000902', $order->no_sj);
        $this->assertSame($this->badanUsaha('MSI')->id, $order->badan_usaha_id);

        // Ketikan asli kurir tetap tersimpan, juga setelah No SJ diperbaiki
        $this->assertSame('SJ-2611000902', $order->no_sj_input);
        $order->update(['no_sj' => '2611000903']);
        $this->assertSame('SJ-2611000902', $order->refresh()->no_sj_input);
    }

    public function test_match_status_tells_paired_ambiguous_not_found_and_waiting_surat_jalan_apart(): void
    {
        // Belum ada laporan CSA sama sekali: semua surat jalan masih menunggu data
        $early = TrackingOrder::create(['no_sj' => '2610000001', 'nama_dealer' => 'Toko Awal', 'tanggal_pengiriman' => '2026-10-01']);
        $this->assertSame(TrackingOrder::MATCH_WAITING, $this->matchStatusOf($early));

        // Laporan CSA terakhir sampai tanggal kirim 26 Okt
        $this->shipment('2611000903', 'PT. MEDIA SELULAR INDONESIA', 'TOKO ABADI JAYA', 1500000)->update(['tanggal_kirim' => '2026-10-20']);
        $this->shipment('2611000999', 'PT. MEDIA SELULAR INDONESIA', 'TOKO LAIN')->update(['tanggal_kirim' => '2026-10-26']);
        // Baris lama yang dulu dibuat dari surat jalan bukan pasangan resmi
        CsaShipment::create(['source' => CsaShipment::SOURCE_SURAT_JALAN, 'no_sj' => '2610000002', 'kode_gudang' => 'SURAT_JALAN', 'target_sheet' => 'SURAT JALAN']);

        $matched = TrackingOrder::create(['no_sj' => '2611000903', 'nama_dealer' => 'Abadi Jaya', 'jumlah_value_nota' => 1500000, 'tanggal_pengiriman' => '2026-10-20']);
        $ambiguous = TrackingOrder::create(['no_sj' => '2611000903', 'nama_dealer' => 'Toko Lain', 'tanggal_pengiriman' => '2026-10-20', 'badan_usaha_id' => $this->badanUsaha('TOP')->id]);
        $legacyOnly = TrackingOrder::create(['no_sj' => '2610000002', 'nama_dealer' => 'Toko Lama', 'tanggal_pengiriman' => '2026-10-10']);
        // Tanggal nota salah ketik tidak dipakai: patokannya tanggal pengiriman
        $typoDate = TrackingOrder::create(['no_sj' => '2610000004', 'nama_dealer' => 'Toko Typo', 'tanggal_nota' => '2026-01-28', 'tanggal_pengiriman' => '2026-11-28']);
        // Hari terakhir laporan belum dihitung lengkap
        $lastReportDay = TrackingOrder::create(['no_sj' => '2610000003', 'nama_dealer' => 'Toko Baru', 'tanggal_pengiriman' => '2026-10-26']);
        $afterReport = TrackingOrder::create(['no_sj' => '2611000904', 'nama_dealer' => 'Toko Baru', 'tanggal_pengiriman' => '2026-11-05']);

        $this->assertSame([
            $early->id => TrackingOrder::MATCH_NOT_FOUND,
            $matched->id => TrackingOrder::MATCH_MATCHED,
            $ambiguous->id => TrackingOrder::MATCH_NEEDS_CHECK,
            $legacyOnly->id => TrackingOrder::MATCH_NOT_FOUND,
            $typoDate->id => TrackingOrder::MATCH_WAITING,
            $lastReportDay->id => TrackingOrder::MATCH_WAITING,
            $afterReport->id => TrackingOrder::MATCH_WAITING,
        ], TrackingOrder::query()->withMatchStatus()->orderBy('id')->pluck('match_status', 'id')->all());

        // Filter per status memakai aturan yang sama dengan kolom hitungnya
        foreach ([TrackingOrder::MATCH_MATCHED, TrackingOrder::MATCH_NEEDS_CHECK, TrackingOrder::MATCH_NOT_FOUND, TrackingOrder::MATCH_WAITING] as $status) {
            $this->assertEqualsCanonicalizing(
                TrackingOrder::query()->withMatchStatus()->get()->where('match_status', $status)->values()->modelKeys(),
                TrackingOrder::query()->matchStatus($status)->pluck('id')->all(),
                "Status {$status}",
            );
        }

        $admin = $this->admin();
        $admin->givePermissionTo(Permission::findOrCreate('ViewAny:TrackingOrder', 'web'));

        Livewire::actingAs($admin)
            ->test(ListTrackingOrders::class)
            ->set('activeTab', 'perlu_ditindak')
            ->assertCanSeeTableRecords([$early, $ambiguous, $legacyOnly])
            ->assertCanNotSeeTableRecords([$matched, $lastReportDay, $afterReport])
            ->assertTableColumnStateSet('match_status', TrackingOrder::MATCH_NEEDS_CHECK, $ambiguous)
            ->set('activeTab', 'menunggu')
            ->assertCanSeeTableRecords([$lastReportDay, $afterReport])
            ->assertCanNotSeeTableRecords([$matched, $ambiguous, $early])
            ->set('activeTab', 'cocok')
            ->assertCanSeeTableRecords([$matched])
            ->assertCanNotSeeTableRecords([$ambiguous, $afterReport]);
    }

    private function matchStatusOf(TrackingOrder $order): ?string
    {
        return TrackingOrder::query()->withMatchStatus()->whereKey($order->id)->value('match_status');
    }

    private function shipment(string $noSj, string $badanUsaha, ?string $dealer, float $nominal = 0): CsaShipment
    {
        return CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA,
            'no_sj' => $noSj,
            'badan_usaha' => $badanUsaha,
            'kode_gudang' => 'GMCRB',
            'target_sheet' => 'CIREBON',
            'tujuan_dealer' => $dealer,
            'total_nominal_sj' => $nominal,
        ]);
    }

    private function badanUsaha(string $kode): BadanUsaha
    {
        return BadanUsaha::query()->where('kode', $kode)->sole();
    }

    private function admin(): User
    {
        $role = Role::findOrCreate('super_admin', 'web');

        foreach (['ViewAny:BadanUsaha', 'View:BadanUsaha', 'Create:BadanUsaha', 'Update:BadanUsaha', 'Delete:BadanUsaha'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $admin = User::factory()->create(['name' => 'Admin']);
        $admin->assignRole($role);

        return $admin;
    }
}
