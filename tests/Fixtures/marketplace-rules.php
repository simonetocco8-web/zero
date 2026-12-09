<?php

// Explicit fake-only regression fixture. Never loaded by application bootstrap.
return [
    'marketplace.external_sales_cutover_utc' => '1970-01-01T00:00:00Z',
    'marketplace.economic_rules' => [
        'execution_mode' => 'simulation', 'funds_flow' => 'simulated_vendor_allocations',
        'sale_commission_basis_points' => 500,
        'sale_commission_base' => 'taxable_goods_excluding_shipping',
        'exchange_commission_basis_points' => 500, 'exchange_commission_base' => 'paid_difference', 'exchange_commission_charged_to' => 'payee',
        'vat_rules' => 'descriptive_snapshots_v1', 'invoicing_rules' => 'retailer_goods_platform_service_v1',
        'shipping_rules' => 'seller_sales_sender_exchange_v2', 'cancellation_rules' => 'pre_dispatch_review_v1', 'refund_rules' => 'full_pre_dispatch_review_after_v1',
    ],
    'marketplace.reservation_minutes' => 30,
    'marketplace.exchange_difference_payment_minutes' => 1440,
];
