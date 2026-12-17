<?php

use App\Models\CsaShipment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('expeditions')
            ->whereRaw('UPPER(code) = ?', ['TEBAEXPRES'])
            ->orWhereRaw('UPPER(name) IN (?, ?)', ['TEBA EXPRESS', 'TEBA EXPRES'])
            ->exists();

        if (! $exists) {
            $now = now();

            DB::table('expeditions')->insert([
                'name' => 'TEBA EXPRESS',
                'code' => 'TEBAEXPRES',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        CsaShipment::flushLookupCache();
    }

    public function down(): void
    {
        DB::table('expeditions')
            ->where('code', 'TEBAEXPRES')
            ->where('name', 'TEBA EXPRESS')
            ->delete();

        CsaShipment::flushLookupCache();
    }
};
