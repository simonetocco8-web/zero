<x-layouts.retailer title="Dashboard"><h1 class="mb-5">Dashboard</h1><x-retailer-status :retailer="$retailer" />
<div class="mt-6 grid min-w-0 gap-4 sm:grid-cols-2 xl:grid-cols-4">
@foreach(['Accesso'=>'Gratuito','Prodotti'=>$productCount,'Richieste nuove'=>$newRequestCount,'Valore magazzino'=>\App\Support\DisplayMoney::euros($inventoryValue),'Commissione corrente'=>app(\App\Services\MarketplaceCommission::class)->saleLabel(),'Credito disponibile'=>\App\Support\DisplayMoney::euros($credit)] as $label=>$value)
<x-card><p class="text-sm text-muted">{{ $label }}</p><p class="mt-2 break-words text-xl font-semibold">{{ $value }}</p></x-card>@endforeach
</div>
<p class="mt-3 text-sm text-muted">Valori in EUR; le giacenze archiviate sono escluse.</p>
<div class="mt-6 flex flex-wrap gap-3"><x-button variant="secondary" :href="route('retailer.profile')">Modifica profilo</x-button>@can('operate',$retailer)<x-button :href="route('retailer.sell')">Metti in vendita</x-button>@endcan</div>
<x-card class="mt-6"><h2>Richieste recenti</h2><div class="mt-4 space-y-3">@forelse($recentRequests as $recent)<article class="rounded-xl border border-line p-4"><p class="font-semibold">{{ $recent->inventoryItem->name }}</p><p class="text-sm">{{ $recent->customer_name }} · {{ $recent->created_at->format('d/m/Y') }}</p><x-badge>{{ match($recent->status->value) {'new'=>'Nuova','contacted'=>'Contattato',default=>'Chiusa'} }}</x-badge></article>@empty<x-empty-state title="Nessuna richiesta" description="Le richieste dei clienti compariranno qui." />@endforelse</div></x-card>
</x-layouts.retailer>
