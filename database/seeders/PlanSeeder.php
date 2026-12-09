<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('plans') as $code => $attributes) {
            // Re-running seeders never overwrites a plan customized in the database.
            Plan::firstOrCreate(['code' => $code], $attributes);
        }

        // Preserve the legacy reference for historical records and recurring webhook reconciliation.
        Plan::firstOrCreate(['code' => 'pro'], [
            'name' => 'PRO', 'currency' => 'EUR', 'monthly_price_cents' => 6900,
            'annual_price_cents' => 49900, 'exchange_available' => true,
            'commission_basis_points' => 50, 'is_active' => false,
        ]);
    }
}
