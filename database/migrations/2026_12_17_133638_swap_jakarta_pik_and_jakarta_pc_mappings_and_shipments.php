<?php

use App\Models\CsaShipment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Kode gudang online Jakarta yang seharusnya masuk cabang JAKARTA PC.
     *
     * @var list<string>
     */
    private const ONLINE_WAREHOUSE_CODES = ['WMONL', 'GBO', 'GTO'];

    public function up(): void
    {
        $now = now();

        // 1. Pastikan Master Mapping Gudang sesuai: GMJKT (MSI Jakarta) -> JAKARTA PIK, WMONL & GBO (Online) -> JAKARTA PC
        DB::table('warehouse_mappings')
            ->whereRaw('UPPER(csa_code) = ?', ['GMJKT'])
            ->update([
                'target_sheet' => 'JAKARTA PIK',
                'updated_at' => $now,
            ]);

        DB::table('warehouse_mappings')
            ->whereIn(DB::raw('UPPER(csa_code)'), ['WMONL', 'GBO'])
            ->update([
                'target_sheet' => 'JAKARTA PC',
                'updated_at' => $now,
            ]);

        // 2. Pindahkan data penjualan Jakarta non-online (GMJKT, GJKT, GKMPPAJK, dll.) dari JAKARTA PC -> JAKARTA PIK
        DB::table('csa_shipments')
            ->where('source', CsaShipment::SOURCE_CSA)
            ->where('target_sheet', 'JAKARTA PC')
            ->whereNotIn(DB::raw("UPPER(COALESCE(kode_gudang, ''))"), self::ONLINE_WAREHOUSE_CODES)
            ->whereRaw("UPPER(COALESCE(kode_gudang, '')) NOT LIKE ?", ['ON-%'])
            ->whereRaw("UPPER(COALESCE(nama_gudang, '')) NOT LIKE ?", ['%ONLINE%'])
            ->update([
                'target_sheet' => 'JAKARTA PIK',
                'updated_at' => $now,
            ]);

        // 3. Pindahkan data penjualan gudang Online (GBO, GTO, WMONL, ON-*, atau nama gudang mengandung ONLINE)
        //    dari JAKARTA PIK -> JAKARTA PC. Baris Realisasi TO GMJKT & G01 (Oraimo PIK) tetap di JAKARTA PIK.
        DB::table('csa_shipments')
            ->where('source', CsaShipment::SOURCE_CSA)
            ->where('target_sheet', 'JAKARTA PIK')
            ->where(function (Builder $query): void {
                $query
                    ->whereIn(DB::raw("UPPER(COALESCE(kode_gudang, ''))"), self::ONLINE_WAREHOUSE_CODES)
                    ->orWhereRaw("UPPER(COALESCE(kode_gudang, '')) LIKE ?", ['ON-%'])
                    ->orWhereRaw("UPPER(COALESCE(nama_gudang, '')) LIKE ?", ['%ONLINE%']);
            })
            ->update([
                'target_sheet' => 'JAKARTA PC',
                'updated_at' => $now,
            ]);

        CsaShipment::flushLookupCache();
    }

    public function down(): void
    {
        // Perbaikan data cabang tidak dikembalikan ke pemetaan yang terbalik.
    }
};
