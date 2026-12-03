@php $chef = auth()->user()->estChef(); $valideur = auth()->user()->peutValider(); $u = fn($t, $x = []) => route('compta.index', ['tab' => $t, 'annee' => $annee] + $x); @endphp
<x-layouts.app title="Comptabilité">
    {{-- Plan comptable pour les champs de compte : un numéro absent propose la création du sous-compte (resources/js/comptes.js) --}}
    <script>window.PLAN = @js((object) $plan); window.URL_COMPTES = @js(route('compta.comptes.store'));</script>
    <datalist id="taux-tva">@foreach(\App\Services\Saisie::TAUX_TVA as $t)<option value="{{ $t }}">{{ $t }} %</option>@endforeach</datalist>
    <x-page-header title="Comptabilité" :subtitle="$client->nom.' · exercice '.$annee">
        <x-client-picker :clients="$clients" :current="$client" :route="route('compta.index')" :params="['tab' => $tab, 'annee' => $annee]"/>
        <form><input type="hidden" name="tab" value="{{ $tab }}"><input type="number" name="annee" value="{{ $annee }}" class="input w-24" onchange="this.form.submit()"></form>
        @if(in_array($tab, ['ach', 'vte', 'bq', 'jnl'], true))<button class="btn-secondary" x-data @click="$dispatch('recherche')" title="Recherche par date, montant, libellé ou compte"><x-icon name="search" class="h-4 w-4"/> Rechercher @if($rech->active())<span class="badge-blue !py-0">{{ $rech->nombre() }}</span>@endif</button>@endif
        <a href="{{ $u('param') }}" class="btn-secondary"><x-icon name="settings" class="h-4 w-4"/> Paramétrage</a>
        <button class="btn-secondary" x-data @click="$dispatch('open-modal', 'sauvegarde')"><x-icon name="download" class="h-4 w-4"/> Sauvegarde</button>
        <button class="btn-primary" x-data @click="$dispatch('open-modal', 'releve')"><x-icon name="upload" class="h-4 w-4"/> Importer un relevé bancaire</button>
    </x-page-header>
    @unless($valideur)<div class="mb-4 flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800"><x-icon name="lock" class="h-4 w-4"/> Vous n’avez pas le droit de valider : vos saisies seront comptabilisées après validation par un utilisateur autorisé.</div>@endunless
    <x-tabs :active="$tab" :items="['ach' => ['Factures d’achat', $u('ach')], 'vte' => ['Factures de vente', $u('vte')], 'bq' => ['Banque'.($aTraiter ? ' ('.$aTraiter.')' : ''), $u('bq')], 'pai' => ['Paie à comptabiliser', $u('pai')], 'jnl' => ['Journal & écritures', $u('jnl')], 'bal' => ['Balance générale', $u('bal')], 'gl' => ['Grand livre', $u('gl')], 'plan' => ['Plan comptable', $u('plan')], 'corb' => ['Pièces supprimées'.($nbSupprimees ? ' ('.$nbSupprimees.')' : ''), $u('corb')], 'param' => ['Paramétrage', $u('param')], 'recues' => ['Pièces reçues'.(($nbRecues = \App\Models\Document::where('client_id', $client->id)->where('destination', 'compta')->whereIn('traitement', ['en_attente', 'propose', 'a_saisir', 'erreur'])->count()) ? ' ('.$nbRecues.')' : ''), route('compta.recues', ['client' => $client->id])]]"/>

    @if(in_array($tab, ['ach', 'vte', 'bq', 'jnl'], true))@include('compta._recherche')@endif

    @if($tab === 'ach')
        <div class="mb-4 flex flex-wrap justify-end gap-2">
            @if($ia)<button class="btn-secondary" x-data @click="$dispatch('open-modal', 'ia')"><x-icon name="sparkles" class="h-4 w-4"/> Lire une facture avec l’IA</button>@endif
            <button class="btn-secondary" x-data @click="$dispatch('fr-edit', {}); $dispatch('open-modal', 'fr')" title="Saisie libre, sans modèle"><x-icon name="plus" class="h-4 w-4"/> Saisie libre</button>
            <a href="{{ route('compta.factures-modele', 'achat') }}" class="btn-primary"><x-icon name="plus" class="h-4 w-4"/> Saisir une facture d’achat</a>
        </div>
        <div class="card overflow-x-auto">
            <table class="tbl"><thead><tr><th>Date</th><th>Fournisseur</th><th>Compte</th><th class="text-right">HT</th><th class="text-right">TVA</th><th class="text-right">TTC</th><th>Statut</th><th></th></tr></thead><tbody>
            @forelse($factures as $f)
                <tr>
                    <td>{{ dfr($f->date) }}</td>
                    <td><div class="font-medium">{{ $f->fournisseur }}</div><div class="text-xs text-slate-500">{{ $f->reference }} {{ $f->matricule_fiscal ? '· MF '.$f->matricule_fiscal : '' }} {{ $f->retenue_taux > 0 ? '· RS '.(float)$f->retenue_taux.' %' : '' }}</div>
                        @if($f->tva_suspension)<div class="mt-0.5"><span class="badge-amber" title="Bon de commande visé {{ $f->suspension_ref }}">Suspension TVA · {{ tnd($f->tva_suspendue, false) }}</span></div>@endif
                        @foreach((array) $f->anomalies as $a)<div class="text-xs text-amber-700">⚠ {{ $a }}</div>@endforeach
                        @if($f->statut === 'rej')<div class="text-xs text-rose-600">Motif : {{ $f->motif_rejet }}</div>@endif</td>
                    <td class="text-xs">@php $lf = $f->lignesSaisie(); @endphp @if(count($lf) > 1)@foreach($lf as $x)<div><span class="font-mono">{{ $x['compte'] ?: '—' }}</span> <span class="text-slate-400">{{ n3($x['ht']) }} · {{ (float) $x['tva_taux'] }} %</span></div>@endforeach @else{{ $f->compte ? $f->compte.' '.\App\Services\Compta::libelle($f->compte) : '—' }}@endif</td>
                    <td class="num">{{ tnd($f->ht, false) }}</td><td class="num">{{ tnd($f->tva, false) }}</td><td class="num font-semibold">{{ tnd($f->ttc(), false) }}</td>
                    <td>@if($f->statut === 'val')<span class="badge-green">Comptabilisée</span><div class="mt-0.5 text-[11px] text-slate-400">{{ $f->validePar?->name }}</div>@elseif($f->statut === 'rej')<span class="badge-red">Rejetée</span>@else<span class="badge-amber">À valider</span>@endif</td>
                    <td class="whitespace-nowrap text-right">
                        @if($f->fichier)<a href="{{ route('compta.factures.fichier', $f) }}" target="_blank" class="btn-icon" title="Pièce jointe"><x-icon name="eye" class="h-4 w-4"/></a>@endif
                        @if($f->statut !== 'val')
                            @if($valideur && $f->statut === 'prop')
                                <form method="POST" action="{{ route('compta.factures.valider', $f) }}" class="inline">@csrf<button class="btn-success btn-sm">Valider</button></form>
                                <form method="POST" action="{{ route('compta.factures.rejeter', $f) }}" class="inline" onsubmit="this.motif.value = prompt('Motif du rejet ?') || ''">@csrf<input type="hidden" name="motif"><button class="btn-secondary btn-sm !text-rose-600">Rejeter</button></form>
                            @endif
                            @if($f->selonModele())<a href="{{ route('compta.factures-modele', ['type' => 'achat', 'facture' => $f->id]) }}" class="btn-icon" title="Modifier"><x-icon name="edit" class="h-4 w-4"/></a>@else
                            <button class="btn-icon" x-data @click="$dispatch('fr-edit', @js($f->only(['id','fournisseur','matricule_fiscal','reference','description','ht','tva_taux','tva','timbre','compte','retenue_taux']) + ['lignes' => $f->lignesSaisie(), 'date' => $f->date->format('Y-m-d'), 'tva_deductible' => $f->tva_deductible ? '1' : '0', 'tva_suspension' => $f->tva_suspension, 'suspension_ref' => $f->suspension_ref, 'suspension_date' => $f->suspension_date?->format('Y-m-d')])); $dispatch('open-modal', 'fr')"><x-icon name="edit" class="h-4 w-4"/></button>@endif
                            <x-confirm-delete :action="route('compta.factures.destroy', $f)"/>
                        @endif
                    </td>
                </tr>
            @empty <tr><td colspan="8"><x-empty icon="receipt" title="Aucune facture reçue">Saisissez les factures fournisseurs du client : elles seront comptabilisées après validation.</x-empty></td></tr> @endforelse
            </tbody></table>
        </div>
        @php $imp = collect($plan)->filter(fn($l, $n) => preg_match('/^[26]/', $n) && !preg_match('/^2[89]/', $n)); $pa = $saisie['achat']; $mAch = $modeles->where('type', 'achat'); @endphp
        <x-modal name="fr" title="Facture d’achat" size="max-w-4xl">
            @php $propA = collect($pa['comptes'])->pluck('compte')->all(); @endphp
            <datalist id="cpts-ach" data-plan>@foreach($pa['comptes'] as $c)<option value="{{ $c['compte'] }}">★ TVA {{ (float) $c['tva_taux'] }} % — {{ \App\Services\Compta::libelle($c['compte']) }}</option>@endforeach @foreach($imp as $n => $l)@continue(in_array((string) $n, $propA, true))<option value="{{ $n }}">{{ $l }}</option>@endforeach</datalist>
            <form method="POST" enctype="multipart/form-data"
                  x-data="factureVentilee(@js(['modeles' => $mAch->mapWithKeys(fn ($m) => [$m->id => $m->valeurs()]), 'defaut' => $pa['comptes'], 'taux' => \App\Services\Saisie::tauxParDefaut($pa),
                      'vide' => ['timbre' => (float) $pa['timbre'], 'tva_deductible' => $pa['tva_deductible'] ? '1' : '0', 'compte' => (string) $pa['compte'], 'date' => \App\Support\Exercice::dateParDefaut($client->id), 'retenue_taux' => (float) $pa['retenue_taux']]]))"
                  @fr-edit.window="ouvrir($event.detail)"
                  :action="e.id ? '{{ url('comptabilite/factures') }}/' + e.id : '{{ route('compta.factures.store') }}'" class="grid gap-4 md:grid-cols-3">@csrf
                <template x-if="e.id"><input type="hidden" name="_method" value="PUT"></template>
                @if($mAch->count())<div class="md:col-span-3 rounded-xl bg-slate-50 p-3 dark:bg-slate-800/40"><label class="label" for="fr-mod">Saisie rapide : partir d’un modèle</label><select id="fr-mod" class="input" @change="appliquer($event.target.value); $event.target.value = ''"><option value="">— choisir un modèle —</option>@foreach($mAch as $m)<option value="{{ $m->id }}">{{ $m->nom }}{{ count($m->lignes()) > 1 ? ' · '.count($m->lignes()).' comptes' : ($m->compte ? ' · '.$m->compte : '') }}</option>@endforeach</select></div>@endif
                <div><label class="label" for="fr-date">Date *</label><input id="fr-date" type="date" name="date" {!! \App\Support\Exercice::bornes($client->id) !!} class="input" x-model="e.date" required></div>
                <div class="md:col-span-2"><label class="label" for="fr-four">Fournisseur *</label><input id="fr-four" name="fournisseur" class="input" x-model="e.fournisseur" required></div>
                <div><label class="label" for="fr-mf">Matricule fiscal</label><input id="fr-mf" name="matricule_fiscal" class="input" x-model="e.matricule_fiscal"></div>
                <div><label class="label" for="fr-ref">N° de facture</label><input id="fr-ref" name="reference" class="input" x-model="e.reference"></div>
                <div><label class="label" for="fr-desc">Description</label><input id="fr-desc" name="description" class="input" x-model="e.description"></div>
                <div class="md:col-span-3">
                    <div class="mb-1 hidden grid-cols-12 gap-2 text-xs font-medium text-slate-500 md:grid"><div class="col-span-5">Compte de charge / immobilisation</div><div class="col-span-2 text-right">Montant HT</div><div class="col-span-2">TVA %</div><div class="col-span-2 text-right">Montant TVA</div></div>
                    <template x-for="(l, i) in lignes" :key="i">
                        <div class="mb-2 grid grid-cols-12 items-start gap-2" @focusin="active = i">
                            <div class="col-span-12 md:col-span-5"><input class="input font-mono" :class="lignes.length > 1 && active === i ? 'ring-1 ring-brand-400' : ''" list="cpts-ach" :name="`lignes[${i}][compte]`" x-model="l.compte" @change="compteChange(i)" data-compte autocomplete="off" placeholder="Compte — un nouveau numéro peut être créé" aria-label="Compte"><p data-compte-libelle class="mt-0.5 truncate text-xs text-slate-400" x-effect="$el.textContent = window.libelleCompte(l.compte)"></p></div>
                            <div class="col-span-4 md:col-span-2"><input type="number" step="0.001" min="0" class="input text-right" :name="`lignes[${i}][ht]`" x-model="l.ht" @input="calc(l)" placeholder="HT" aria-label="Montant HT"></div>
                            <div class="col-span-3 md:col-span-2"><input type="number" step="0.01" min="0" max="100" class="input" list="taux-tva" :name="`lignes[${i}][tva_taux]`" x-model="l.tva_taux" @input="calc(l)" aria-label="Taux de TVA"></div>
                            <div class="col-span-4 md:col-span-2"><input type="number" step="0.001" min="0" class="input text-right" :name="`lignes[${i}][tva]`" x-model="l.tva" placeholder="TVA" aria-label="Montant TVA"></div>
                            <div class="col-span-1"><button type="button" class="btn-icon" x-show="lignes.length > 1" @click="retirer(i)" title="Retirer la ligne"><x-icon name="trash" class="h-4 w-4"/></button></div>
                        </div>
                    </template>
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" class="btn-secondary btn-sm" @click="ajouter()">+ Ligne</button>
                        <div class="flex flex-wrap items-center gap-1" x-show="propositions.length"><span class="text-[11px] text-slate-400" x-text="(deModele ? 'Modèle' : 'Proposés') + (lignes.length > 1 ? ' (ligne ' + (active + 1) + ') :' : ' :')"></span><template x-for="c in propositions" :key="c.compte"><button type="button" class="!py-0.5" :class="lignes[active] && lignes[active].compte === c.compte ? 'badge-blue' : 'badge-gray'" @click="choisirCompte(c.compte)" :title="window.libelleCompte(c.compte)" x-text="c.compte + ' · ' + pourcent(c.tva_taux)"></button></template></div>
                        <div class="ml-auto text-sm">HT <b class="font-mono" x-text="tnd(totalHt)"></b> · <span x-text="e.tva_suspension ? 'TVA suspendue' : 'TVA'"></span> <b class="font-mono" x-text="tnd(totalTva)"></b> · TTC <b class="font-mono" x-text="tnd(ttc)"></b></div>
                    </div>
                </div>
                <div><label class="label" for="fr-tim">Droit de timbre</label><input id="fr-tim" type="number" step="0.001" name="timbre" class="input" x-model="e.timbre"></div>
                <div><label class="label" for="fr-ded">TVA récupérable</label><select id="fr-ded" name="tva_deductible" class="input" x-model="e.tva_deductible"><option value="1">Oui (4366)</option><option value="0">Non (incluse en charge)</option></select></div>
                <div><label class="label" for="fr-rs">Retenue à la source (%)</label><input id="fr-rs" type="number" step="0.01" name="retenue_taux" class="input" x-model="e.retenue_taux"></div>
                @include('compta._suspension_tva', ['p' => 'fr'])
                <div class="md:col-span-2"><label class="label" for="fr-fic">Pièce (PDF / image)</label><input id="fr-fic" type="file" name="fichier" accept=".pdf,image/*" class="input"></div>
                <div class="flex flex-wrap items-center justify-between gap-3 md:col-span-3"><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="memoriser" value="1" class="rounded border-slate-300 text-brand-600"> Mémoriser comme modèle pour ce fournisseur</label><button class="btn-primary">Enregistrer (en attente de validation)</button></div>
            </form>
        </x-modal>
        @if($ia)
        <x-modal name="ia" title="Lecture d’une facture par l’IA">
            <form method="POST" action="{{ route('compta.factures.store') }}" enctype="multipart/form-data" class="space-y-4">@csrf <input type="hidden" name="ia" value="1">
                <p class="text-sm text-slate-500">Les propositions de l’IA sont des suggestions : seule la validation comptabilise la facture.</p>
                <div><label class="label">Photo ou PDF de la facture</label><input type="file" name="fichier" accept=".pdf,image/*" class="input"></div>
                <div><label class="label">ou texte de la facture</label><textarea name="texte" rows="5" class="input"></textarea></div>
                <div class="flex justify-end"><button class="btn-primary"><x-icon name="sparkles" class="h-4 w-4"/> Analyser</button></div>
            </form>
        </x-modal>
        @endif

    @elseif($tab === 'pai')
        <div class="card">
            @forelse($paies as $p)
                <div class="flex flex-wrap items-center gap-4 border-b border-slate-100 px-5 py-4 last:border-0 dark:border-slate-800">
                    <div class="min-w-0 flex-1"><div class="font-medium">{{ $p->libelle() }}</div><div class="text-xs text-slate-500">{{ count($p->resultats ?? []) }} salarié(s) · brut {{ tnd($p->totaux['brut'] ?? 0) }} · net {{ tnd($p->totaux['net'] ?? 0) }}</div></div>
                    @if($p->statut === 'val')<span class="badge-green">Comptabilisée</span>
                    @else <span class="badge-amber">Transmise</span>
                        @if($valideur)<form method="POST" action="{{ route('compta.paies.valider', $p) }}">@csrf<button class="btn-success btn-sm">Valider et comptabiliser</button></form>@endif
                    @endif
                </div>
            @empty <x-empty icon="wallet" title="Aucune paie transmise">Clôturez une paie dans l’onglet Paie pour la transmettre à la comptabilité.</x-empty> @endforelse
        </div>

    @elseif($tab === 'jnl')
        @php $journaux = \App\Models\Ecriture::journaux($client->id); @endphp
        <div class="mb-3 flex flex-wrap gap-1">@foreach(\App\Services\Journaux::VUES as $k => $l)<a href="{{ $u('jnl', $k === 'ecritures' ? [] : ['vue' => $k]) }}" class="{{ $vueJ === $k ? 'badge-blue' : 'badge-gray' }} !py-1">{{ $l }}</a>@endforeach</div>
    @if($vueJ !== 'ecritures')
        @php $pj = array_filter(['annee' => $annee, 'vue' => $vueJ, 'mois' => $moisJ, 'journal' => $journalJ]); @endphp
        <form class="card mb-4 flex flex-wrap items-end gap-3 p-4"><input type="hidden" name="tab" value="jnl"><input type="hidden" name="vue" value="{{ $vueJ }}"><input type="hidden" name="annee" value="{{ $annee }}">
            <div><label class="label" for="ej-m">Période</label><select id="ej-m" name="mois" class="input"><option value="">Exercice {{ $annee }}</option>@for($m = 1; $m <= 12; $m++)<option value="{{ $m }}" @selected($moisJ === $m)>{{ mois_fr(sprintf('%04d-%02d', $annee, $m)) }}</option>@endfor</select></div>
            <div><label class="label" for="ej-j">Journal</label><select id="ej-j" name="journal" class="input"><option value="">Tous les journaux</option>@foreach($journaux as $k => $l)<option value="{{ $k }}" @selected($journalJ === (string) $k)>{{ $k }} — {{ $l }}</option>@endforeach</select></div>
            <button class="btn-primary">Afficher</button>
            <div class="ml-auto flex gap-2">
                <a href="{{ route('compta.journaux.csv', $pj) }}" class="btn-secondary"><x-icon name="download" class="h-4 w-4"/> Excel (CSV)</a>
                <a href="{{ route('compta.journaux.print', $pj) }}" target="_blank" class="btn-primary"><x-icon name="printer" class="h-4 w-4"/> Imprimer / PDF</a>
            </div>
        </form>
        @include('compta._journaux-edition')
    @else
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap gap-1">@foreach(['' => 'Tous'] + $journaux as $k => $l)<a href="{{ $u('jnl', ['journal' => $k] + $rech->parametres()) }}" class="{{ request('journal', '') === (string) $k ? 'badge-blue' : 'badge-gray' }} !py-1" title="{{ $k }}">{{ $l }}</a>@endforeach</div>
            <div class="flex gap-2">
                <button class="btn-secondary" x-data @click="$dispatch('open-modal', 'journaux')"><x-icon name="book" class="h-4 w-4"/> Journaux</button>
                @if($valideur)<button class="btn-secondary" x-data @click="$dispatch('open-modal', 'import-excel')" title="Tableau d’achats, de ventes, état de paie, de caisse ou état libre"><x-icon name="upload" class="h-4 w-4"/> Importer Excel</button>@endif
                @if($valideur)<a href="{{ route('compta.piece', array_filter(['journal' => request('journal')])) }}" class="btn-primary"><x-icon name="plus" class="h-4 w-4"/> Saisir une pièce</a>@endif
            </div>
        </div>
        <div class="space-y-3">
            @forelse($ecritures as $e)
                <div class="card overflow-hidden" ondblclick="if (! event.target.closest('a, button, form')) window.location = {{ \Illuminate\Support\Js::from(route('compta.ecritures.show', [$e, 'retour' => request()->fullUrl()])) }}" title="Double-clic : ouvrir l’écriture">
                    <div class="flex flex-wrap items-center gap-3 border-b border-slate-100 bg-slate-50/60 px-4 py-2.5 text-sm dark:border-slate-800 dark:bg-slate-800/30">
                        <span class="badge-blue">{{ $e->journal }}</span>@if($e->numero)<span class="font-mono text-xs text-rose-600" title="N° de pièce">{{ $e->numero }}</span>@endif<span class="font-mono text-xs">{{ dfr($e->date) }}</span><span class="flex-1 font-medium">{{ $e->libelle }}@if($e->reference)<span class="ml-2 text-xs font-normal text-slate-400">réf. {{ $e->reference }}</span>@endif</span>
                        <span class="text-xs text-slate-400">{{ $e->validePar ? 'validée par '.$e->validePar->name : '' }}</span>
                        <a href="{{ route('compta.ecritures.show', [$e, 'retour' => request()->fullUrl()]) }}" class="btn-ghost btn-sm"><x-icon name="eye" class="h-3.5 w-3.5"/> Ouvrir</a>
                        <a href="{{ route('compta.piece', ['ecriture' => $e->id]) }}" class="btn-ghost btn-sm" title="Ouvrir dans la saisie par pièce"><x-icon name="edit" class="h-3.5 w-3.5"/> Pièce</a>
                        @if(\App\Services\Ecritures::autorise(auth()->user()))<form method="POST" action="{{ route('compta.ecritures.annuler', $e) }}" onsubmit="const m = prompt('Supprimer cette écriture ? Elle sera conservée dans « Pièces supprimées ».\n\nMotif (facultatif) :'); if (m === null) return false; this.motif.value = m">@csrf<input type="hidden" name="motif"><button class="btn-ghost btn-sm !text-rose-600">Supprimer</button></form>@endif
                    </div>
                    <table class="w-full text-sm">@foreach($e->lignes as $l)<tr class="border-b border-slate-50 last:border-0 dark:border-slate-800"><td class="w-24 px-4 py-1.5 font-mono text-xs">{{ $l->compte }}</td><td class="px-2 py-1.5 text-slate-500 {{ $l->credit > 0 ? 'pl-10' : '' }}">{{ \App\Services\Compta::libelle($l->compte) }}@if($l->libelle && $l->libelle !== $e->libelle)<span class="ml-2 text-xs text-slate-400">— {{ $l->libelle }}</span>@endif</td><td class="num w-36 px-4 py-1.5">{{ n3($l->debit) }}</td><td class="num w-36 px-4 py-1.5">{{ n3($l->credit) }}</td></tr>@endforeach</table>
                </div>
            @empty <div class="card"><x-empty icon="book" title="Aucune écriture sur {{ $annee }}"/></div> @endforelse
        </div>
        <div class="mt-4">{{ $ecritures->links() }}</div>
    @endif
        @if($valideur)
        @php
            $typesJ = collect($journaux)->map(fn ($_, $k) => \App\Services\ImportJournal::typeDuJournal((string) $k))->all();
            $modelesImport = \App\Models\ModeleImport::where('client_id', $client->id)->orderBy('nom')->get(['id', 'nom', 'type', 'journal', 'ventilation'])->keyBy('id')
                ->map(fn ($m) => ['id' => $m->id, 'nom' => $m->nom, 'type' => $m->type, 'journal' => $m->journal, 'vent' => (bool) $m->ventilation()]);
            // Comptes des colonnes HT, TVA, FODEC et timbre (derniers saisis, sinon paramétrage du dossier)
            $comptesFact = collect(\App\Models\ModeleImport::VENTILABLES)->mapWithKeys(fn ($t) => [$t => \App\Services\ImportJournal::comptesFactures($client->id, $t,
                old('type', $typesJ[old('journal', '')] ?? '') === $t ? (array) old('comptes', []) : [])])->all();
            $jImport = old('journal', request('journal') && isset($journaux[request('journal')]) ? request('journal') : 'ACH');
            $aides = [
                'achat' => 'Une facture par ligne : Date, N° facture, Fournisseur, Compte (charge), HT, FODEC, TVA, Timbre, TTC ; « Compte fournisseur » facultatif (sinon '.(\App\Services\Saisie::achat($client->id)['compte_tiers'] ?: '401').'). Écriture : HT, FODEC, TVA et timbre au débit de leurs comptes (indiqués ci-dessus), fournisseur au crédit.',
                'vente' => 'Une facture par ligne : Date, N° facture, Client, Compte (produit), HT, FODEC, TVA, Timbre, TTC ; « Compte client » facultatif (sinon '.(\App\Services\Saisie::vente($client->id)['compte_tiers'] ?: '411').'). Écriture : client au débit, HT, FODEC, TVA et timbre au crédit de leurs comptes (indiqués ci-dessus).',
                'paie' => 'Une ligne par salarié : Nom, Salaire brut, CNSS salariale, IRPP, CSS, Acompte, Autres retenues, Net à payer, et si possible CNSS patronale, TFP, FOPROLOS. Une seule écriture pour le mois (640, 647, 661 / 425, 45311, 432, 437, 427), à la date indiquée ci-dessus.',
                'caisse' => 'Une opération par ligne : Date, N° pièce, Libellé, Compte (contrepartie), Recette, Dépense. Le compte de caisse est le compte associé au journal (sinon 541).',
                'libre' => 'Lignes d’écriture : Date, N° pièce, Compte, Libellé, Débit, Crédit. Les lignes de même n° de pièce forment une écriture, qui doit être équilibrée (sans n° de pièce, une écriture se ferme dès qu’elle s’équilibre).',
            ];
        @endphp
        <x-modal name="import-excel" title="Importer un tableau Excel dans un journal" size="max-w-2xl">
            <form method="POST" action="{{ route('compta.import-excel') }}" enctype="multipart/form-data" class="space-y-4"
                  x-data="{ j: @js((string) $jImport), types: @js($typesJ), t: @js(old('type', $typesJ[$jImport] ?? 'libre')), aides: @js($aides), envoi: false, modele: @js(url('comptabilite/import-excel/modele')),
                           mis: @js($modelesImport), mi: @js((string) old('modele', '')), cf: @js($comptesFact),
                           get factures() { return (this.t === 'achat' || this.t === 'vente') && ! this.mis[this.mi]?.vent },
                           choisir() { const m = this.mis[this.mi]; if (! m) return; this.t = m.type; if (m.journal) this.j = m.journal } }"
                  x-init="choisir()"
                  @submit="envoi = true">@csrf
                <div class="grid gap-4 md:grid-cols-2">
                    @if($modelesImport->isNotEmpty())
                    <div class="md:col-span-2"><label class="label" for="ix-m">Modèle d’import</label>
                        <select id="ix-m" name="modele" class="input" x-model="mi" @change="choisir()"><option value="">Reconnaissance automatique de l’en-tête</option>@foreach($modelesImport as $mo)<option value="{{ $mo->id }}">{{ $mo->nom }} — {{ \App\Services\ImportJournal::TYPES[$mo->type] ?? $mo->type }}</option>@endforeach</select>
                        <p class="mt-1 text-xs text-slate-500">Les modèles se définissent dans Comptabilité → <a href="{{ $u('param') }}" class="text-brand-600 hover:underline">Paramétrage</a>.</p></div>
                    @endif
                    <div><label class="label" for="ix-j">Journal *</label>
                        <select id="ix-j" name="journal" class="input" x-model="j" @change="t = types[j] || 'libre'" required>@foreach($journaux as $k => $l)<option value="{{ $k }}">{{ $k }} — {{ $l }}</option>@endforeach</select></div>
                    <div><label class="label" for="ix-t">Tableau *</label>
                        <select id="ix-t" name="type" class="input" x-model="t" :disabled="!! mis[mi]" required>@foreach(\App\Services\ImportJournal::TYPES as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                    <div><label class="label" for="ix-d">Date de l’écriture <span x-show="t === 'paie'">*</span></label>
                        <input id="ix-d" type="date" name="date" {!! \App\Support\Exercice::bornes($client->id) !!} value="{{ old('date') }}" class="input" :required="t === 'paie'">
                        <p class="mt-1 text-xs text-slate-500" x-text="t === 'paie' ? 'Fin du mois de paie, si le tableau n’a pas de colonne Date.' : 'Facultative : appliquée aux lignes sans date.'"></p></div>
                    <div><label class="label" for="ix-f">Fichier (Excel ou CSV) *</label>
                        <input id="ix-f" type="file" name="fichier" class="input" accept=".xlsx,.xls,.ods,.csv,.txt" required></div>
                </div>
                {{-- Factures d'achats, de ventes… : compte de chaque colonne de montant --}}
                <fieldset x-show="factures" class="rounded-lg border border-slate-200 p-3 dark:border-slate-700">
                    <legend class="px-1 text-sm font-medium">Comptes des colonnes <span class="text-xs font-normal text-slate-500" x-text="t === 'achat' ? '(au débit)' : '(au crédit)'"></span></legend>
                    <datalist id="ix-cpts" data-plan>@foreach($plan as $n => $lib)<option value="{{ $n }}">{{ $lib }}</option>@endforeach</datalist>
                    <div class="grid gap-3 sm:grid-cols-4">
                        @foreach(\App\Services\ImportJournal::COMPTES_FACTURES as $k => $lib)
                            <div><label class="label" for="ix-c-{{ $k }}">{{ $lib }}</label>
                                <input id="ix-c-{{ $k }}" name="comptes[{{ $k }}]" x-model="cf[t === 'vente' ? 'vente' : 'achat'].{{ $k }}" :disabled="! factures"
                                       list="ix-cpts" inputmode="numeric" pattern="\d{1,20}" class="input font-mono" data-compte autocomplete="off" placeholder="{{ $k === 'fodec' ? 'ex. 6058 / 4368' : '' }}">
                                <p class="mt-0.5 truncate text-xs text-slate-400" data-compte-libelle></p></div>
                        @endforeach
                    </div>
                    <p class="mt-2 text-xs text-slate-500">Une colonne « Compte » remplie dans le fichier prime sur le compte du HT pour sa ligne. Un compte n’est exigé que si le fichier comporte des montants dans la colonne correspondante. Les comptes saisis sont retenus pour le prochain import du dossier.</p>
                    @error('comptes.*')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                </fieldset>
                <div class="rounded-lg bg-slate-50 p-3 text-xs text-slate-600 dark:bg-slate-800/40 dark:text-slate-300">
                    <p x-text="aides[t]"></p>
                    <a :href="modele + '/' + t" class="mt-2 inline-flex items-center gap-1 font-medium text-brand-600 hover:underline"><x-icon name="download" class="h-3.5 w-3.5"/> Télécharger le modèle de ce tableau</a>
                </div>
                <label class="flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300"><input type="checkbox" name="forcer" value="1" class="rounded border-slate-300 text-brand-600" @checked(old('forcer'))>
                    Importer quand même si ce fichier a déjà été importé dans le dossier (ses écritures seraient doublées)</label>
                <ul class="list-disc space-y-1 pl-5 text-xs text-slate-500">
                    <li x-show="! mis[mi]">L’en-tête du tableau est reconnu automatiquement (ordre des colonnes libre) ; les lignes de total sont ignorées.</li>
                    <li x-show="!! mis[mi]">Les colonnes sont lues selon le modèle choisi ; les lignes vides et de total sont ignorées.</li>
                    <li>Tout le fichier est contrôlé avant l’enregistrement : à la moindre erreur (compte absent du plan, pièce déséquilibrée, date invalide), rien n’est comptabilisé.</li>
                    <li>Les écritures importées forment un lot (Journal par lot) et peuvent être supprimées une à une.</li>
                </ul>
                <div class="flex justify-end"><button class="btn-primary" :disabled="envoi"><x-icon name="upload" class="h-4 w-4"/> <span x-text="envoi ? 'Import en cours…' : 'Importer et comptabiliser'"></span></button></div>
            </form>
        </x-modal>
        @endif
        <x-modal name="journaux" title="Journaux du dossier" size="max-w-3xl">
            @php $ajoutes = array_column(\App\Models\Ecriture::journauxAjoutes($client->id), 'code'); $comptesJ = \App\Models\Ecriture::comptesJournaux($client->id); @endphp
            <datalist id="cpts-jn" data-plan>@foreach($plan as $n => $lib)<option value="{{ $n }}">{{ $lib }}</option>@endforeach</datalist>
            <form id="jn-comptes" method="POST" action="{{ route('compta.journaux') }}">@csrf</form>
            @foreach($ajoutes as $k)<form id="jn-retirer-{{ $k }}" method="POST" action="{{ route('compta.journaux') }}" onsubmit="return confirm('Retirer le journal {{ $k }} ?')">@csrf<input type="hidden" name="retirer" value="{{ $k }}"></form>@endforeach
            <table class="w-full text-sm">
                <thead><tr class="border-b border-slate-200 text-left text-xs uppercase text-slate-500 dark:border-slate-700"><th class="py-2">Code</th><th>Libellé</th><th class="w-44">Compte associé</th><th></th></tr></thead>
                @foreach($journaux as $k => $l)
                    @php $estAjoute = in_array((string) $k, $ajoutes, true); @endphp
                    <tr class="border-b border-slate-100 dark:border-slate-800">
                        <td class="w-28 py-1 pr-2">@if($chef && $estAjoute)<input form="jn-comptes" name="codes[{{ $k }}]" value="{{ $k }}" maxlength="10" class="input !py-1 font-mono uppercase" required aria-label="Code du journal {{ $k }}">
                            @else<span class="font-mono" @if(! $estAjoute) title="Code standard : utilisé par les comptabilisations automatiques, il ne se modifie pas" @endif>{{ $k }}</span>@endif</td>
                        <td class="py-1 pr-2">@if($chef)<input form="jn-comptes" name="libelles[{{ $k }}]" value="{{ $l }}" maxlength="60" class="input !py-1" @if(! $estAjoute) placeholder="{{ \App\Models\Ecriture::JOURNAUX[$k] ?? '' }}" @endif aria-label="Libellé du journal {{ $k }}">@else{{ $l }}@endif</td>
                        <td class="py-1">@if($chef)<input form="jn-comptes" name="comptes[{{ $k }}]" value="{{ $comptesJ[$k] ?? '' }}" list="cpts-jn" class="input !py-1 font-mono" placeholder="—" data-compte autocomplete="off" aria-label="Compte associé au journal {{ $k }}">
                            @else<span class="font-mono">{{ $comptesJ[$k] ?? '—' }}</span>@endif
                            @if(isset($comptesJ[$k]))<p class="truncate text-xs text-slate-400" data-compte-libelle>{{ \App\Services\Compta::libelle((string) $comptesJ[$k]) }}</p>@endif</td>
                        <td class="text-right">@if(in_array((string) $k, $ajoutes, true))
                            @if($chef)<button form="jn-retirer-{{ $k }}" class="btn-ghost btn-sm !text-rose-600">Retirer</button>@else<span class="badge-gray">Ajouté</span>@endif
                        @else <span class="text-xs text-slate-400">Standard</span> @endif</td></tr>
                @endforeach
            </table>
            @if($chef)
                <div class="mt-3 flex justify-end"><button form="jn-comptes" class="btn-secondary btn-sm"><x-icon name="check" class="h-4 w-4"/> Enregistrer les journaux</button></div>
                <form method="POST" action="{{ route('compta.journaux') }}" class="mt-4 grid grid-cols-12 items-end gap-2 border-t border-slate-100 pt-4 dark:border-slate-800">@csrf
                    <div class="col-span-2"><label class="label" for="jn-code">Code</label><input id="jn-code" name="code" class="input font-mono uppercase" maxlength="10" placeholder="BQ2" required></div>
                    <div class="col-span-5"><label class="label" for="jn-lib">Libellé</label><input id="jn-lib" name="libelle" class="input" maxlength="60" placeholder="Banque BIAT" required></div>
                    <div class="col-span-3"><label class="label" for="jn-cpt">Compte associé</label><input id="jn-cpt" name="compte" list="cpts-jn" class="input font-mono" placeholder="5322" data-compte autocomplete="off"></div>
                    <div class="col-span-2"><button class="btn-primary w-full"><x-icon name="plus" class="h-4 w-4"/> Ajouter</button></div>
                </form>
                <p class="mt-2 text-xs text-slate-400">Le libellé de chaque journal se modifie dans le tableau ; le code aussi pour un journal ajouté : ses écritures, relevés et modèles passent au nouveau code. Les codes standard (ACH, VTE, BQ, PAI…) restent fixes car l’application y comptabilise automatiquement. Le compte associé (banque, caisse…) est proposé en première ligne des écritures saisies dans le journal. Un journal ajouté ne peut être retiré que s’il ne contient aucune écriture.</p>
            @endif
        </x-modal>

    @elseif($tab === 'bal')
        @php $pv = ['annee' => $annee, 'vue' => $vue] + ($vue === 'centralisee' ? ['niveau' => $niveau] : []); @endphp
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1">
                @foreach(\App\Services\Balances::VUES as $k => $l)<a href="{{ $u('bal', ['vue' => $k]) }}" class="{{ $vue === $k ? 'badge-blue' : 'badge-gray' }} !py-1">Balance {{ mb_strtolower($l) }}</a>@endforeach
                @if($vue === 'centralisee')
                    <form class="ml-2 flex items-center gap-2 text-sm"><input type="hidden" name="tab" value="bal"><input type="hidden" name="annee" value="{{ $annee }}"><input type="hidden" name="vue" value="centralisee">
                        <label for="bal-niv" class="text-slate-500">Regroupement</label>
                        <select id="bal-niv" name="niveau" class="input !w-auto !py-1" onchange="this.form.submit()">@foreach(\App\Services\Balances::NIVEAUX as $k => $l)<option value="{{ $k }}" @selected($niveau === $k)>{{ $l }}</option>@endforeach</select></form>
                @endif
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('compta.balance-n1', ['annee' => $annee]) }}" class="btn-secondary" title="Nouveau dossier : soldes de clôture de l’exercice précédent"><x-icon name="upload" class="h-4 w-4"/> Reprendre la balance {{ $annee - 1 }}</a>
                <a href="{{ route('compta.balance.csv', $pv) }}" class="btn-secondary"><x-icon name="download" class="h-4 w-4"/> Excel (CSV)</a>
                <a href="{{ route('compta.balance.print', $pv) }}" target="_blank" class="btn-primary"><x-icon name="printer" class="h-4 w-4"/> Imprimer / PDF</a>
            </div>
        </div>
        @include('compta._balance-vue')

    @elseif($tab === 'gl')
        @include('compta._grand-livre')

    @elseif($tab === 'plan')
        @php $propres = \App\Models\Compte::where('client_id', $client->id)->pluck('numero')->flip(); @endphp
        <div class="grid gap-6 lg:grid-cols-3">
            <div class="card lg:col-span-2" x-data="{ q: '' }"><div class="card-h"><h2 class="card-t">Plan comptable</h2><span class="text-xs text-slate-400">Plan comptable tunisien (système comptable des entreprises) · {{ count($plan) }} comptes @if($propres->count())· dont {{ $propres->count() }} propres au dossier @endif</span></div>
                <div class="border-b border-slate-100 px-4 py-2 dark:border-slate-800"><input x-model="q" class="input !py-1" placeholder="Rechercher un compte (numéro ou intitulé)…" aria-label="Rechercher un compte"></div>
                <div class="max-h-[70vh] overflow-y-auto"><table class="tbl"><tbody>@foreach($plan as $n => $l)<tr x-show="! q || @js(mb_strtolower($n.' '.$l)).includes(q.toLowerCase())"><td class="w-24 font-mono text-xs">{{ $n }}</td><td>{{ $l }}@if(isset($propres[$n])) <span class="badge-blue !py-0 text-[10px]" title="Compte importé pour ce dossier">dossier</span>@endif</td></tr>@endforeach</tbody></table></div></div>
            <div class="space-y-6 self-start">
                <form method="POST" action="{{ route('compta.comptes.store') }}" class="card card-b space-y-3">@csrf
                    <h2 class="card-t">Ajouter un compte</h2>
                    <x-field label="Numéro" name="numero" required placeholder="6011"/>
                    <x-field label="Libellé" name="libelle" required/>
                    <button class="btn-primary w-full">Ajouter</button>
                </form>
                <form method="POST" action="{{ route('compta.plan.importer') }}" enctype="multipart/form-data" class="card card-b space-y-3" x-data="{ envoi: false }" @submit="envoi = true">@csrf
                    <h2 class="card-t">Importer un plan comptable</h2>
                    <p class="text-xs text-slate-500">Pour le dossier <b>{{ $client->nom }}</b> seulement : fichier Excel ou CSV avec une colonne « Compte » et une colonne « Intitulé ». Les comptes du cabinet identiques sont ignorés ; un intitulé différent s’applique à ce dossier.</p>
                    <input type="file" name="fichier" accept=".xlsx,.xls,.ods,.csv,.txt" class="input" required aria-label="Fichier du plan comptable">
                    <button class="btn-primary w-full" :disabled="envoi"><x-icon name="upload" class="h-4 w-4"/> <span x-text="envoi ? 'Import en cours…' : 'Importer le plan comptable'"></span></button>
                    <a href="{{ route('compta.plan.modele') }}" class="inline-flex items-center gap-1 text-xs text-brand-600 hover:underline"><x-icon name="download" class="h-3.5 w-3.5"/> Modèle de fichier</a>
                </form>
                @if($chef && $propres->count())
                    <form method="POST" action="{{ route('compta.plan.retirer') }}" class="card card-b space-y-2" onsubmit="return confirm('Retirer les comptes propres au dossier qui ne sont utilisés par aucune écriture ?')">@csrf
                        <p class="text-xs text-slate-500">{{ $propres->count() }} compte(s) propre(s) à ce dossier.</p>
                        <button class="btn-secondary w-full !text-rose-600"><x-icon name="trash" class="h-4 w-4"/> Retirer les comptes du dossier non utilisés</button>
                    </form>
                @endif
            </div>
        </div>

    @elseif($tab === 'vte')
        @include('compta._ventes')

    @elseif($tab === 'bq')
        <div class="mb-4 flex flex-wrap gap-1">@foreach(['releves' => 'Relevés bancaires', 'rapprochement' => 'État de rapprochement'] as $k => $l)<a href="{{ $u('bq', $k === 'rapprochement' ? ['vue' => $k] : []) }}" class="{{ $vueBq === $k ? 'badge-blue' : 'badge-gray' }} !py-1">{{ $l }}</a>@endforeach</div>
        @if($vueBq === 'rapprochement') @include('compta._rapprochement') @else @include('compta._banque') @endif

    @elseif($tab === 'corb')
        @include('compta._supprimees')

    @elseif($tab === 'param')
        @include('compta._parametrage')
    @endif

    @include('compta._import-releve')

    <x-modal name="sauvegarde" title="Sauvegarde de la comptabilité">
        <div class="space-y-5 text-sm">
            <div>
                <h3 class="font-semibold">Dossier {{ $client->nom }}</h3>
                <p class="mt-1 text-xs text-slate-500">Écritures et lignes (avec leur lettrage, pièces supprimées comprises), paramétrage de la saisie, journaux ajoutés et leurs comptes associés, comptes ajoutés au plan comptable.</p>
                <a href="{{ route('compta.sauvegarde') }}" class="btn-primary mt-2"><x-icon name="download" class="h-4 w-4"/> Télécharger la sauvegarde du dossier</a>
            </div>
            @if($chef)
                <form method="POST" action="{{ route('compta.sauvegarde.restaurer') }}" enctype="multipart/form-data" class="space-y-2 border-t border-slate-100 pt-4 dark:border-slate-800"
                      onsubmit="return ! this.remplacer.checked || confirm('Remplacer toute la comptabilité de {{ addslashes($client->nom) }} par la sauvegarde ? La comptabilité actuelle sera d’abord sauvegardée sur le serveur.')">@csrf
                    <h3 class="font-semibold">Restaurer une sauvegarde dans ce dossier</h3>
                    <input type="file" name="fichier" accept=".json,application/json" class="input" required aria-label="Fichier de sauvegarde">
                    <label class="flex items-center gap-2"><input type="checkbox" name="remplacer" value="1" class="rounded border-slate-300 text-brand-600"> Remplacer la comptabilité actuelle du dossier</label>
                    <p class="text-xs text-slate-500">Un dossier qui a déjà des écritures n’est remplacé que si la case est cochée ; sa comptabilité actuelle est alors sauvegardée sur le serveur avant la restauration.</p>
                    <button class="btn-secondary"><x-icon name="upload" class="h-4 w-4"/> Restaurer</button>
                </form>
                <div class="border-t border-slate-100 pt-4 dark:border-slate-800">
                    <h3 class="font-semibold">Toute la base</h3>
                    <p class="mt-1 text-xs text-slate-500">Copie complète de la base de données de l’application (tous les dossiers : comptabilité, paie, clients…), à conserver en lieu sûr.</p>
                    <a href="{{ route('compta.sauvegarde.base') }}" class="btn-secondary mt-2"><x-icon name="shield" class="h-4 w-4"/> Télécharger la copie de la base</a>
                </div>
            @endif
        </div>
    </x-modal>
</x-layouts.app>
