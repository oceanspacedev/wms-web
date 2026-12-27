<?php

namespace Tests\Feature;

use App\Filament\Resources\ApprovalRoutes\Pages\ManageApprovalRoutes;
use App\Filament\Resources\Corrections\Actions\CorrectionActions;
use App\Filament\Resources\Corrections\CorrectionResource;
use App\Filament\Resources\Corrections\Pages\ListCorrections;
use App\Filament\Resources\Corrections\RelationManagers\CorrectionHistoryRelationManager;
use App\Filament\Resources\PurchaseOrders\Pages\EditPurchaseOrder;
use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Filament\Resources\TrackingOrders\Pages\EditTrackingOrder;
use App\Filament\Resources\TrackingOrders\Pages\ListTrackingOrders;
use App\Filament\Resources\TrackingOrders\RelationManagers\RevisionsRelationManager;
use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Models\ApprovalRoute;
use App\Models\Correction;
use App\Models\PurchaseOrderArsipLink;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\CorrectionFixtures;
use Tests\TestCase;

/**
 * Panel: halaman ubah, hapus, Pilih PO, menu Perbaikan, dan Jalur Persetujuan memakai aturan yang sama dengan aplikasi.
 */
class CorrectionPanelTest extends TestCase
{
    use CorrectionFixtures;
    use RefreshDatabase;

    public function test_an_edit_by_a_non_super_admin_needs_a_reason_and_waits_for_approval(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $this->account('Rina', $bandung, 'admin');
        $order = $this->sj($budi);
        $this->actingAs($budi);

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['nama_dealer' => 'Toko Abadi Jaya'])
            ->call('save')
            ->assertHasFormErrors(['correction_reason']);

        $this->assertSame(0, Correction::query()->count());

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['nama_dealer' => 'Toko Abadi Jaya', 'notes' => '4 koli', 'correction_reason' => 'Nama dealer sesuai nota'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Perbaikan dikirim. Menunggu persetujuan.')
            // Form kembali menampilkan isi data sebenarnya
            ->assertSchemaStateSet(['nama_dealer' => 'Toko Abadi', 'notes' => 'Diterima lengkap', 'correction_reason' => null]);

        $correction = $order->pendingCorrection();
        $this->assertSame([Correction::CHANNEL_PANEL, 'Nama dealer sesuai nota'], [$correction->channel, $correction->reason]);
        $this->assertEqualsCanonicalizing(['nama_dealer', 'notes'], array_column($correction->changes, 'field'));
        $this->assertSame('Toko Abadi', $order->refresh()->nama_dealer);

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['notes' => '5 koli', 'correction_reason' => 'Jumlah koli salah'])
            ->call('save')
            ->assertNotified('Belum tersimpan');

