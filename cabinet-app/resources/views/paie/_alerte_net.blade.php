{{--
    Alerte « net à payer négatif » : retenues (CNSS, IRPP/CSS, acompte, échéances de prêt, autres retenues) supérieures au brut.
    $R : bulletins (un tableau par salarié) ; $x : un seul bulletin. Écran uniquement (no-print) : rien n'est imprimé sur le bulletin.
--}}
@php
    $negatifs = collect(isset($x) ? [$x] : ($R ?? []))->filter(fn ($b) => (float) ($b['net'] ?? 0) < -0.0005)->values();
@endphp
@if($negatifs->isNotEmpty())
    <div class="no-print mb-4 flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300" role="alert">
        <x-icon name="alert" class="mt-0.5 h-5 w-5 shrink-0"/>
        <div>
            <p class="font-semibold">Net à payer négatif{{ $negatifs->count() > 1 ? ' pour '.$negatifs->count().' salariés' : '' }} : les retenues dépassent le salaire du mois.</p>
            <ul class="mt-1 space-y-0.5">
                @foreach($negatifs as $b)
                    <li>{{ $b['nom'] ?? '' }} — net {{ n3($b['net']) }}
                        <span class="text-red-700/80 dark:text-red-300/80">(brut {{ n3($b['brut'] ?? 0) }}@foreach(['acompte' => 'acompte', 'pret_societe' => 'prêt société', 'pret_cnss' => 'prêt CNSS', 'retenues' => 'autres retenues'] as $k => $lib)@if((float) ($b[$k] ?? 0) > 0), {{ $lib }} {{ n3($b[$k]) }}@endif @endforeach)</span></li>
                @endforeach
            </ul>
            <p class="mt-1 text-xs">Vérifiez les jours travaillés, l’acompte et les échéances de prêt du mois (onglet Prêts) avant de valider la paie.</p>
        </div>
    </div>
@endif
