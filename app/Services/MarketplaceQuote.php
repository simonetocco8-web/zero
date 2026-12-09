<?php

namespace App\Services;

use App\Models\CustomerAddress;
use App\Models\InventoryItem;
use App\Models\Retailer;
use App\Models\User;
use App\Services\Shipping\ShippingQuoteService;
use App\Support\MoneyMath;
use Brick\Math\BigInteger;
use Illuminate\Support\Facades\DB;

class MarketplaceQuote
{
    public function __construct(private MarketplaceCart $carts) {}

    public function build(User $user, array $modes, ?CustomerAddress $address = null, bool $locking = false): array
    {
        app(MarketplaceEconomicRules::class)->sale();
        $cart = $this->carts->cart($user);
        $modes = array_map(fn ($mode) => (string) $mode, $modes);
        $itemsQuery = $cart->items()->orderBy('inventory_item_id');
        if ($locking) {
            $itemsQuery->lockForUpdate();
        }$items = $itemsQuery->get();
        if ($items->isEmpty()) {
            $this->carts->fail('cart', 'Il carrello è vuoto.');
        }
        if ($address && $address->user_id !== $user->id) {
            $this->carts->fail('address_id', 'Indirizzo non autorizzato.');
        }
        $groups = [];
        $total = BigInteger::zero();
        $subtotal = BigInteger::zero();
        $allTax = BigInteger::zero();
        $allBase = BigInteger::zero();
        $provisional = false;
        $taxes = app(MarketplaceTaxSnapshot::class);
        $commissions = app(MarketplaceCommission::class);
        $commissionRate = $commissions->saleRate();
        foreach ($items as $item) {
            $productQuery = InventoryItem::with('retailer');
            if ($locking) {
                $productQuery->lockForUpdate();
            }$p = $productQuery->findOrFail($item->inventory_item_id);
            if ($locking) {
                $p->setRelation('retailer', Retailer::lockForUpdate()->findOrFail($p->retailer_id));
            }$mode = $modes[$p->retailer_id] ?? $item->delivery_mode;
            $this->carts->validate($user, $p, $item->quantity_milliunits, $mode);
            if ($mode === 'shipping' && ! config('shipping.enabled') && ($item->shipping_quote_id || $item->shipping_pricing_mode === 'dynamic')) {
                $this->carts->fail('shipping', 'Quotazione dinamica sospesa. Scegli il ritiro o attendi la riattivazione; nessuna tariffa manuale sostitutiva.');
            }
            if ($mode === 'shipping' && ! $address) {
                $this->carts->fail('address_id', 'Scegli o aggiungi un indirizzo per la spedizione.');
            }
            $gross = MoneyMath::lineTotalCents($p->zero_price_cents, $item->quantity_milliunits);
            $selectedShipping = null;
            $cost = $mode === 'shipping' ? $p->shipping_cost_cents : 0;
            if ($mode === 'shipping' && config('shipping.enabled')) {
                $shippingService = app(ShippingQuoteService::class);
                $shippingService->checkoutAllowed();
                $shipmentItems = $items->filter(fn ($row) => $row->product->retailer_id === $p->retailer_id);
                $references = $shipmentItems->pluck('shipping_quote_id')->unique();
                if ($references->count() !== 1 || ! $references->first()) {
                    $shippingService->fail('Scegli una tariffa per tutti i prodotti del rivenditore.');
                }
                $shipment = $shipmentItems->map(fn ($row) => ['product' => $locking ? InventoryItem::lockForUpdate()->findOrFail($row->inventory_item_id) : $row->product, 'quantity_milliunits' => $row->quantity_milliunits])->all();
                $selectedShipping = $shippingService->valid($user, $references->first(), $p->retailer, $shipment, $address->toArray(), 'sale', $locking);
                $cost = $item->id === $shipmentItems->first()->id ? $selectedShipping->rate['final_cents'] : 0;
            }
            $fiscal = $taxes->amount($gross, $p->vat_treatment, $p->vat_rate_basis_points, $p->vatLabel());
            $shippingFiscal = null;
            if ($cost !== null) {
                if ($cost === 0) {
                    $shippingFiscal = $taxes->amount(0, 'not_applicable', null, 'Nessun costo per questa riga');
                } elseif ($selectedShipping) {
                    $rateTax = $selectedShipping->rate['tax_treatment'] ?? null;
                    $shippingFiscal = $taxes->amount($cost, $rateTax, $selectedShipping->rate['tax_rate_basis_points'] ?? null, 'Trasporto quotato');
                } else {
                    $shippingFiscal = $taxes->amount($cost, $p->shipping_vat_treatment, $p->shipping_vat_rate_basis_points, config('marketplace.vat_treatments.'.$p->shipping_vat_treatment) ?? 'IVA da definire');
                }
                $shippingFiscal['input_amount_cents'] = $cost;
            }
            $sellerShippingCost = $shippingFiscal['gross_cents'] ?? $cost;
            // Seller-paid transport is recorded separately from the buyer's taxable order.
            $base = $fiscal['taxable_cents'];
            $tax = $fiscal['tax_cents'];
            $taxable = $base;
            $due = $fiscal['gross_cents'] ?? $gross;
            $uncertain = $fiscal['provisional'];
            $line = ['inventory_item_id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'unit' => $p->unit, 'unit_price_cents' => $p->zero_price_cents, 'quantity_milliunits' => $item->quantity_milliunits, 'subtotal_cents' => $gross, 'shipping_cost_cents' => 0, 'tax_cents' => $tax, 'taxable_cents' => $taxable, 'total_cents' => $due, 'commission_basis_points' => $commissionRate, 'commission_cents' => $uncertain ? null : MoneyMath::commissionCents($base, $commissionRate), 'tax_snapshot' => array_replace($fiscal, ['provisional' => $uncertain]) + ['policy' => 'explicit_product_vat_v1', 'input_amount_cents' => $gross, 'issuer_retailer_id' => $p->retailer_id, 'shipping_tax' => $taxes->amount(0, 'not_applicable', null, 'Trasporto a carico del venditore'), 'commission_base_cents' => $base], 'product_snapshot' => ['seller_shipping_cost_cents' => $sellerShippingCost, 'seller_shipping_tax' => $shippingFiscal, 'shipping_quote' => $selectedShipping ? ['id' => $selectedShipping->id, 'fingerprint' => $selectedShipping->fingerprint, 'rate' => $selectedShipping->rate, 'parcels' => $selectedShipping->request_snapshot['parcels'], 'origin' => $selectedShipping->request_snapshot['origin']] : null, 'brand' => $p->brand, 'ean' => $p->ean, 'category' => $p->categoryRecord?->name ?? $p->category, 'retailer_name' => $p->retailer->company_name, 'delivery_notes' => $p->delivery_notes, 'available_quantity_milliunits' => app(StockReservations::class)->available($p), 'pickup_available' => $p->pickup_available, 'shipping_available' => $p->shipping_available]];
            if (! isset($groups[$p->retailer_id])) {
                $groups[$p->retailer_id] = ['retailer_id' => $p->retailer_id, 'retailer_snapshot' => ['seller_role' => 'merchandise_seller', 'id' => $p->retailer_id, 'name' => $p->retailer->company_name, 'vat_number' => $p->retailer->vat_number, 'city' => $p->retailer->city], 'delivery_mode' => $mode, 'address_snapshot' => $mode === 'shipping' ? $address->only(['recipient_name', 'company', 'address_line_1', 'address_line_2', 'postal_code', 'city', 'province', 'country_code', 'phone']) : null, 'items' => [], 'subtotal_cents' => 0, 'shipping_cents' => 0, 'tax_cents' => 0, 'taxable_cents' => 0, 'total_cents' => 0, 'totals_provisional' => false, 'funds_flow_snapshot' => ['policy' => 'approved_sales_v2', 'merchandise_seller_id' => $p->retailer_id, 'commission_basis_points' => $commissionRate, 'commission_base' => 'taxable_goods_excluding_shipping_existing_convention', 'commission_tax' => ['issuer' => 'ZeroMagazzino', 'recipient_retailer_id' => $p->retailer_id, 'rate_basis_points' => null, 'tax_cents' => null, 'gross_cents' => null], 'shipping_payer' => 'seller', 'seller_shipping_cost_cents' => 0, 'psp_cost_cents' => null]];
            }
            if ($groups[$p->retailer_id]['delivery_mode'] !== $mode) {
                $this->carts->fail('delivery_mode', 'Scegli una modalità unica per ciascun rivenditore.');
            }
            $g = &$groups[$p->retailer_id];
            $g['items'][] = $line;
            $groupShippingCost = $g['funds_flow_snapshot']['seller_shipping_cost_cents'];
            $g['funds_flow_snapshot']['seller_shipping_cost_cents'] = $groupShippingCost === null || $sellerShippingCost === null
                ? null
                : BigInteger::of($groupShippingCost)->plus($sellerShippingCost)->toInt();
            foreach (['subtotal_cents' => $gross, 'tax_cents' => $tax, 'taxable_cents' => $taxable, 'total_cents' => $line['total_cents']] as $key => $amount) {
                $g[$key] = $amount === null || $g[$key] === null ? null : BigInteger::of($g[$key])->plus($amount)->toInt();
            }$g['totals_provisional'] = $g['totals_provisional'] || $uncertain;
            unset($g);
            $total = $total->plus($line['total_cents']);
            $subtotal = $subtotal->plus($gross);
            if ($tax !== null) {
                $allTax = $allTax->plus($tax);
            }if ($taxable !== null) {
                $allBase = $allBase->plus($taxable);
            }$provisional = $provisional || $uncertain;
        }

        foreach ($groups as &$group) {
            $fees = collect($group['items'])->pluck('commission_cents');
            $feeTotal = $fees->containsStrict(null) ? null : BigInteger::sum(...$fees->all())->toInt();
            $bases = collect($group['items'])->map(fn ($line) => $line['tax_snapshot']['commission_base_cents']);
            $group['funds_flow_snapshot']['commission_base_cents'] = $bases->containsStrict(null) ? null : BigInteger::sum(...$bases->all())->toInt();
            $group['funds_flow_snapshot']['commission_tax'] = $feeTotal === null ? $group['funds_flow_snapshot']['commission_tax'] : $commissions->serviceTax($feeTotal, $group['retailer_id']);
            $group['funds_flow_snapshot']['recipient_stripe_account_id'] = DB::table('marketplace_connected_accounts')->where('retailer_id', $group['retailer_id'])->value('stripe_account_id');
            $group['funds_flow_snapshot']['funds_flow'] = config('marketplace.economic_rules.funds_flow');
            $group['funds_flow_snapshot'] += ['gross_receivable_cents' => $group['total_cents'], 'commission_cents' => $feeTotal, 'seller_net_before_psp_and_commission_tax_cents' => $feeTotal === null ? null : $group['total_cents'] - $feeTotal];
        }
        unset($group);

        return ['groups' => array_values($groups), 'currency' => 'EUR', 'subtotal_cents' => $subtotal->toInt(), 'shipping_cents' => 0, 'tax_cents' => $provisional ? null : $allTax->toInt(), 'taxable_cents' => $provisional ? null : $allBase->toInt(), 'total_cents' => $total->toInt(), 'totals_provisional' => $provisional];
    }

    public function hash(array $quote): string
    {
        return hash('sha256', json_encode($quote, JSON_THROW_ON_ERROR));
    }
}
