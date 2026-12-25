<?php

namespace Database\Seeders;

use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

class DealerReturnCategorySeeder extends Seeder
{
    public function run(): void
    {
        $hasName = Schema::hasColumn('dealer_return_categories', 'name');
        foreach (DealerReturn::CATEGORIES as $code => $name) {
            DealerReturnCategory::firstOrCreate(['code' => $code], [
                ...($hasName ? ['name' => $name, 'description' => DealerReturn::CATEGORY_DESCRIPTIONS[$code]] : []),
                'modes' => DealerReturnCategory::defaultModes($code),
                'extras' => $code === 'FRESH' ? [
                    ['label' => 'Alasan retur', 'type' => 'text', 'mode' => 'required'],
                    ['label' => 'Dus tampak depan', 'type' => 'photo', 'mode' => 'required'],
                    ['label' => 'Dus tampak belakang', 'type' => 'photo', 'mode' => 'required'],
                    ['label' => 'Segel pabrik utuh', 'type' => 'photo', 'mode' => 'required'],
                ] : [],
            ]);
        }
    }
}
