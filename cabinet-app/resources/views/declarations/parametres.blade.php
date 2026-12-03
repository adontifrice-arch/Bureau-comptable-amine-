{{-- Déclarations → Paramètres : bases de calcul des impôts et taxes du cabinet, comptes repris dans les déclarations annuelle et mensuelle --}}
@php
    $PF = \App\Services\ParametresFiscaux::class;
    $nb = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', ' '), '0'), ',');
    $ro = ! $chef;
    $bareme = $P['bareme'] ?? array_map(fn ($t) => [is_infinite($t[0]) ? null : $t[0], $t[1]], \App\Services\DeclarationAnnuelle::BAREME);
    $bareme = old('bareme') ? array_map(fn ($t) => [$t['haut'] ?? null, $t['taux'] ?? null], old('bareme')) : $bareme;
@endphp
<x-layouts.app title="Paramètres des déclarations">
    <x-page-header title="Déclarations fiscales" :subtitle="'Paramètres des calculs'.($client ? ' · '.$client->nom : '')">
        @if($client)<x-client-picker :clients="$clients" :current="$client" :route="route('declarations.parametres')" :params="[]"/>@endif
    </x-page-header>
    @include('declarations._onglets', ['actif' => 'param'])

    @if($ro)<div class="mb-4 flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800"><x-icon name="lock" class="h-4 w-4"/> Consultation seulement : les paramètres sont modifiés par le chef comptable.</div>@endif

    <form method="POST" action="{{ route('declarations.parametres.store') }}" class="space-y-6" x-data="{ q: '' }">@csrf
        <p class="text-sm text-slate-500">Valeurs par défaut : législation en vigueur, affichée en grisé. Une case vide reprend la valeur par défaut ; une valeur saisie la remplace dans les calculs de toutes les déclarations du cabinet (déclarations non verrouillées).</p>

        {{-- Comptes de la déclaration annuelle --}}
        <div class="card">
            <div class="card-h"><h2 class="card-t">Comptes repris dans la déclaration annuelle</h2><span class="text-xs text-slate-400">« Pré-remplir » reprend le solde débiteur au 31/12 du compte et de ses sous-comptes</span></div>
            <div class="overflow-x-auto"><table class="tbl">
                <thead><tr><th>Rubrique</th><th class="w-44">Compte du cabinet</th>@if($client)<th class="w-52">Compte propre au dossier {{ $client->nom }}</th>@endif</tr></thead>
                <tbody>@foreach($PF::COMPTES as $k => [$lib, $def])
                    <tr><td>{{ $lib }}</td>
                        <td><input name="comptes[{{ $k }}]" value="{{ old('comptes.'.$k, $P['comptes'][$k] ?? '') }}" placeholder="{{ $def }}" class="input !py-1 font-mono" inputmode="numeric" @disabled($ro) aria-label="Compte du cabinet : {{ $lib }}"></td>
                        @if($client)<td><input name="dossier[{{ $k }}]" value="{{ old('dossier.'.$k, $comptesDossier[$k] ?? '') }}" placeholder="{{ ($P['comptes'][$k] ?? '') ?: $def }}" class="input !py-1 font-mono" inputmode="numeric" @disabled($ro) aria-label="Compte du dossier : {{ $lib }}"></td>@endif</tr>
                @endforeach</tbody>
            </table></div>
            <p class="px-4 pb-3 text-xs text-slate-500">Retenues à la source, cotisations sociales des non-salariés (déclaration IR seulement) et excédent de l’année précédente : montant de la rubrique. Acomptes provisionnels : une ligne au tableau des acomptes, sauf si des quittances y ont été saisies.</p>
        </div>

        {{-- Comptes de la déclaration mensuelle (hors rubriques reprises de la paie) --}}
        @php $cabMen = (array) ($P['comptes_men'] ?? []); @endphp
        <div class="card" x-data="{ qc: '' }">
            <div class="card-h"><h2 class="card-t">Comptes repris dans la déclaration mensuelle</h2>
                <input x-model="qc" class="input !w-72 !py-1" placeholder="Filtrer les rubriques…" aria-label="Filtrer les rubriques des comptes"></div>
            <div class="flex items-start gap-2 border-b border-slate-100 px-4 py-2.5 text-xs text-slate-600 dark:border-slate-700 dark:text-slate-300">
                <x-icon name="alert" class="mt-0.5 h-4 w-4 shrink-0"/>
                <span>Reprises de la paie clôturée du mois, sans compte : retenue à la source sur salaires (régime commun et étrangers, selon la case « Retenue à la source étranger » de la fiche du salarié) et contribution sociale de solidarité (base : salaire imposable), TFP et FOPROLOS (base : salaire brut).</span>
            </div>
            <div class="max-h-[60vh] overflow-y-auto"><table class="tbl">
                <thead><tr><th>Rubrique</th><th class="w-44">Compte du cabinet</th>@if($client)<th class="w-52">Compte propre au dossier {{ $client->nom }}</th>@endif</tr></thead>
                @foreach($PF::rubriquesComptables() as $s => $L)
                    <tbody>
                        <tr class="bg-slate-50 dark:bg-slate-800/40"><td colspan="{{ $client ? 3 : 2 }}" class="font-semibold">{{ \App\Services\DeclarationMensuelle::SECTIONS[$s] }}</td></tr>
                        @foreach($L as $k => $lib)
                            <tr x-show="! qc || @js(mb_strtolower($lib)).includes(qc.toLowerCase())">
                                <td class="text-sm">{{ $lib }}</td>
                                <td><input name="comptes_men[{{ $k }}]" value="{{ old('comptes_men.'.$k, $cabMen[$k] ?? '') }}" class="input !py-1 font-mono" inputmode="numeric" @disabled($ro) aria-label="Compte du cabinet : {{ $lib }}"></td>
                                @if($client)<td><input name="dossier_men[{{ $k }}]" value="{{ old('dossier_men.'.$k, $comptesMenDossier[$k] ?? '') }}" placeholder="{{ $cabMen[$k] ?? '' }}" class="input !py-1 font-mono" inputmode="numeric" @disabled($ro) aria-label="Compte du dossier : {{ $lib }}"></td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table></div>
            <p class="px-4 pb-3 text-xs text-slate-500">« Pré-remplir » reprend le mouvement du mois du compte et de ses sous-comptes : solde créditeur pour les impôts et taxes dus et le chiffre d’affaires, solde débiteur pour les déductions (TVA déductible…) et les achats. Le montant est repris, la base en est déduite par le taux ; pour une rubrique « pour information », c’est la base. Le compte du dossier remplace celui du cabinet ; une rubrique sans compte, ou dont le compte n’a pas bougé dans le mois, reste reprise des factures.</p>
        </div>

        {{-- IS, IR, communs --}}
        <div class="grid gap-6 lg:grid-cols-2">
            @foreach(['is' => ['Impôt sur les sociétés', $PF::IS], 'ir' => ['Impôt sur le revenu', $PF::IR], 'communs' => ['Acompte provisionnel et taxes communes', $PF::COMMUNS]] as $g => [$titre, $defs])
                <div class="card self-start">
                    <div class="card-h"><h2 class="card-t">{{ $titre }}</h2></div>
                    <table class="tbl"><tbody>
                        @foreach($defs as $k => [$lib, $def, $unite])
                            <tr><td class="text-sm">{{ $lib }}</td>
                                <td class="w-40"><div class="flex items-center gap-1"><input name="{{ $g }}[{{ $k }}]" value="{{ old($g.'.'.$k, $P[$g][$k] ?? '') }}" placeholder="{{ $nb($def) }}" type="number" step="any" min="0" class="input !py-1 text-right" @disabled($ro) aria-label="{{ $lib }}"><span class="w-4 text-xs text-slate-500">{{ $unite }}</span></div></td></tr>
                        @endforeach
                        @if($g === 'ir')
                            <tr><td class="text-sm">Contribution sociale de solidarité des personnes physiques : taux</td>
                                <td><div class="flex items-center gap-1"><input name="css_ir" value="{{ old('css_ir', $nb($cssIr)) }}" placeholder="0,5" type="number" step="any" min="0" max="100" class="input !py-1 text-right" @disabled($ro) aria-label="Taux de la CSS des personnes physiques"><span class="w-4 text-xs text-slate-500">%</span></div></td></tr>
                        @endif
                    </tbody></table>
                </div>
            @endforeach

            {{-- Barème de l'IR --}}
            <div class="card self-start" x-data="{ t: @js(array_values($bareme)) }">
                <div class="card-h"><h2 class="card-t">Barème de l’impôt sur le revenu</h2>@unless($ro)<button type="button" class="btn-ghost btn-sm" @click="t.splice(t.length - 1, 0, [null, null])">+ Tranche</button>@endunless</div>
                <table class="tbl">
                    <thead><tr><th>De</th><th>Jusqu’à (D)</th><th>Taux (%)</th><th></th></tr></thead>
                    <tbody><template x-for="(x, i) in t" :key="i"><tr>
                        <td class="font-mono text-xs text-slate-500" x-text="i ? (t[i - 1][0] ?? '') : '0'"></td>
                        <td><input :name="`bareme[${i}][haut]`" x-model="x[0]" type="number" step="any" min="0" class="input !py-1 text-right" :placeholder="i === t.length - 1 ? 'au-delà' : ''" @disabled($ro) aria-label="Plafond de la tranche"></td>
                        <td><input :name="`bareme[${i}][taux]`" x-model="x[1]" type="number" step="any" min="0" max="100" class="input !py-1 text-right" @disabled($ro) aria-label="Taux de la tranche"></td>
                        <td>@unless($ro)<button type="button" class="btn-icon" x-show="t.length > 1" @click="t.splice(i, 1)" title="Retirer la tranche"><x-icon name="trash" class="h-4 w-4"/></button>@endunless</td>
                    </tr></template></tbody>
                </table>
                <p class="px-4 pb-3 text-xs text-slate-500">Utilisé par la déclaration annuelle IR et l’acompte provisionnel. Plafond vide pour la dernière tranche. Le barème de la paie se règle dans Paramètres → Paie.</p>
            </div>
        </div>

        {{-- Taux de la déclaration mensuelle --}}
        <div class="card">
            <div class="card-h"><h2 class="card-t">Déclaration mensuelle : taux et tarifs par défaut</h2>
                <input x-model="q" class="input !w-72 !py-1" placeholder="Filtrer les rubriques…" aria-label="Filtrer les rubriques"></div>
            <div class="max-h-[60vh] overflow-y-auto"><table class="tbl">
                <thead><tr><th>Rubrique</th><th class="w-28 text-right">Légal</th><th class="w-44">Taux du cabinet</th></tr></thead>
                @foreach(\App\Services\DeclarationMensuelle::LIGNES as $s => $L)
                    @php $L = array_filter($L, fn ($x) => $x[1] !== null); @endphp
                    @continue(! $L)
                    <tbody>
                        <tr class="bg-slate-50 dark:bg-slate-800/40"><td colspan="3" class="font-semibold">{{ \App\Services\DeclarationMensuelle::SECTIONS[$s] }}</td></tr>
                        @foreach($L as $k => [$lib, $def, $mode])
                            <tr x-show="! q || @js(mb_strtolower($lib)).includes(q.toLowerCase())">
                                <td class="text-sm">{{ $lib }}</td>
                                <td class="num text-slate-500">{{ $nb($def) }} {{ $mode === 'q' ? 'D' : '%' }}</td>
                                <td><div class="flex items-center gap-1"><input name="taux[{{ $k }}]" value="{{ old('taux.'.$k, $P['taux'][$k] ?? '') }}" placeholder="{{ $nb($def) }}" type="number" step="any" min="0" class="input !py-1 text-right" @disabled($ro) aria-label="Taux : {{ $lib }}"><span class="w-4 text-xs text-slate-500">{{ $mode === 'q' ? 'D' : '%' }}</span></div></td>
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table></div>
            <p class="px-4 pb-3 text-xs text-slate-500">Le taux d’une rubrique peut toujours être modifié dans une déclaration ; le taux du cabinet est celui proposé par défaut. Les tarifs en D s’appliquent par unité (kg, nombre de factures…).</p>
        </div>

        @unless($ro)<div class="sticky bottom-4 flex justify-end"><button class="btn-primary shadow-lg"><x-icon name="check" class="h-4 w-4"/> Enregistrer les paramètres</button></div>@endunless
    </form>
</x-layouts.app>
