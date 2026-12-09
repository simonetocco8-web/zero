<x-layouts.retailer :title="$exchange ? 'Nuova controproposta' : 'Proponi uno scambio'">
    <h1>{{ $exchange ? 'Nuova controproposta' : 'Proponi uno scambio' }}</h1>
    <p class="my-4">Scegli i prodotti, le quantità e la consegna per ciascuna azienda. Ogni azienda paga la spedizione delle proprie merci. In caso di conguaglio, chi lo riceve paga il 5%.</p>
    @if($errors->any())<x-alert variant="danger"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-alert>@endif
    <form x-ref="exchangeForm" x-data="exchangeShipping({ endpoint: @js($exchange ? route('retailer.exchanges.shipping.counter',$exchange) : route('retailer.exchanges.shipping')), csrf: @js(csrf_token()) })" @input="if ($event.target.matches('[name$=&quot;[quantity]&quot;]')) resetShipping()" @change="if ($event.target.matches('[name$=&quot;[selected]&quot;], [name$=&quot;[mode]&quot;]')) resetShipping()"  method="POST" action="{{ $exchange ? route('retailer.exchanges.counter',$exchange) : route('retailer.exchanges.store') }}" class="space-y-6">
        @csrf
        <input type="hidden" name="selection_mode" value="checkboxes">
        <input type="hidden" name="key" value="{{ old('key',$key) }}">
        @if($exchange)
            <input type="hidden" name="base_version_id" value="{{ $version->id }}">
            <input type="hidden" name="base_summary_hash" value="{{ $version->summary_hash }}">
        @else
            <input type="hidden" name="requested_item_id" value="{{ $requested->id }}">
        @endif
        <div class="grid gap-6 lg:grid-cols-2">
            @foreach(['a'=>$a,'b'=>$b] as $side=>$owner)
                <x-card>
                    <h2>{{ $owner->company_name }}</h2>
                    <fieldset class="mt-4 space-y-4">
                        <legend class="field-label">Prodotti da scambiare</legend>
                        @forelse($products->where('retailer_id',$owner->id) as $product)
                            @php
                                $existing=$version?->lines->firstWhere('inventory_item_id',$product->id);
                                $oldLines=collect(old('lines.'.$side,[]));
                                $oldLine=$oldLines->firstWhere('inventory_item_id',(string)$product->id);
                                $selected=$errors->any() ? $oldLine!==null : ($existing!==null || (!$exchange && $side==='b' && $product->id===$requested->id));
                                $quantity=$oldLine['quantity'] ?? ($existing ? \App\Support\DisplayQuantity::format($existing->quantity_milliunits) : \App\Support\DisplayQuantity::input(min(1000,$product->available_quantity_milliunits)));
                                $value=$oldLine['value'] ?? (string)\Brick\Math\BigDecimal::of($existing?->agreed_unit_value_cents ?? $product->zero_price_cents)->dividedBy(100,2);
                                $prefix='lines['.$side.']['.$product->id.']';
                            @endphp
                            <div class="rounded-xl border border-line p-4" x-data="{selected: @js($selected)}">
                                <label class="flex min-h-11 items-center gap-3 break-words"><input type="checkbox" name="{{ $prefix }}[selected]" value="1" x-model="selected" @checked($selected)> {{ $product->name }} · {{ $product->sku ?: 'senza SKU' }}</label>
                                <p class="mt-2 text-sm text-muted">Disponibile ora: {{ \App\Support\DisplayQuantity::format($product->available_quantity_milliunits) }} {{ $product->unit }}. {{ $product->vatLabel() }}</p>
                                <input type="hidden" name="{{ $prefix }}[inventory_item_id]" value="{{ $product->id }}" :disabled="!selected">
                                <div class="mt-3 grid gap-3 sm:grid-cols-2" x-show="selected">
                                    <label class="block"><span class="field-label">Quantità · {{ $product->unit }}</span><input class="field" name="{{ $prefix }}[quantity]" inputmode="decimal" value="{{ $quantity }}" :disabled="!selected" :required="selected"></label>
                                    <label class="block"><span class="field-label">Valore unitario merci (€)</span><input class="field" name="{{ $prefix }}[value]" inputmode="decimal" value="{{ $value }}" :disabled="!selected" :required="selected"></label>
                                </div>
                            </div>
                        @empty
                            <p>Non ci sono prodotti pubblicati e scambiabili per questo lato.</p>
                        @endforelse
                    </fieldset>
                    @php($delivery=$side==='a' ? $version?->delivery_a : $version?->delivery_b)
                    <fieldset class="mt-6 space-y-3" x-data="{ mode: @js(old('delivery.'.$side.'.mode', $delivery['mode'] ?? 'pickup')) }">
                        <legend class="field-label">Consegna alla controparte</legend>
                        <label class="block"><span class="field-label">Modalità</span><select class="field" name="delivery[{{ $side }}][mode]" x-model="mode">@foreach(['pickup'=>'Ritiro presso il proprietario','shipping'=>'Spedizione alla controparte'] as $value=>$label)<option value="{{ $value }}" @selected(old('delivery.'.$side.'.mode',$delivery['mode']??'pickup')===$value)>{{ $label }}</option>@endforeach</select></label>
                        @unless(config('shipping.enabled'))
                        <label class="block" x-show="mode === 'shipping'"><span class="field-label">Costo spedizione per questa azienda (€)</span><input class="field" name="delivery[{{ $side }}][cost]" inputmode="decimal" value="{{ old('delivery.'.$side.'.cost',(string)\Brick\Math\BigDecimal::of($delivery['shipping_cost_cents']??0)->dividedBy(100,2)) }}"></label>
                        <label class="block" x-show="mode === 'shipping'"><span class="field-label">Indirizzo di destinazione</span><textarea class="field" name="delivery[{{ $side }}][destination]" :required="mode === 'shipping'" maxlength="1000" rows="3">{{ old('delivery.'.$side.'.destination',$delivery['destination']??'') }}</textarea></label>
                        @endunless
                    </fieldset>
                </x-card>
            @endforeach
        </div>
        @if(config('shipping.enabled'))
            <section aria-labelledby="exchange-shipping-title" class="space-y-4">
                <h2 id="exchange-shipping-title">Tariffe di spedizione</h2>
                <p>Il calcolo usa gli indirizzi aziendali. Scegli una tariffa per ciascuna spedizione.</p>
                <button type="button" class="btn btn-secondary w-full sm:w-auto" :disabled="busy" @click="quoteShipping" x-text="busy ? 'Calcolo…' : 'Calcola spedizioni'"></button>
                <div role="alert" data-shipping-error class="text-danger" x-cloak x-show="error">
                    <strong>Impossibile calcolare la spedizione</strong>
                    <p x-text="error"></p>
                    <p x-show="reference" x-text="'Riferimento assistenza: '+reference"></p>
                    <button type="button" class="btn btn-secondary" x-show="retryable" :disabled="busy" @click="quoteShipping">Riprova</button>
                </div>
                <div class="grid gap-4 lg:grid-cols-2" aria-live="polite">
                    @foreach(['a' => $a, 'b' => $b] as $side => $owner)
                        <input type="hidden" name="delivery[{{ $side }}][shipping_quote_id]" :value="selected.{{ $side }}">
                        <fieldset class="space-y-2" x-cloak x-show="sides.{{ $side }}.length">
                            <legend class="field-label">{{ $owner->company_name }}</legend>
                            <template x-for="quote in sides.{{ $side }}" :key="quote.id">
                                <label class="flex min-h-11 items-center gap-3 break-words rounded-xl border border-control bg-raised px-3 py-2">
                                    <input type="radio" x-model="selected.{{ $side }}" :value="quote.id" name="shipping_quote_id_{{ $side }}">
                                    <span class="min-w-0" x-text="quote.rate.carrier+' · '+quote.rate.service+' · '+(quote.rate.final_cents/100).toLocaleString('it-IT',{style:'currency',currency:'EUR'})"></span>
                                </label>
                            </template>
                        </fieldset>
                    @endforeach
                </div>
            </section>
        @endif
        <label class="block"><span class="field-label">Note concordate (facoltative)</span><textarea class="field" name="notes" maxlength="2000" rows="3">{{ old('notes',$version?->notes) }}</textarea></label>
        <div class="grid gap-3 sm:flex sm:flex-wrap"><x-button type="submit">{{ $exchange ? 'Crea nuova versione' : 'Invia proposta' }}</x-button><x-button variant="secondary" :href="$exchange ? route('retailer.exchanges.show',$exchange) : route('marketplace.show',$requested)">Torna indietro</x-button></div>
    </form>
</x-layouts.retailer>
