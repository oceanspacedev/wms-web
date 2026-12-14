<?php

use App\Models\CsaShipment;
use App\Services\BadanUsahaResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('badan_usahas')
            ->where('kode', 'CSO')
            ->orWhere('nama', 'CS ONLINE')
            ->exists();

        if (! $exists) {
            $now = now();

            DB::table('badan_usahas')->insert([
                'kode' => 'CSO',
                'nama' => 'CS ONLINE',
                'aliases' => json_encode(['COMPLETE ONLINE', 'CS ONLINE']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        app(BadanUsahaResolver::class)->flush();
        CsaShipment::flushLookupCache();
    }

    public function down(): void
    {
        DB::table('badan_usahas')
            ->where('kode', 'CSO')
            ->where('nama', 'CS ONLINE')
            ->delete();

        app(BadanUsahaResolver::class)->flush();
        CsaShipment::flushLookupCache();
    }
};
