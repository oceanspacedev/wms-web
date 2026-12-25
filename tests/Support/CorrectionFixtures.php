<?php

namespace Tests\Support;

use App\Models\ApprovalRoute;
use App\Models\Depo;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\Corrections\CorrectionService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Orang, depo, data, dan jalur persetujuan untuk tes perbaikan SJ dan PO.
 */
trait CorrectionFixtures
{
    /** Izin panel yang dipakai peran kurir, gudang, dan admin depo di produksi. */
    private const PANEL_PERMISSIONS = [
        'ViewAny:TrackingOrder', 'View:TrackingOrder', 'Update:TrackingOrder', 'Delete:TrackingOrder', 'DeleteAny:TrackingOrder',
        'ViewAny:PurchaseOrder', 'View:PurchaseOrder', 'Update:PurchaseOrder', 'Delete:PurchaseOrder', 'DeleteAny:PurchaseOrder',
    ];

    private function depo(string $nama): Depo
    {
        return Depo::factory()->create(['nama' => $nama]);
    }

    /**
     * Akun dengan peran yang boleh membuka panel dan mengubah datanya sendiri.
     */
    private function account(string $name, ?Depo $depo = null, string $role = 'kurir', ?string $whatsapp = null): User
    {
        $user = User::factory()->create(['name' => $name, 'depo_id' => $depo?->id, 'whatsapp_number' => $whatsapp]);
        $user->assignRole($this->role($role));

        return $user;
    }

    private function superAdmin(string $name = 'Super Admin', ?string $whatsapp = null): User
    {
        return $this->account($name, null, 'super_admin', $whatsapp);
    }

    private function role(string $name): Role
    {
        $role = Role::findOrCreate($name, 'web');
        $role->givePermissionTo(array_map(fn (string $permission): Permission => Permission::findOrCreate($permission, 'web'), self::PANEL_PERMISSIONS));

        return $role;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function sj(User $owner, array $attributes = []): TrackingOrder
    {
        return TrackingOrder::create([
            'user_id' => $owner->id,
            'no_sj' => '2610006866',
            'nama_dealer' => 'Toko Abadi',
            'alamat_dealer' => 'Jl. Merdeka 1',
            'jumlah_value_nota' => 1500000,
            'tanggal_nota' => '2026-12-01',
            'tanggal_pengiriman' => '2026-12-02',
            'nama_penerima' => 'Imas',
            'notes' => 'Diterima lengkap',
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function po(User $owner, array $attributes = []): PurchaseOrder
    {
        return PurchaseOrder::factory()->create([
            'user_id' => $owner->id,
            'no_po' => null,
            'no_do' => 'DO-0001',
            'status_penerimaan' => PurchaseOrder::RECEIPT_COMPLETE,
            ...$attributes,
        ]);
    }

    /**
     * Ganti langkah jalur bawaan (semua depo, SJ dan PO).
     *
     * @param  list<array<string, mixed>>  $steps
     */
    private function defaultRoute(array $steps): ApprovalRoute
    {
        $route = ApprovalRoute::query()->whereNull('depo_id')->whereNull('kind')->sole();
        $route->update(['steps' => $steps]);

        return $route;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private function route(?Depo $depo, ?string $kind, array $steps): ApprovalRoute
    {
        return ApprovalRoute::create(['depo_id' => $depo?->id, 'kind' => $kind, 'steps' => $steps]);
    }

    /**
     * @return array{type: string}
     */
    private function depoAdminStep(): array
    {
        return ['type' => 'depo_admin'];
    }

    /**
     * @return array{type: string, user_ids: list<int>}
     */
    private function usersStep(User ...$users): array
    {
        return ['type' => 'users', 'user_ids' => array_map(fn (User $user): int => $user->id, $users)];
    }

    private function corrections(): CorrectionService
    {
        return app(CorrectionService::class);
    }
}
