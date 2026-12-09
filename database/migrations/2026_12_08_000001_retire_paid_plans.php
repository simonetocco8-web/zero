<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $matches = DB::table('plans')->where('code', 'free')->lockForUpdate()->get(['id', 'code']);
            $free = $matches->first();
            if ($matches->count() !== 1 || $free->code !== 'free') {
                throw new RuntimeException('Retire paid plans requires exactly one plan with code free.');
            }

            DB::table('plans')->where('id', '!=', $free->id)->where('is_active', true)->update(['is_active' => false]);
            DB::table('plans')->where('id', $free->id)->update([
                'monthly_price_cents' => 0,
                'annual_price_cents' => 0,
                'max_items' => null,
                'max_inventory_value_cents' => null,
                'exchange_available' => true,
                'commission_basis_points' => 500,
                'is_active' => true,
            ]);
        }, 5);
    }

    public function down(): void
    {
        // Historical plan prices and subscriptions are retained. The commercial transition is forward-only.
    }
};
