<!DOCTYPE html>
{{-- Grand livre général : page imprimable (Imprimer / PDF du navigateur) et modèle du PDF téléchargé (dompdf, $pdf). --}}
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Grand livre {{ $annee }} — {{ $client->nom }}</title>
<style>
    @page { size: A4 portrait; margin: 12mm 10mm 14mm; }
    body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 8.5px; color: #111; margin: 0; }
    h1 { text-align: center; font-size: 15px; margin: 0 0 4px; letter-spacing: .5px; }
    .sous { text-align: center; font-size: 10px; margin: 0 0 2px; }
    .plage { text-align: center; font-size: 9px; font-style: italic; color: #444; margin: 0 0 10px; }
    table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.compte { margin-bottom: 8px; page-break-inside: avoid; }
    table.suite { margin-top: -8px; }
    table.suite tr.cpt td { font-weight: normal; font-style: italic; color: #64748b; }
    td { word-wrap: break-word; }
    thead { display: table-header-group; }
    th { background: #e2e8f0; border-bottom: 1px solid #94a3b8; padding: 3px 4px; text-align: left; }
    td { padding: 2px 4px; border-bottom: .5px solid #e2e8f0; vertical-align: top; }
    .n { text-align: right; white-space: nowrap; }
    tr.cpt td { background: #f1f5f9; font-weight: bold; border-top: 1px solid #94a3b8; padding-top: 4px; }
    tr.an td { font-style: italic; color: #92400e; }
    tr.tot td { font-weight: bold; border-top: 1px solid #94a3b8; }
    tr.gen td { font-weight: bold; background: #e2e8f0; border-top: 2px double #475569; font-size: 9.5px; }
    .barre { position: sticky; top: 0; display: flex; gap: 8px; align-items: center; padding: 10px 16px; background: #0f172a; color: #fff; font-family: Arial, sans-serif; font-size: 13px; }
    .barre a, .barre button { color: #fff; background: #2563eb; border: 0; border-radius: 6px; padding: 6px 12px; text-decoration: none; cursor: pointer; font-size: 13px; }
    .barre a.sec { background: #334155; }
    .feuille { padding: 16px 20px; }
    @media print { .barre { display: none; } .feuille { padding: 0; } }
</style>
</head>
<body>
@php $n = fn ($v) => (float) $v ? number_format((float) $v, 3, ',', ' ') : ''; $s3 = fn ($v) => number_format((float) $v, 3, ',', ' '); @endphp
@if(empty($pdf))
    <div class="barre">
        <a class="sec" href="{{ $retour }}">← Retour</a>
        <span style="flex:1">Grand livre {{ $annee }} — {{ $plage }}</span>
        <button onclick="window.print()">Imprimer / PDF</button>
        @foreach(['pdf' => 'PDF', 'xlsx' => 'Excel', 'docx' => 'Word'] as $f => $l)<a href="{{ route('compta.grand-livre-general', ['format' => $f] + $params) }}">{{ $l }}</a>@endforeach
    </div>
@endif
<div class="feuille">
    <h1>GRAND LIVRE GÉNÉRAL {{ $annee }}</h1>
    <p class="sous"><b>{{ $client->nom }}</b>{{ $client->matricule_fiscal ? ' · MF '.$client->matricule_fiscal : '' }}</p>
    <p class="plage">Du 01/01/{{ $annee }} au 31/12/{{ $annee }} — {{ $plage }}</p>
    @php $tete = '<tr><th style="width:9%">Date</th><th style="width:5%">Jnl</th><th>Libellé</th><th style="width:5%">Lettre</th><th class="n" style="width:12%">Débit</th><th class="n" style="width:12%">Crédit</th><th class="n" style="width:13%">Solde</th></tr>'; @endphp
    {{-- Un tableau par compte : rapide à mettre en page (dompdf), en-tête répété en haut de chaque compte --}}
    @forelse($G['comptes'] as $x)
        @foreach(array_chunk($x['lignes'], 40) ?: [[]] as $i => $bloc)
        <table class="compte{{ $i ? ' suite' : '' }}">
            <thead><tr class="cpt"><td colspan="7">{{ $x['compte'] }} &nbsp; {{ $x['libelle'] }}{{ $i ? ' (suite)' : '' }}</td></tr>@if(! $i){!! $tete !!}@endif</thead>
            <tbody>
            @foreach($bloc as $l)
                <tr @class(['an' => $l['an']])><td>{{ dfr($l['date']) }}</td><td>{{ $l['journal'] }}</td><td>{{ $l['libelle'] }}</td><td>{{ $l['lettre'] }}</td>
                    <td class="n">{{ $n($l['debit']) }}</td><td class="n">{{ $n($l['credit']) }}</td><td class="n">{{ $s3($l['solde']) }}</td></tr>
            @endforeach
            @if($loop->last)<tr class="tot"><td colspan="4" class="n">Total {{ $x['compte'] }}</td><td class="n">{{ $s3($x['debit']) }}</td><td class="n">{{ $s3($x['credit']) }}</td><td class="n">{{ $s3($x['solde']) }}</td></tr>@endif
            </tbody>
        </table>
        @endforeach
    @empty
        <p style="text-align:center;padding:20px;color:#64748b">Aucun mouvement sur {{ $annee }}.</p>
    @endforelse
    @if($G['comptes'])
        <table class="compte"><tr class="gen"><td class="n">TOTAL GÉNÉRAL ({{ count($G['comptes']) }} compte{{ count($G['comptes']) > 1 ? 's' : '' }})</td><td class="n" style="width:12%">{{ $s3($G['T']['debit']) }}</td><td class="n" style="width:12%">{{ $s3($G['T']['credit']) }}</td><td class="n" style="width:13%">{{ $s3($G['T']['solde']) }}</td></tr></table>
    @endif
</div>
</body>
</html>
