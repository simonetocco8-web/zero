<?php

// Initial catalog defaults. Persisted plan rows are the runtime source of truth.
return [
    'free' => [
        'name' => 'FREE',
        'currency' => 'EUR',
        'monthly_price_cents' => 0,
        'annual_price_cents' => 0,
        'max_items' => null,
        'max_inventory_value_cents' => null,
        'exchange_available' => true,
        'commission_basis_points' => config('marketplace.economic_rules.sale_commission_basis_points'),
    ],
];