        $this->assertSame('Diterima lengkap', $order->refresh()->notes);
    }

    public function test_a_free_field_from_the_panel_is_saved_at_once(): void
    {
        $budi = $this->account('Budi', $this->depo('BANDUNG'));
        $order = $this->sj($budi);
        $this->actingAs($budi);

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['notes' => '4 koli', 'correction_reason' => 'Jumlah koli terlewat'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Perbaikan tersimpan');

        $this->assertSame('4 koli', $order->refresh()->notes);
        $this->assertSame(Correction::STATUS_APPLIED, $order->corrections()->sole()->status);
    }

    public function test_an_emptied_nota_value_is_saved_as_zero(): void
    {
        $order = $this->sj($this->account('Budi', $this->depo('BANDUNG')));
        $this->actingAs($this->superAdmin());

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['jumlah_value_nota' => null, 'correction_reason' => 'Nota tanpa nilai'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Perbaikan tersimpan');

        $this->assertSame('0.00', $order->refresh()->jumlah_value_nota);
    }

    public function test_saving_without_changes_marks_a_flagged_sj_checked_without_a_reason(): void
    {
        $budi = $this->account('Budi', $this->depo('BANDUNG'));
        $order = $this->sj($budi, ['badan_usaha_id' => null, 'latitude' => -6.917464, 'longitude' => 107.619123]);
        $order->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_NEEDS_REVIEW])->saveQuietly();
        $this->actingAs($budi);

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame(TrackingOrderRevision::STATUS_REVIEWED, $order->refresh()->nota_verification_status);
        $this->assertSame(0, Correction::query()->count());
    }

    public function test_a_photo_whose_file_is_missing_on_disk_is_left_untouched(): void
    {
        Storage::fake('public');
        $budi = $this->account('Budi', $this->depo('BANDUNG'));
        $order = $this->sj($budi, ['foto_nota_sj' => 'tracking-orders/nota/hilang.jpg', 'foto_penerima' => 'tracking-orders/penerima/hilang.jpg']);
        $receipt = $this->po($budi, ['foto_do' => 'purchase-orders/do/hilang.jpg', 'foto_resi' => 'purchase-orders/resi/hilang.jpg', 'foto_penerimaan' => 'purchase-orders/penerimaan/hilang.jpg']);
        $this->actingAs($budi);

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['notes' => '4 koli', 'correction_reason' => 'Jumlah koli terlewat'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Perbaikan tersimpan');

        Livewire::test(EditPurchaseOrder::class, ['record' => $receipt->getRouteKey()])
            ->fillForm(['catatan_gudang' => 'Segel utuh', 'correction_reason' => 'Catatan terlewat'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Perbaikan tersimpan');

        $this->assertSame(['notes'], array_column($order->corrections()->sole()->changes, 'field'));
        $this->assertSame(['catatan_gudang'], array_column($receipt->corrections()->sole()->changes, 'field'));
        $this->assertSame('tracking-orders/nota/hilang.jpg', $order->refresh()->foto_nota_sj);
        $this->assertSame('purchase-orders/resi/hilang.jpg', $receipt->refresh()->foto_resi);
    }

    public function test_a_required_photo_cannot_be_cleared_but_the_receipt_photo_can(): void
    {
        Storage::fake('public');
        $budi = $this->account('Budi', $this->depo('BANDUNG'));
        $paths = ['tracking-orders/nota/a.jpg', 'tracking-orders/penerima/a.jpg', 'purchase-orders/do/a.jpg', 'purchase-orders/resi/a.jpg', 'purchase-orders/penerimaan/a.jpg'];
        foreach ($paths as $path) {
            Storage::disk('public')->put($path, UploadedFile::fake()->image('a.jpg')->getContent());
        }
        $order = $this->sj($budi, ['foto_nota_sj' => $paths[0], 'foto_penerima' => $paths[1]]);
        $receipt = $this->po($budi, ['foto_do' => $paths[2], 'foto_resi' => $paths[3], 'foto_penerimaan' => $paths[4]]);
        $this->defaultRoute([]);
        $this->actingAs($budi);

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['foto_nota_sj' => null, 'correction_reason' => 'Foto salah unggah'])
            ->call('save')
            ->assertHasFormErrors(['foto_nota_sj' => 'Foto Nota tidak boleh dikosongkan. Ganti dengan foto yang benar.']);

        Livewire::test(EditPurchaseOrder::class, ['record' => $receipt->getRouteKey()])
            ->fillForm(['foto_penerimaan' => null, 'correction_reason' => 'Foto salah unggah'])
            ->call('save')
            ->assertHasFormErrors(['foto_penerimaan' => 'Foto Penerimaan tidak boleh dikosongkan. Ganti dengan foto yang benar.']);

        Livewire::test(EditPurchaseOrder::class, ['record' => $receipt->getRouteKey()])
            ->fillForm(['foto_resi' => null, 'correction_reason' => 'Foto resi salah unggah'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($paths[0], $order->refresh()->foto_nota_sj);
        $this->assertSame([$paths[4], null], [$receipt->refresh()->foto_penerimaan, $receipt->foto_resi]);
        $this->assertSame(['foto_resi'], array_column($receipt->corrections()->sole()->changes, 'field'));
    }

    public function test_deleting_follows_the_route_and_keeps_a_snapshot(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $order = $this->sj($budi);
        $this->actingAs($budi);

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('delete', data: ['reason' => ''])
            ->assertHasActionErrors(['reason' => 'required']);

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('delete', data: ['reason' => 'Dobel dengan SJ lain'])
            ->assertHasNoActionErrors()
            ->assertNotified('Penghapusan dikirim. Menunggu persetujuan.');

        $this->assertModelExists($order);
        $correction = $order->pendingCorrection();
        $this->assertTrue($correction->isDelete());
        $this->assertContains(['field' => 'no_sj', 'label' => 'No. SJ', 'old' => '2610006866', 'new' => null], $correction->changes);

        $this->corrections()->approve($correction, $rina);

        $this->assertModelMissing($order);
        $this->assertSame(['SJ 2610006866', Correction::STATUS_APPROVED], [$correction->fresh()->record_label, $correction->fresh()->status]);
    }

    public function test_super_admin_deletes_at_once_also_in_bulk(): void
    {
        $budi = $this->account('Budi', $this->depo('BANDUNG'));
        $first = $this->sj($budi);
        $second = $this->sj($budi, ['no_sj' => '2610000002']);
        $this->actingAs($this->superAdmin());

        Livewire::test(ListTrackingOrders::class)
            ->selectTableRecords([$first->id, $second->id])
            ->callAction(TestAction::make('delete')->table()->bulk(), data: ['reason' => 'Data uji coba'])
            ->assertHasNoActionErrors()
            ->assertNotified('Data dihapus');

        $this->assertModelMissing($first);
        $this->assertModelMissing($second);
        $this->assertSame([Correction::STATUS_APPLIED, Correction::STATUS_APPLIED], Correction::query()->pluck('status')->all());
        $this->assertSame(['Data uji coba'], Correction::query()->distinct()->pluck('reason')->all());
    }

    public function test_choosing_the_po_in_the_panel_follows_the_same_rules(): void
    {
        Queue::fake();
        $bandung = $this->depo('BANDUNG');
        $gita = $this->account('Gita', $bandung, 'gudang');
        $this->account('Rina', $bandung, 'admin');
        $receipt = $this->po($gita);
        $other = $this->po($gita, ['no_do' => 'DO-0002']);
        PurchaseOrderArsipLink::factory()->sent()->create(['purchase_order_id' => $other->id, 'arsip_program_id' => '935', 'po_sj_number' => '2612000274']);
        Cache::put('scm-arsip:purchase-order:936', ['program_id' => '936', 'no_po' => '2612000275', 'nama_supplier' => null, 'badan_usaha' => null, 'kode_gudang' => null]);
        $this->actingAs($gita);

        // PO pertama: alasannya sudah terisi dan langsung tersimpan
        Livewire::test(ListPurchaseOrders::class)
            ->callAction(TestAction::make('chooseArsipPurchaseOrders')->table($receipt), data: ['programs' => ['936']])
            ->assertHasNoActionErrors()
            ->assertNotified('PO disimpan');

        $this->assertSame('2612000275', $receipt->refresh()->no_po);
        $this->assertSame('Memilih PO di SCM Arsip', $receipt->corrections()->sole()->reason);

        Livewire::test(ListPurchaseOrders::class)
            ->callAction(TestAction::make('chooseArsipPurchaseOrders')->table($other), data: ['programs' => ['936'], 'reason' => 'PO salah badan usaha'])
            ->assertHasNoActionErrors()
            ->assertNotified('Perubahan PO dikirim. Menunggu persetujuan.');

        $this->assertSame(['935'], $other->arsipLinks()->pluck('arsip_program_id')->all());
    }

    public function test_the_perbaikan_menu_shows_whose_turn_it_is_and_decides_there(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $oki = $this->account('Oki', $this->depo('CIREBON'), 'admin');
        $order = $this->sj($budi);
        $correction = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);

        $this->actingAs($budi)->get(CorrectionResource::getUrl('index'))->assertForbidden();

        $this->actingAs($oki);
        $this->assertNull(CorrectionResource::getNavigationBadge());
        Livewire::test(ListCorrections::class)->assertCanNotSeeTableRecords([$correction]);

        $this->actingAs($rina);
        $this->assertSame('1', CorrectionResource::getNavigationBadge());
        Livewire::test(ListCorrections::class)
            ->assertCanSeeTableRecords([$correction])
            ->mountAction(TestAction::make('approve')->table($correction))
            ->assertMountedActionModalSee(['Salah ketik nomor', '2610006866', '2610006868', 'Admin depo BANDUNG'])
            ->setActionData(['note' => 'Sesuai foto'])
            ->callMountedAction()
            ->assertNotified('Perbaikan disetujui dan diterapkan');

        $this->assertSame('2610006868', $order->refresh()->no_sj);
        $this->assertNull(CorrectionResource::getNavigationBadge());

        $second = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Nama penerima salah', ['nama_penerima' => 'Rini']);
        Livewire::test(ListCorrections::class)
            ->callAction(TestAction::make('reject')->table($second), data: ['note' => ''])
            ->assertHasActionErrors(['note' => 'required']);
    }

    public function test_on_a_phone_the_decision_is_in_the_detail_opened_from_the_row(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $dewi = $this->account('Dewi');
        $this->defaultRoute([$this->depoAdminStep(), $this->usersStep($dewi)]);
        $order = $this->sj($budi);
        $correction = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $this->actingAs($rina);

        $page = Livewire::test(ListCorrections::class);
        $this->assertSame('detail', $page->instance()->getTable()->getRecordAction($correction));
        $this->assertSame('md', $page->instance()->getTable()->getColumn('reason')->getVisibleFrom());

        // Langkah sesudah giliran ini belum menunggu siapa pun
        $page->mountAction(TestAction::make('detail')->table($correction))
            ->assertMountedActionModalSee(['Menunggu', 'Belum']);

        Livewire::test(ListCorrections::class)
            ->assertActionVisible([TestAction::make('detail')->table($correction), TestAction::make('approve')])
            ->assertActionHidden([TestAction::make('detail')->table($correction), TestAction::make('cancelCorrection')])
            ->callAction([TestAction::make('detail')->table($correction), TestAction::make('approve')])
            ->assertNotified('Disetujui, lanjut ke Dewi')
            ->assertDispatched(CorrectionActions::DECIDED);

        $this->actingAs($dewi);
        Livewire::test(ListCorrections::class)
            ->callAction([TestAction::make('detail')->table($correction), TestAction::make('reject')], data: ['note' => 'Foto tidak mendukung'])
            ->assertNotified('Perbaikan ditolak');

        $this->assertSame(
            'Disetujui Rina (langkah Admin depo BANDUNG) · Ditolak Dewi (langkah Dewi)',
            CorrectionResource::stepsSummary($correction->fresh()->load('steps')),
        );
    }

    public function test_the_requester_cancels_in_the_history_tab_and_the_page_reloads_its_data(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $rina = $this->account('Rina', $bandung, 'admin');
        $order = $this->sj($budi);
        $this->actingAs($budi);

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->fillForm(['no_sj' => '2610006868', 'correction_reason' => 'Salah ketik nomor'])
            ->call('save')
            ->assertDispatched(CorrectionHistoryRelationManager::SAVED);
        $pending = $order->pendingCorrection();

        Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('batalkan di tab Riwayat Perubahan');
        Livewire::actingAs($rina)->test(EditTrackingOrder::class, ['record' => $order->getRouteKey()])
            ->assertDontSee('batalkan di tab Riwayat Perubahan');
        $this->actingAs($budi);

        $tab = ['ownerRecord' => $order, 'pageClass' => EditTrackingOrder::class];
        Livewire::actingAs($rina)->test(CorrectionHistoryRelationManager::class, $tab)
            ->assertActionHidden(TestAction::make('cancelCorrection')->table($pending));

        Livewire::actingAs($budi)->test(CorrectionHistoryRelationManager::class, $tab)
            ->assertActionHidden(TestAction::make('approve')->table($pending))
            ->callAction(TestAction::make('cancelCorrection')->table($pending))
            ->assertNotified('Pengajuan dibatalkan')
            ->assertDispatched(CorrectionActions::DECIDED);

        $this->assertSame(Correction::STATUS_CANCELLED, $pending->fresh()->status);

        // Diputuskan di tempat lain: halaman ubah memuat ulang isi data begitu menerima event-nya
        $page = Livewire::test(EditTrackingOrder::class, ['record' => $order->getRouteKey()]);
        $approved = $this->corrections()->submit($order->refresh(), $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $this->corrections()->approve($approved, $rina);
        $page->dispatch(CorrectionActions::DECIDED)->assertSchemaStateSet(['no_sj' => '2610006868']);

        // Penghapusan yang disetujui dari tab riwayat membawa halaman kembali ke daftar
        $deletion = $this->corrections()->submitDelete($order->refresh(), $budi, 'Dobel dengan SJ lain');
        Livewire::actingAs($rina)->test(CorrectionHistoryRelationManager::class, $tab)
            ->callAction(TestAction::make('approve')->table($deletion))
            ->assertNotDispatched(CorrectionActions::DECIDED)
            ->assertRedirect(TrackingOrderResource::getUrl('index'));
        $this->assertNull($order->fresh());
    }

    public function test_super_admin_can_filter_all_waiting_corrections(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $this->account('Rina', $bandung, 'admin');
        $correction = $this->corrections()->submit($this->sj($budi), $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $this->actingAs($this->superAdmin());

        Livewire::test(ListCorrections::class)
            ->assertCanNotSeeTableRecords([$correction])
            ->set('activeTab', 'semua_menunggu')
            ->assertCanSeeTableRecords([$correction]);
    }

    public function test_only_super_admin_manages_approval_routes_and_the_default_stays(): void
    {
        $bandung = $this->depo('BANDUNG');
        $dewi = $this->account('Dewi');
        $this->actingAs($this->account('Rina', $bandung, 'admin'))->get(ManageApprovalRoutes::getUrl())->assertForbidden();

        $this->actingAs($this->superAdmin());
        $default = ApprovalRoute::query()->sole();

        Livewire::test(ManageApprovalRoutes::class)
            ->assertSee('Semua depo, SJ dan PO: Admin depo')
            ->assertActionHidden(TestAction::make('delete')->table($default))
            ->callAction('create', data: [
                'depo_id' => $bandung->id,
                'kind' => Correction::TYPE_PURCHASE_ORDER,
                'steps' => [['type' => 'depo_admin'], ['type' => 'users', 'user_ids' => [$dewi->id]]],
            ])
            ->assertHasNoActionErrors()
            ->assertSee('BANDUNG, PO: Admin depo, lalu Dewi');

        $this->assertSame([['type' => 'depo_admin'], ['type' => 'users', 'user_ids' => [$dewi->id]]], ApprovalRoute::query()->where('depo_id', $bandung->id)->sole()->steps);
        $this->assertFalse($default->delete());
    }

    public function test_the_edit_page_shows_the_change_history_tab_next_to_verifikasi_nota(): void
    {
        $bandung = $this->depo('BANDUNG');
        $budi = $this->account('Budi', $bandung);
        $this->account('Rina', $bandung, 'admin');
        $order = $this->sj($budi);
        $applied = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Jumlah koli terlewat', ['notes' => '4 koli']);
        $pending = $this->corrections()->submit($order, $budi, Correction::CHANNEL_APP, 'Salah ketik nomor', ['no_sj' => '2610006868']);
        $this->actingAs($budi);

        Livewire::test(CorrectionHistoryRelationManager::class, ['ownerRecord' => $order, 'pageClass' => EditTrackingOrder::class])
            ->assertCanSeeTableRecords([$applied, $pending])
            ->assertSee('Jumlah koli terlewat')
            ->assertSee('Giliran: Admin depo BANDUNG');

        $this->assertSame('Riwayat Perubahan', CorrectionHistoryRelationManager::getTitle($order, EditTrackingOrder::class));
        $this->assertSame('Verifikasi Nota', RevisionsRelationManager::getTitle($order, EditTrackingOrder::class));
        $this->assertInstanceOf(TrackingOrder::class, $applied->correctable);
    }
}
