<?php

namespace Database\Seeders;

use App\Billing\Demo\Catalog;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Plans and coupons; no customers. */
    public function run(): void
    {
        Catalog::install();
    }
}
