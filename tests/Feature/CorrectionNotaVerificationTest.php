<?php

namespace Tests\Feature;

use App\Models\Correction;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Models\User;
use App\Services\NotaOcr\NotaExtractor;
use App\Services\TrackingOrderNotaVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CorrectionFixtures;
use Tests\Support\FakeNotaExtractor;
use Tests\TestCase;

/**
 * Aturan 12: AI tidak menimpa kolom yang sudah diperbaiki orang; kolom itu ditandai perlu dicek.
 */
class CorrectionNotaVerificationTest extends TestCase
{
    use CorrectionFixtures;
    use RefreshDatabase;

    public function test_the_ai_marks_a_person_corrected_field_for_review_instead_of_overwriting_it(): void
    {
        Storage::fake('public');
        $this->app->instance(NotaExtractor::class, new FakeNotaExtractor(FakeNotaExtractor::record2005Fields()));
        $budi = $this->account('Budi', $this->depo('MANADO'));
        $this->route(null, Correction::TYPE_TRACKING_ORDER, []);
        $corrected = $this->order($budi, '2611006208');
        $untouched = $this->order($budi, '2611006209');

        $this->corrections()->submit($corrected, $budi, Correction::CHANNEL_APP, 'Alamat sesuai papan toko', ['alamat_dealer' => 'Ruko IT Center B-51']);
        $this->corrections()->submit($corrected->refresh(), $budi, Correction::CHANNEL_APP, 'Tanggal nota salah', ['tanggal_nota' => '2025-11-29']);
        // Perbaikan yang ditolak tidak melindungi kolomnya
        Correction::query()->create([
            'correctable_type' => Correction::TYPE_TRACKING_ORDER, 'correctable_id' => $untouched->id, 'record_label' => 'SJ', 'action' => Correction::ACTION_UPDATE,
            'user_id' => $budi->id, 'user_name' => 'Budi', 'channel' => Correction::CHANNEL_APP, 'reason' => 'Ditolak', 'status' => Correction::STATUS_REJECTED,
            'changes' => [['field' => 'alamat_dealer', 'label' => 'Alamat Dealer', 'old' => 'x', 'new' => 'y']],
        ]);

        $service = app(TrackingOrderNotaVerificationService::class);
        $revision = $service->verify($corrected->refresh());
        $control = $service->verify($untouched);

        $changes = collect($revision->field_changes)->keyBy('field');
        $corrected->refresh();
        $this->assertSame(['Ruko IT Center B-51', '2025-11-29'], [$corrected->alamat_dealer, $corrected->tanggal_nota->toDateString()]);
        $this->assertFalse($changes['alamat_dealer']['applied']);
        $this->assertFalse($changes['tanggal_nota']['applied']);
        $this->assertStringContainsString('Sudah diperbaiki orang', $changes['alamat_dealer']['reason']);
        $this->assertSame(TrackingOrderRevision::STATUS_NEEDS_REVIEW, $corrected->nota_verification_status);

        $this->assertSame('IT CENTER MANADO LANTAI UGF B-51, MANADO', $untouched->refresh()->alamat_dealer);
        $this->assertTrue(collect($control->field_changes)->firstWhere('field', 'alamat_dealer')['applied']);
    }

    private function order(User $owner, string $digits): TrackingOrder
    {
        $path = "tracking-orders/nota/sj-{$digits}_nota.jpg";
        Storage::disk('public')->put($path, UploadedFile::fake()->image('nota.jpg', 1280, 889)->getContent());

        return $this->sj($owner, [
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
}
