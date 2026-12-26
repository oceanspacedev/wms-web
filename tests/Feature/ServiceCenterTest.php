<?php

namespace Tests\Feature;

use App\Filament\Resources\DealerReturnCategories\Pages\ManageDealerReturnCategories;
use App\Filament\Resources\DealerReturns\Pages\ManageDealerReturns;
use App\Filament\Resources\ServiceCenters\Pages\ManageServiceCenters;
use App\Jobs\SendDealerReturnWhatsAppJob;
use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use App\Models\ServiceCenter;
use App\Models\User;
use App\Services\DealerReturnService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ServiceCenterTest extends TestCase
{
    use RefreshDatabase;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->reviewer = User::factory()->create(['depo_id' => null]);
        $this->reviewer->givePermissionTo(['ViewAny:DealerReturn', 'View:DealerReturn', 'Update:DealerReturn']);
        $this->actingAs($this->reviewer);
    }

    public function test_master_requires_separate_permissions_and_saves_valid_contacts(): void
    {
        $this->get(route('filament.admin.resources.master-service-center.index'))->assertForbidden();
        $this->reviewer->givePermissionTo('ViewAny:ServiceCenter');
        Livewire::test(ManageServiceCenters::class)->assertActionHidden('create');
        $this->reviewer->givePermissionTo(['Create:ServiceCenter', 'Update:ServiceCenter']);
        Livewire::test(ManageServiceCenters::class)
            ->callAction('create', data: ['whatsapp' => 'abc'])
            ->assertHasActionErrors(['name' => 'required', 'address' => 'required', 'whatsapp' => 'regex']);
        Livewire::test(ManageServiceCenters::class)
            ->callAction('create', data: ['name' => 'SC Timur', 'address' => 'Jl. Melati 20', 'whatsapp' => '081234567890'])
            ->assertHasNoActionErrors();
        $center = ServiceCenter::sole();
        $this->assertTrue($center->is_active);
        $this->assertSame('6281234567890', $center->whatsapp);
        Livewire::test(ManageServiceCenters::class)
            ->callAction(TestAction::make('edit')->table($center), data: ['is_active' => false])
            ->assertHasNoActionErrors()->assertSee('Nonaktif');
        $this->assertFalse($center->refresh()->is_active);
    }

    public function test_only_dap_starts_with_referrals_and_each_subcategory_can_override_its_setting(): void
    {
        $this->assertSame(['DAP'], DealerReturnCategory::where('allows_service', true)->pluck('code')->all());
        $claim = DealerReturn::factory()->create();
        Livewire::test(ManageDealerReturns::class)
            ->mountAction(TestAction::make('review')->table($claim))
            ->assertMountedActionModalDontSee('Arahkan ke Service Center');
        $this->reviewer->givePermissionTo(['ViewAny:DealerReturnCategory', 'Update:DealerReturnCategory', 'Create:DealerReturnCategory']);
        $parent = DealerReturnCategory::where('code', 'DOA')->sole();
        Livewire::test(ManageDealerReturnCategories::class)
            ->callAction(TestAction::make('edit')->table($parent), data: ['allows_service' => true])
            ->assertHasNoActionErrors()
            ->callAction(TestAction::make('addSubcategory')->table($parent), data: ['code' => 'LAYAR', 'name' => 'Layar'])
            ->assertHasNoActionErrors();
        $child = $parent->activeChildren()->sole();
        $this->assertTrue($child->allows_service);
        $child->update(['allows_service' => false]);
        $this->assertTrue($claim->allowsService());
        $claim->subcategory = $child->code;
        $this->assertFalse($claim->allowsService());
    }

    public function test_referral_needs_an_active_center_and_a_note_before_confirmation(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create(['category' => 'DAP']);
        $review = TestAction::make('review')->table($claim);
        $inactive = ServiceCenter::factory()->create(['is_active' => false]);
        Livewire::test(ManageDealerReturns::class)
            ->mountAction($review)
            ->assertMountedActionModalSee('Arahkan ke Service Center')
            ->setActionData(['status' => 'service'])
            ->assertMountedActionModalSee('Belum ada tujuan aktif')
            ->callMountedAction()
            ->assertHasActionErrors(['service_center_id' => 'required', 'note' => 'required']);
        Livewire::test(ManageDealerReturns::class)
            ->callAction($review, data: ['status' => 'service', 'service_center_id' => $inactive->id, 'note' => 'Bawa nota.'])
            ->assertHasActionErrors(['service_center_id']);
        $this->assertSame('pending', $claim->refresh()->status);
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
    }

    public function test_inactive_destination_blocks_confirmation_and_admin_can_choose_another_decision(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $claim = DealerReturn::factory()->create(['category' => 'DAP']);
        $center = ServiceCenter::factory()->create();
        $review = TestAction::make('review')->table($claim);
        $page = Livewire::test(ManageDealerReturns::class)
            ->callAction($review, data: ['status' => 'service', 'service_center_id' => $center->id, 'note' => 'Bawa nota.'])
            ->assertMountedActionModalSee('Ya, arahkan ke servis');
        $center->update(['is_active' => false]);
        $page->callMountedAction(['confirmed' => true])->assertHasActionErrors(['service_center_id']);
        $this->assertSame('pending', $claim->refresh()->status);
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
        $page->call('cancelDecisionConfirmation')
            ->setActionData(['status' => 'approved', 'note' => 'Kirim ke depo.'])
            ->callMountedAction()->assertMountedActionModalSee('Ya, setujui pengiriman')
            ->callMountedAction(['confirmed' => true])->assertHasNoActionErrors();
        $this->assertSame(DealerReturn::AWAITING_SIGNATURES, $claim->refresh()->status);
        $this->assertNull($claim->service_center);
        Queue::assertPushed(SendDealerReturnWhatsAppJob::class, 1);
    }

    public function test_referral_checks_the_category_and_current_center_even_outside_filament(): void
    {
        Queue::fake([SendDealerReturnWhatsAppJob::class]);
        $center = ServiceCenter::factory()->create();
        $inactive = ServiceCenter::factory()->create(['is_active' => false]);
        foreach ([['DOA', $center, 'status'], ['DAP', $inactive, 'service_center_id'], ['DAP', null, 'service_center_id']] as [$code, $destination, $field]) {
            $claim = DealerReturn::factory()->create(['category' => $code]);
            try {
                app(DealerReturnService::class)->review($claim, 'service', 'Bawa nota.', $this->reviewer, $destination);
                $this->fail('Arahan tidak valid tersimpan.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
            $this->assertSame('pending', $claim->refresh()->status);
        }
        Queue::assertNotPushed(SendDealerReturnWhatsAppJob::class);
    }

    public function test_confirmed_referral_is_final_and_preserves_contact_in_dealer_status_and_notification(): void
    {
        config(['services.whatsapp_gateway.url' => 'https://wag.test', 'services.whatsapp_gateway.token' => 'testing']);
        Http::fake(['https://wag.test/api/v1/messages' => Http::response(['ok' => true], 202)]);
        $claim = DealerReturn::factory()->create(['category' => 'DAP']);
        $other = DealerReturn::factory()->create();
        $center = ServiceCenter::factory()->create(['name' => 'SC Barat', 'address' => 'Jl. Anggrek 10', 'whatsapp' => '6285555555555']);
        $review = TestAction::make('review')->table($claim);
        $page = Livewire::test(ManageDealerReturns::class)
            ->callAction($review, data: ['status' => 'service', 'service_center_id' => $center->id, 'note' => 'Bawa kartu garansi.'])
            ->assertHasNoErrors()->assertActionMounted($review)
            ->assertMountedActionModalSee(['SC Barat', 'Jl. Anggrek 10', 'Ya, arahkan ke servis']);
        $this->assertSame('pending', $claim->refresh()->status);
        Http::assertNothingSent();
        $center->update(['name' => 'SC Barat Baru']);
        $page->callMountedAction(['confirmed' => true])->assertActionMounted($review)
            ->assertMountedActionModalSee('SC Barat Baru');
        Http::assertNothingSent();
        $page->callMountedAction(['confirmed' => true])->assertHasNoActionErrors()->assertSet('mountedActions', []);
        $this->assertSame('service', $claim->refresh()->reviewStatus());
        $this->assertNull($claim->active_imei);
        $this->assertSame($center->contact(), $claim->service_center);
        $this->assertFalse($this->reviewer->can('update', $claim));
        $center->update(['name' => 'SC Pindah', 'address' => 'Jl. Mawar 1', 'is_active' => false]);
        Livewire::test(ManageDealerReturns::class)->filterTable('status', 'service')
            ->assertCanSeeTableRecords([$claim])->assertCanNotSeeTableRecords([$other])
            ->assertActionHidden($review)
            ->mountAction(TestAction::make('detail')->table($claim))
            ->assertMountedActionModalSee(['SC Barat Baru', 'Jl. Anggrek 10', 'Bawa kartu garansi.']);
        auth()->logout();
        $instructions = 'Anda bisa menghubungi Service Center melalui WhatsApp atau langsung membawa unit ke alamat berikut.';
        $this->get(route('returns.status', $claim->token))->assertOk()
            ->assertSee($instructions)
            ->assertSee(['Diarahkan ke Service Center', 'SC Barat Baru', 'Jl. Anggrek 10', 'https://wa.me/6285555555555', 'Bawa kartu garansi.', 'Jangan kirim unit ke depo.'])
            ->assertDontSee(['SC Pindah', 'Petunjuk pengiriman', 'Tunggu persetujuan admin']);
        $this->withSession(['dealer_return_phone' => $claim->phone])->get(route('returns.track'))
            ->assertOk()->assertSee(['Diarahkan ke Service Center', 'SC Barat Baru'])->assertDontSee('SC Pindah');
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($claim, $instructions): bool {
            $message = $request['message']['text'];

            return $request['recipient']['value'] === $claim->phone
                && str_contains($message, $instructions)
                && str_contains($message, 'SC Barat Baru')
                && str_contains($message, 'Jl. Anggrek 10')
                && str_contains($message, 'https://wa.me/6285555555555')
                && str_contains($message, 'Bawa kartu garansi.')
                && str_contains($message, 'Jangan kirim unit ke depo.')
                && ! str_contains($message, 'Silakan kirim unit');
        });
    }
}
