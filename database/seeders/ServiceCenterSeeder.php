<?php

namespace Database\Seeders;

use App\Models\ServiceCenter;
use Illuminate\Database\Seeder;

class ServiceCenterSeeder extends Seeder
{
    public const DEMO_NAME = 'Dummy · Service Center Demo';

    public function run(): void
    {
        ServiceCenter::firstOrCreate(['name' => self::DEMO_NAME], [
            'address' => 'Jl. Contoh No. 1, Kota Demo',
            'whatsapp' => '628000',
            'is_active' => false,
        ]);
    }
}
