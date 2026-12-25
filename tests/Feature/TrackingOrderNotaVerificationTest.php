<?php

namespace Tests\Feature;

use App\Filament\Resources\TrackingOrders\Pages\EditTrackingOrder;
use App\Filament\Resources\TrackingOrders\Pages\ListTrackingOrders;
use App\Filament\Resources\TrackingOrders\Pages\ViewTrackingOrder;
use App\Filament\Resources\TrackingOrders\RelationManagers\RevisionsRelationManager;
use App\Jobs\VerifyTrackingOrderNotaJob;
use App\Models\BadanUsaha;
use App\Models\CsaShipment;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Models\User;
use App\Services\NotaOcr\GeminiNotaExtractor;
use App\Services\NotaOcr\NotaExtractor;
use App\Services\NotaOcr\NotaImage;
use App\Services\NotaOcr\NotaOcrSettings;
use App\Services\TrackingOrderNotaVerificationService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\FailingNotaExtractor;
use Tests\Support\FakeNotaExtractor;
use Tests\Support\ImportsCsaReports;
use Tests\TestCase;

class TrackingOrderNotaVerificationTest extends TestCase
{
    use ImportsCsaReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 09:00:00');
        Storage::fake('public');
    }

    public function test_courier_input_is_repaired_from_the_nota_photo_and_the_old_values_are_kept(): void
    {
        $this->fakeExtractors($this->extractor(FakeNotaExtractor::record2005Fields()));
        $order = $this->orderLikeRecord2005();

        $revision = app(TrackingOrderNotaVerificationService::class)->verify($order);
        $order->refresh();

        $this->assertSame(TrackingOrderRevision::STATUS_APPLIED, $revision->status);
        $this->assertSame('claude', $revision->provider);
        // Digit ke-8 kabur di foto (1 atau 2): angka kurir dipertahankan, awalan "SJ-" yang tidak ada di nota dibuang
        $this->assertSame('2611006208', $order->no_sj);
        $this->assertSame('2026-11-30', $order->tanggal_nota->toDateString());
        $this->assertSame('MSI', $order->badanUsaha->kode);
        $this->assertSame(BadanUsaha::SOURCE_OCR, $order->badan_usaha_source);
        $this->assertSame('IT CENTER MANADO LANTAI UGF B-51, MANADO', $order->alamat_dealer);
        // Sudah sama dengan foto (beda huruf besar/kecil saja): tidak diubah
        $this->assertSame('RO cell', $order->nama_dealer);
        $this->assertSame(TrackingOrderRevision::STATUS_APPLIED, $order->nota_verification_status);
        $this->assertNotNull($order->nota_verified_at);

        $changes = collect($revision->field_changes)->keyBy('field');
        $this->assertSame('2611006208', $changes['no_sj']['old']);
        $this->assertSame('2025-11-30', $changes['tanggal_nota']['old']);
        $this->assertTrue($changes['tanggal_nota']['applied']);
        $this->assertFalse($changes['nama_dealer']['applied']);
        $this->assertFalse($changes['jumlah_value_nota']['applied']);

        // Surat jalan tidak membuat baris Data Pengiriman; pasangannya masuk dari upload laporan
        $this->assertSame(0, CsaShipment::query()->count());
    }

    public function test_real_reading_of_record_2005_is_resolved_with_sj_month_pattern_and_delivery_date(): void
    {
        // Bacaan Claude sungguhan untuk foto record 2005: tahun di No SJ & tanggal pudar
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['no_sj'] = ['value' => '2511006108', 'confidence' => 'medium'];
        $fields['tanggal_nota'] = ['value' => '2026-11-30', 'confidence' => 'medium'];
        $this->fakeExtractors($this->extractor($fields, alternatives: ['2511005108', '2511008108']));
        $order = $this->orderLikeRecord2005();

        $revision = app(TrackingOrderNotaVerificationService::class)->verify($order);
        $order->refresh();

        // 2611... cocok dengan bulan kirim Nov 2026 dan hanya beda 2 digit pudar: angka kurir dipertahankan
        $this->assertSame('2611006208', $order->no_sj);
        // Nota 30/11/2025 untuk kiriman 30/11/2026 tidak wajar; bacaan foto 2026 sesuai tanggal kirim
        $this->assertSame('2026-11-30', $order->tanggal_nota->toDateString());
        $this->assertSame(TrackingOrderRevision::STATUS_APPLIED, $order->nota_verification_status);
        $this->assertSame(TrackingOrderRevision::STATUS_APPLIED, $revision->status);
    }

    public function test_typo_patterns_found_in_the_first_cron_batch_are_resolved(): void
    {
        // #2004: nomor kurir 11 digit (satu digit dobel), foto berpola nomor SJ
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['no_sj'] = ['value' => '2611006107', 'confidence' => 'medium'];
        $this->fakeExtractors($this->extractor($fields, alternatives: ['2611008107']));
        $typo = $this->orderLikeRecord2005('2611006107');
        $typo->update(['no_sj' => 'SJ -26110060107']);

        app(TrackingOrderNotaVerificationService::class)->verify($typo);
        $this->assertSame('2611006107', $typo->refresh()->no_sj);

        // #2002: foto terbaca tahun 2025 (kabur), isian kurir 2026 sesuai tanggal kirim: dipertahankan tanpa ditandai
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['tanggal_nota'] = ['value' => '2025-11-30', 'confidence' => 'medium'];
        $fields['no_sj'] = ['value' => '2611000002', 'confidence' => 'high'];
        $this->fakeExtractors($this->extractor($fields));
        $dated = $this->orderLikeRecord2005('2611000002');
        $dated->update(['tanggal_nota' => '2026-11-30', 'no_sj' => '2611000002']);

        $revision = app(TrackingOrderNotaVerificationService::class)->verify($dated);
        $this->assertSame('2026-11-30', $dated->refresh()->tanggal_nota->toDateString());
        $this->assertSame(TrackingOrderRevision::STATUS_APPLIED, $dated->nota_verification_status);
        $this->assertSame('Tanggal di foto kabur; isian kurir sesuai tanggal pengiriman, jadi dipertahankan', collect($revision->field_changes)->firstWhere('field', 'tanggal_nota')['reason']);

        // #45: kurir menulis nominal dalam ribuan
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => '89720000', 'confidence' => 'medium'];
        $this->fakeExtractors($this->extractor($fields));
        $thousands = $this->orderLikeRecord2005('2611000003');
        $thousands->update(['jumlah_value_nota' => 89720]);

        app(TrackingOrderNotaVerificationService::class)->verify($thousands);
        $this->assertSame(89720000.0, (float) $thousands->refresh()->jumlah_value_nota);
    }

    public function test_blurry_surat_jalan_number_is_confirmed_by_a_shipment_of_the_same_dealer(): void
    {
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['no_sj'] = ['value' => '2611005989', 'confidence' => 'medium'];
        $this->fakeExtractors($this->extractor($fields, alternatives: []));
        $order = $this->orderLikeRecord2005('2611000008');
        $order->update(['no_sj' => '26110059']);
        $this->shipment('2611005989', 20244000);

        app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame('2611005989', $order->refresh()->no_sj);
    }

    public function test_blurry_surat_jalan_number_is_not_replaced_by_a_number_that_belongs_to_another_dealer(): void
    {
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['no_sj'] = ['value' => '2611005989', 'confidence' => 'medium'];
        $this->fakeExtractors($this->extractor($fields, alternatives: []));
        $order = $this->orderLikeRecord2005('2611000008');
        $order->update(['no_sj' => '26110059']);
        $this->shipment('2611005989', 5000000, 'TOKO LAIN SEJAHTERA');

        app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame('26110059', $order->refresh()->no_sj);
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $order->nota_verification_status);
    }

    public function test_guessed_badan_usaha_confirmed_by_the_letterhead_survives_a_corrected_surat_jalan_number(): void
    {
        $this->shipment('2611006208', 20244000);
        $order = $this->orderLikeRecord2005();
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['no_sj'] = ['value' => '2611009999', 'confidence' => 'high'];
        $this->fakeExtractors($this->extractor($fields));

        app(TrackingOrderNotaVerificationService::class)->verify($order);

        $order->refresh();
        $this->assertSame('2611009999', $order->no_sj);
        $this->assertSame('MSI', $order->badanUsaha?->kode);
        $this->assertSame(BadanUsaha::SOURCE_OCR, $order->badan_usaha_source);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nominalsAsPrintedOnTheNota(): array
    {
        return [
            'titik desimal' => ['20244000.00'],
            'koma desimal' => ['20.244.000,00'],
            'koma ribuan dan titik desimal' => ['Rp 20,244,000.00'],
            'tanpa desimal' => ['20,244,000'],
        ];
    }

    #[DataProvider('nominalsAsPrintedOnTheNota')]
    public function test_nominal_read_from_the_photo_ignores_decimals_and_thousand_separators(string $readNominal): void
    {
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => $readNominal, 'confidence' => 'high'];
        $this->fakeExtractors($this->extractor($fields));
        $order = $this->orderLikeRecord2005();

        $revision = app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame(20244000.0, (float) $order->refresh()->jumlah_value_nota);
        $this->assertSame('Sudah sama dengan foto', collect($revision->field_changes)->firstWhere('field', 'jumlah_value_nota')['reason']);
    }

    public function test_nota_verification_can_be_reverted_to_the_courier_input(): void
    {
        $this->fakeExtractors($this->extractor(FakeNotaExtractor::record2005Fields()));
        $order = $this->orderLikeRecord2005();
        $service = app(TrackingOrderNotaVerificationService::class);

        $revision = $service->verify($order);
        // Admin mengoreksi alamat lagi setelah verifikasi nota: koreksi itu tidak boleh tertimpa saat dikembalikan
        $order->refresh()->update(['alamat_dealer' => 'ALAMAT KOREKSI ADMIN']);

        $revert = $service->revert($revision->refresh());
        $order->refresh();

        $this->assertSame('2611006208', $order->no_sj);
        $this->assertSame('2025-11-30', $order->tanggal_nota->toDateString());
        $this->assertNull($order->badan_usaha_id);
        $this->assertSame('ALAMAT KOREKSI ADMIN', $order->alamat_dealer);
        // Tetap tercatat sudah dibaca, tapi tampil "Dikembalikan" (bukan "Belum")
        $this->assertSame(TrackingOrderRevision::STATUS_REVERTED, $order->nota_verification_status);
        $this->assertNotNull($order->nota_verified_at);

        $this->assertSame(TrackingOrderRevision::STATUS_REVERTED, $revision->refresh()->status);
        $this->assertSame($revert->id, $revision->reverted_by_revision_id);
        $this->assertFalse($revision->canBeReverted());
        $this->assertFalse(collect($revert->field_changes)->firstWhere('field', 'alamat_dealer')['applied']);
    }

    public function test_unclear_values_are_not_applied_but_flagged_for_review(): void
    {
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => '20844000', 'confidence' => 'medium'];
        $fields['no_sj'] = ['value' => '2611009999', 'confidence' => 'low'];
        $fields['tanggal_nota'] = ['value' => '2025-11-30', 'confidence' => 'high'];
        $fields['badan_usaha'] = ['value' => null, 'confidence' => 'low'];
        $fields['alamat_dealer'] = ['value' => 'It center manado lantai UGF b-51manado', 'confidence' => 'high'];
        $fields['kota_dealer'] = ['value' => null, 'confidence' => 'low'];
        $this->fakeExtractors($this->extractor($fields, alternatives: []));
        $order = $this->orderLikeRecord2005();

        $revision = app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $revision->status);
        $this->assertSame(20244000.0, (float) $order->refresh()->jumlah_value_nota);
        $this->assertSame('2611006208', $order->no_sj);
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $order->nota_verification_status);
    }

    public function test_history_and_surat_jalan_share_one_status_and_partial_repairs_stay_revertable(): void
    {
        // Tanggal terbaca jelas (diperbaiki), nominal beda tapi kabur (perlu dicek)
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => '20844000', 'confidence' => 'medium'];
        $this->fakeExtractors($this->extractor($fields));
        $order = $this->orderLikeRecord2005();

        $revision = app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame('2026-11-30', $order->refresh()->tanggal_nota->toDateString());
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $order->nota_verification_status);
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $revision->status);
        $this->assertNotEmpty($revision->appliedChanges());
        $this->assertTrue($revision->canBeReverted());
    }

    public function test_badan_usaha_source_survives_a_reread_and_is_restored_on_revert(): void
    {
        $top = BadanUsaha::query()->where('kode', 'TOP')->sole();
        $msi = BadanUsaha::query()->where('kode', 'MSI')->sole();

        // Kurir memilih TOP di aplikasi; foto nota berkop MSI
        $order = $this->orderLikeRecord2005();
        $order->forceFill(['badan_usaha_id' => $top->id, 'badan_usaha_source' => BadanUsaha::SOURCE_APP])->saveQuietly();
        $this->fakeExtractors($this->extractor(FakeNotaExtractor::record2005Fields()));
        $service = app(TrackingOrderNotaVerificationService::class);

        $first = $service->verify($order);
        $this->assertSame($msi->id, $order->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_OCR, $order->badan_usaha_source);

        // Baca ulang dengan kop lain: tetap tercatat dari foto nota, bukan isian admin
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['badan_usaha'] = ['value' => 'CV. TOP SELULAR', 'confidence' => 'high'];
        $this->fakeExtractors($this->extractor($fields));

        $second = app(TrackingOrderNotaVerificationService::class)->verify($order);
        $this->assertSame($top->id, $order->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_OCR, $order->badan_usaha_source);

        // Dikembalikan berurutan: asal badan usaha pulih persis seperti sebelum tiap verifikasi nota
        $service->revert($second->refresh());
        $this->assertSame($msi->id, $order->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_OCR, $order->badan_usaha_source);

        $service->revert($first->refresh());
        $this->assertSame($top->id, $order->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_APP, $order->badan_usaha_source);
    }

    public function test_flagged_surat_jalan_is_reevaluated_from_the_stored_reading_once_shipment_data_arrives(): void
    {
        // Nominal di foto kabur dan beda dengan isian kurir; laporan pengirimannya belum di-upload
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => '20844000', 'confidence' => 'low'];
        $extractor = new FakeNotaExtractor($fields);
        $this->fakeExtractors($extractor);
        $kept = $this->orderLikeRecord2005();
        app(TrackingOrderNotaVerificationService::class)->verify($kept);

        // Surat jalan kedua punya nota sendiri (No SJ-nya terbaca jelas)
        $fields['no_sj'] = ['value' => '2611000007', 'confidence' => 'high'];
        $otherExtractor = new FakeNotaExtractor($fields, alternatives: []);
        $this->fakeExtractors($otherExtractor);
        $fixed = $this->orderLikeRecord2005('2611000007');
        $service = app(TrackingOrderNotaVerificationService::class);
        $service->verify($fixed);
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $kept->refresh()->nota_verification_status);

        // Belum ada data pengiriman: tidak ada yang berubah dan tidak ada riwayat baru
        $this->assertSame(0, $service->reevaluatePending());
        $this->assertSame(1, $kept->revisions()->count());

        // Laporan masuk: yang satu membenarkan isian kurir, yang lain membenarkan bacaan foto
        $this->shipment('2611006208', 20244000);
        $this->shipment('2611000007', 20844000);
        $readAt = $kept->nota_verified_at;
        Carbon::setTestNow(now()->addDay());

        $this->assertSame(2, $service->reevaluatePending());
        // AI tidak dipanggil lagi
        $this->assertSame(2, $extractor->calls + $otherExtractor->calls);

        $keptRevision = $kept->revisions()->first();
        $this->assertSame(TrackingOrderRevision::SOURCE_REEVALUATION, $keptRevision->source);
        $this->assertSame(TrackingOrderRevision::STATUS_NO_CHANGE, $keptRevision->status);
        $this->assertSame(20244000.0, (float) $kept->refresh()->jumlah_value_nota);
        // Tanggal nota sudah diperbaiki di bacaan pertama, jadi surat jalannya tetap "Diperbaiki"
        $this->assertSame(TrackingOrderRevision::STATUS_APPLIED, $kept->nota_verification_status);
        $this->assertTrue($readAt->equalTo($kept->nota_verified_at));

        $fixedRevision = $fixed->revisions()->first();
        $this->assertSame(TrackingOrderRevision::STATUS_APPLIED, $fixedRevision->status);
        $this->assertSame(20844000.0, (float) $fixed->refresh()->jumlah_value_nota);
        $this->assertSame('Bacaan foto dikonfirmasi data pengiriman', collect($fixedRevision->field_changes)->firstWhere('field', 'jumlah_value_nota')['reason']);
        $this->assertTrue($fixedRevision->canBeReverted());

        // Sudah beres: putaran berikutnya tidak menyentuhnya lagi
        $this->assertSame(0, $service->reevaluatePending());
    }

    public function test_uploading_the_shipment_report_reevaluates_surat_jalan_that_need_review(): void
    {
        $order = $this->orderFlaggedForItsNominal();

        $this->importCsaReport([['no_sj' => '2611006208', 'tujuan_dealer' => 'RO CELL', 'total_nominal_sj' => 20844000]]);

        $order->refresh();
        $this->assertSame(20844000.0, (float) $order->jumlah_value_nota);
        $this->assertSame(TrackingOrderRevision::STATUS_APPLIED, $order->nota_verification_status);
    }

    public function test_uploading_the_shipment_report_does_not_reevaluate_while_nota_verification_is_switched_off(): void
    {
        $order = $this->orderFlaggedForItsNominal();
        app(NotaOcrSettings::class)->save(['mode' => NotaOcrSettings::MODE_OFF]);

        $this->importCsaReport([['no_sj' => '2611006208', 'tujuan_dealer' => 'RO CELL', 'total_nominal_sj' => 20844000]]);

        $order->refresh();
        $this->assertSame(20244000.0, (float) $order->jumlah_value_nota);
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $order->nota_verification_status);
    }

    public function test_clear_photo_that_disagrees_with_courier_and_shipment_data_is_flagged_not_applied(): void
    {
        $this->shipment('2611006208', 20244000);
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => '20844000', 'confidence' => 'high'];
        $this->fakeExtractors($this->extractor($fields));
        $order = $this->orderLikeRecord2005();

        $revision = app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame(20244000.0, (float) $order->refresh()->jumlah_value_nota);
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $order->nota_verification_status);
        $change = collect($revision->field_changes)->firstWhere('field', 'jumlah_value_nota');
        $this->assertFalse($change['applied']);
        $this->assertSame('Rp 20.244.000', $change['shipment_display']);
    }

    public function test_badan_usaha_changed_in_the_edit_form_is_recorded_as_admin_input(): void
    {
        $this->actingAs($this->admin());
        $order = $this->orderLikeRecord2005();
        $top = BadanUsaha::query()->where('kode', 'TOP')->sole();
        $order->forceFill(['badan_usaha_id' => BadanUsaha::query()->where('kode', 'MSI')->sole()->id, 'badan_usaha_source' => BadanUsaha::SOURCE_CSA_MATCH])->saveQuietly();

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['badan_usaha_id' => $top->id, 'correction_reason' => 'Kop nota menunjukkan TOP'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($top->id, $order->refresh()->badan_usaha_id);
        $this->assertSame(BadanUsaha::SOURCE_ADMIN, $order->badan_usaha_source);
    }

    public function test_saving_the_edit_form_marks_a_flagged_surat_jalan_as_checked(): void
    {
        $this->actingAs($this->admin());
        $order = $this->orderLikeRecord2005();
        $order->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_NEEDS_REVIEW])->saveQuietly();

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['no_sj' => '2611006208'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('2611006208', $order->refresh()->no_sj);
        $this->assertSame(TrackingOrderRevision::STATUS_REVIEWED, $order->nota_verification_status);
    }

    public function test_unrelated_company_cannot_confirm_a_blurry_amount(): void
    {
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => '20844000', 'confidence' => 'medium'];
        $this->fakeExtractors($this->extractor($fields));
        $shipment = $this->shipment('2611006208', 20844000);
        $shipment->update(['badan_usaha' => 'CV. TOP SELULAR']);
        $order = $this->orderLikeRecord2005();

        app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame(20244000.0, (float) $order->refresh()->jumlah_value_nota);
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $order->nota_verification_status);
    }

    public function test_blurry_net_subtotal_does_not_replace_a_supported_tax_inclusive_nota_amount(): void
    {
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => '1000000', 'confidence' => 'low'];
        $this->fakeExtractors($this->extractor($fields));
        $this->shipment('2611006208', 1000000);
        $order = $this->orderLikeRecord2005();
        $order->update(['jumlah_value_nota' => 1110000]);

        app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame(1110000.0, (float) $order->refresh()->jumlah_value_nota);
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $order->nota_verification_status);
    }

    public function test_medium_reading_of_amount_is_applied_when_shipment_data_confirms_it(): void
    {
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => '20,844,000', 'confidence' => 'medium'];
        $this->fakeExtractors($this->extractor($fields));
        CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA, 'no_sj' => '2611006208', 'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA',
            'kode_gudang' => 'GMMDO', 'target_sheet' => 'MANADO', 'tujuan_dealer' => 'RO CELL', 'total_nominal_sj' => 20844000,
        ]);
        $order = $this->orderLikeRecord2005();

        app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame(20844000.0, (float) $order->refresh()->jumlah_value_nota);
    }

    public function test_a_failing_provider_is_recorded_without_calling_another_one(): void
    {
        $this->fakeExtractors(new FailingNotaExtractor);
        $order = $this->orderLikeRecord2005('2611000001');

        $failed = app(TrackingOrderNotaVerificationService::class)->verify($order);

        $this->assertSame(TrackingOrderRevision::STATUS_FAILED, $failed->status);
        $this->assertSame('rate limit', $failed->error_message);
        $this->assertNull($failed->extraction);
        $this->assertSame(TrackingOrderRevision::STATUS_FAILED, $order->refresh()->nota_verification_status);
        $this->assertSame('2611000001', $order->no_sj);
    }

    public function test_bulk_action_skips_surat_jalan_already_read_by_ai(): void
    {
        Queue::fake();
        $this->actingAs($this->admin());
        $fresh = $this->orderLikeRecord2005('2611000001');
        $failed = $this->orderLikeRecord2005('2611000002');
        $failed->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_FAILED, 'nota_verified_at' => now()])->saveQuietly();
        $done = $this->orderLikeRecord2005('2611000003');
        $done->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_APPLIED, 'nota_verified_at' => now()])->saveQuietly();

        $reverted = $this->orderLikeRecord2005('2611000004');
        $reverted->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_REVERTED, 'nota_verified_at' => now()])->saveQuietly();

        Livewire::test(ListTrackingOrders::class)
            ->selectTableRecords([$fresh, $failed, $done, $reverted])
            ->callAction(TestAction::make('verifyNota')->table()->bulk())
            ->assertNotified('3 SJ masuk antrean');

        Queue::assertPushed(VerifyTrackingOrderNotaJob::class, 3);
        Queue::assertNotPushed(VerifyTrackingOrderNotaJob::class, fn (VerifyTrackingOrderNotaJob $job): bool => $job->trackingOrderId === $done->id);
    }

    public function test_gemini_response_is_parsed_into_an_extraction(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => "```json\n".json_encode([
                    'is_surat_jalan' => true,
                    'image_quality' => 'good',
                    'fields' => FakeNotaExtractor::record2005Fields(),
                    'no_sj_alternatives' => ['2611006208'],
                    'notes' => null,
                ])."\n```"]]]]],
                'modelVersion' => 'gemini-test',
            ]),
        ]);

        $extraction = (new GeminiNotaExtractor('key', 'gemini-test'))->extract(new NotaImage('jpeg-bytes', 'image/jpeg'));

        $this->assertSame('2611006108', $extraction->value('no_sj'));
        $this->assertSame('medium', $extraction->confidence('no_sj'));
        $this->assertSame(['2611006208'], $extraction->noSjAlternatives);
        Http::assertSent(fn ($request): bool => $request->hasHeader('x-goog-api-key', 'key') && str_contains($request->url(), 'gemini-test:generateContent'));
    }

    public function test_admin_verifies_nota_from_the_view_page_and_sees_the_history(): void
    {
        $this->fakeExtractors($this->extractor(FakeNotaExtractor::record2005Fields()));
        $this->actingAs($this->admin());
        $order = $this->orderLikeRecord2005();

        Livewire::test(ViewTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('verifyNota')
            ->assertNotified('Diperbaiki');

        $revision = $order->revisions()->sole();

        Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $order->refresh(), 'pageClass' => ViewTrackingOrder::class])
            ->assertCanSeeTableRecords([$revision])
            ->mountAction(TestAction::make('detail')->table($revision))
            ->assertMountedActionModalSee('2611006208')
            ->assertMountedActionModalSee('Angka di foto kurang jelas');

        Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $order->refresh(), 'pageClass' => ViewTrackingOrder::class])
            ->callAction(TestAction::make('revert')->table($revision));

        $this->assertSame('2611006208', $order->refresh()->no_sj);
    }

    public function test_command_verifies_nota_pending_surat_jalan(): void
    {
        $this->fakeExtractors($this->extractor(FakeNotaExtractor::record2005Fields()));
        $order = $this->orderLikeRecord2005();
        TrackingOrder::create(['no_sj' => 'TANPA-FOTO']);

        $this->artisan('surat-jalan:verify-nota --pending')
            ->expectsTable(['Hasil', 'Jumlah SJ'], [['Diperbaiki', 1]])
            ->assertSuccessful();

        $this->assertSame('2611006208', $order->refresh()->no_sj);

        $this->artisan('surat-jalan:verify-nota --pending')
            ->expectsOutput('Tidak ada surat jalan yang cocok.')
            ->assertSuccessful();
    }

    private function orderLikeRecord2005(string $digits = '2611006208'): TrackingOrder
    {
        $path = "tracking-orders/nota/sj-{$digits}_nota.jpg";
        Storage::disk('public')->put($path, UploadedFile::fake()->image('nota.jpg', 1280, 889)->getContent());

        return TrackingOrder::create([
            'no_sj' => "SJ-{$digits}",
            'nama_dealer' => 'RO cell',
            'alamat_dealer' => 'It center manado lantai UGF b-51manado',
            'jumlah_value_nota' => 20244000,
            'tanggal_nota' => '2025-11-30',
            'tanggal_pengiriman' => '2026-11-30',
            'nama_penerima' => 'Merry',
            'foto_nota_sj' => $path,
        ]);
    }

    /**
     * Surat jalan yang sudah dibaca AI: nominal di foto (Rp 20.844.000) kabur dan beda dengan isian kurir
     * (Rp 20.244.000), sehingga ditandai "Perlu dicek" sampai data pengirimannya masuk.
     */
    private function orderFlaggedForItsNominal(): TrackingOrder
    {
        $fields = FakeNotaExtractor::record2005Fields();
        $fields['total_nominal'] = ['value' => '20844000', 'confidence' => 'low'];
        $this->fakeExtractors($this->extractor($fields));
        $order = $this->orderLikeRecord2005();

        app(TrackingOrderNotaVerificationService::class)->verify($order);

        return $order;
    }

    private function shipment(string $noSj, float $nominal, string $dealer = 'RO CELL'): CsaShipment
    {
        return CsaShipment::create([
            'source' => CsaShipment::SOURCE_CSA, 'no_sj' => $noSj, 'badan_usaha' => 'PT. MEDIA SELULAR INDONESIA',
            'kode_gudang' => 'GMMDO', 'target_sheet' => 'MANADO', 'tujuan_dealer' => $dealer, 'total_nominal_sj' => $nominal,
        ]);
    }

    /**
     * @param  array<string, array{value: ?string, confidence: string}>  $fields
     * @param  list<string>  $alternatives
     */
    private function extractor(array $fields, string $name = 'claude', array $alternatives = ['2611006208']): NotaExtractor
    {
        return new FakeNotaExtractor($fields, $name, $alternatives);
    }

    private function fakeExtractors(NotaExtractor $extractor): void
    {
        $this->app->instance(NotaExtractor::class, $extractor);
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
