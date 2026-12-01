{{-- Import d'un relevé bancaire (bouton de l'en-tête, disponible sur tous les onglets) : journal de banque, mois du relevé, fichier --}}
@php
    $jBanque = \App\Models\Ecriture::journauxBanque($client->id);
    $cptJ = collect($jBanque)->map(fn ($_, $k) => \App\Models\Ecriture::compteBanque($client->id, (string) $k))->all();
    $jDefaut = old('journal', array_key_first($jBanque));
    $moisDefaut = old('mois', now()->subMonthNoOverflow()->format('Y-m'));
@endphp
<x-modal name="releve" title="Importer un relevé bancaire">
    <form method="POST" action="{{ route('compta.releves.importer') }}" enctype="multipart/form-data" class="space-y-4" x-data="{ envoi: false, j: @js((string) $jDefaut), comptes: @js($cptJ) }" @submit="envoi = true">@csrf
        <p class="text-sm text-slate-500">Dossier <b>{{ $client->nom }}</b></p>
        <div class="grid gap-4 md:grid-cols-2">
            <div><label class="label" for="rb-j">Journal de banque *</label>
                <select id="rb-j" name="journal" class="input" x-model="j" required>
                    @foreach($jBanque as $k => $l)<option value="{{ $k }}">{{ $k }} — {{ $l }}</option>@endforeach
                </select>
                <p class="mt-1 text-xs text-slate-500">Compte de banque : <b class="font-mono" x-text="comptes[j]"></b> <span x-text="window.libelleCompte ? window.libelleCompte(comptes[j]) : ''"></span></p></div>
            <div><label class="label" for="rb-m">Mois du relevé *</label>
                <input id="rb-m" type="month" name="mois" value="{{ $moisDefaut }}" class="input" required></div>
        </div>
        <div><label class="label" for="rb-f">Relevé (Excel, CSV, Word ou PDF) *</label>
            <input id="rb-f" type="file" name="fichier" required class="input" accept=".xlsx,.xls,.ods,.csv,.txt,.docx,.pdf,.jpg,.jpeg,.png"></div>
        <ul class="list-disc space-y-1 pl-5 text-xs text-slate-500">
            <li><b>Excel / CSV / Word</b> : tableau avec les colonnes Date, Libellé et Débit / Crédit (ou une colonne Montant signée).</li>
            <li><b>PDF</b> : lu en local ; le sens de chaque opération est déduit du solde. @if(config('services.anthropic.key'))Un PDF scanné ou illisible est lu par l’IA.@else Un PDF scanné nécessite la lecture par l’IA (ANTHROPIC_API_KEY non configurée).@endif</li>
            <li>Les opérations sont comptabilisées dans le journal choisi, contre son compte de banque. Une opération datée hors du mois choisi est signalée.</li>
            <li>Les opérations déjà importées sont écartées. Rien n’est comptabilisé avant la validation du chef comptable.</li>
            <li>Un autre compte bancaire ? Ajoutez son journal (BQ2…) avec son compte associé dans Journal &amp; écritures → Journaux.</li>
        </ul>
        <div class="flex justify-end"><button class="btn-primary" :disabled="envoi"><x-icon name="upload" class="h-4 w-4"/> <span x-text="envoi ? 'Lecture en cours…' : 'Importer'"></span></button></div>
    </form>
</x-modal>
