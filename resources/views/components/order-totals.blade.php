@props(['data'])
@php
    $summary = app(\App\Services\PurchaseSummary::class)->quoted($data);
    if (is_array($data)) {
        $fees = collect($data['groups'] ?? [$data])->map(fn ($group) => $group['funds_flow_snapshot']['commission_cents'] ?? null);
        $summary['shipping_payer'] = 'seller';
        $summary['commission_cents'] = $fees->containsStrict(null) ? null : \Brick\Math\BigInteger::sum(...$fees->all())->toInt();
    }
@endphp
<x-purchase-summary :data="$summary"  :title="$data['totals_provisional'] ? 'Totale provvisorio' : 'Riepilogo importi'" />
<dl class="mt-4 space-y-2 text-sm text-muted"><div class="flex flex-wrap justify-between gap-2"><dt>Imponibile ordine</dt><dd>{{ $data['taxable_cents']===null ? 'Da definire':\App\Support\DisplayMoney::euros($data['taxable_cents']) }}</dd></div><div class="flex flex-wrap justify-between gap-2"><dt>IVA ordine</dt><dd>{{ $data['tax_cents']===null || $data['totals_provisional'] ? 'Da definire':\App\Support\DisplayMoney::euros($data['tax_cents']) }}</dd></div></dl>
