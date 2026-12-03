<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Tableau des associés — {{ $client->nom }}</title>
<style>
    @page { margin: 14mm 12mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #111; }
    h1 { text-align: center; font-size: 17px; margin: 0 0 14px; letter-spacing: .5px; }
    .ligne { font-size: 13px; font-weight: bold; margin: 0 0 8px; }
    .ligne2 { font-size: 11px; font-weight: bold; margin: 0 0 14px; }
    .ligne2 span { display: inline-block; min-width: 300px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #000; padding: 4px 5px; }
    th { font-weight: bold; text-align: center; vertical-align: middle; height: 34px; }
    td.n { text-align: right; white-space: nowrap; }
    tr.total td { font-weight: bold; }
    .pied { margin-top: 10px; font-size: 8px; color: #555; }
    @if(! empty($apercu))
    body { background: #f1f5f9; margin: 0; padding: 0 0 30px; font-size: 12px; }
    .barre { position: sticky; top: 0; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 16px; background: #0f172a; color: #fff; font-family: system-ui, sans-serif; font-size: 13px; }
    .barre b { margin-right: auto; }
    .barre a, .barre button { border: 0; border-radius: 6px; padding: 6px 12px; background: #fff; color: #0f172a; font: inherit; text-decoration: none; cursor: pointer; }
    .barre .p { background: #2563eb; color: #fff; }
    .feuille { box-sizing: border-box; width: 297mm; max-width: calc(100% - 32px); min-height: 210mm; margin: 20px auto; padding: 14mm 12mm; background: #fff; box-shadow: 0 1px 4px rgba(0,0,0,.15); overflow-x: auto; }
    .vide { padding: 20px; border: 1px dashed #94a3b8; color: #475569; text-align: center; }
    @media print { @page { size: A4 landscape; margin: 14mm 12mm; } body { background: #fff; padding: 0; font-size: 9.5px; } .barre { display: none; } .feuille { width: auto; max-width: none; min-height: 0; margin: 0; padding: 0; box-shadow: none; } }
    @endif
</style>
</head>
<body>
@if(! empty($apercu))
    <div class="barre"><b>Aperçu · Liste des associés · {{ $client->nom }}</b>
        <button type="button" class="p" onclick="window.print()">Imprimer</button>
        @foreach(['pdf' => 'PDF', 'docx' => 'Word', 'xlsx' => 'Excel'] as $f => $lib)<a href="{{ $exporter($f) }}">{{ $lib }}</a>@endforeach
        @if(! empty($retour))<a href="{{ $retour }}">Retour</a>@endif
    </div>
    <div class="feuille">
@endif
    <h1>TABLEAU DES ASSOCIES/ACTIONNAIRES</h1>
    <p class="ligne">IDENTIFIANT UNIQUE : {{ $identifiant }} &nbsp;&nbsp; {{ mb_strtoupper($client->nom) }}</p>
    <p class="ligne2"><span>CAPITAL SOCIAL : {{ $client->capital > 0 ? number_format((float) $client->capital, 3, ',', ' ') : '' }}</span>
        VALEUR NOMINAL : {{ $client->valeur_nominale !== null ? number_format((float) $client->valeur_nominale, 3, ',', ' ') : '' }}</p>
    <table>
        <thead><tr>@foreach(\App\Services\Exports\ListeAssocies::COLONNES as $col)<th>{{ $col }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach($lignes as $l)
            <tr>
                <td>{{ $l['genre'] }}</td>
                <td>{{ $l['nom'] }}</td>
                <td>{{ $l['type'] }}</td>
                <td>{{ $l['numero'] }}</td>
                <td>{{ $l['naissance'] ? \Carbon\Carbon::parse($l['naissance'])->format('d/m/Y') : '' }}</td>
                <td>{{ $l['nationalite'] }}</td>
                <td class="n">{{ $total ? number_format($l['total'] / $total * 100, 2, ',', ' ').' %' : '' }}</td>
                <td class="n">{{ $l['numeraire'] }}</td>
                <td class="n">{{ $l['nature'] }}</td>
                <td class="n">{{ $l['total'] }}</td>
            </tr>
        @endforeach
        @if($lignes)
            <tr class="total">
                <td></td><td>TOTAL</td><td></td><td></td><td></td><td></td>
                <td class="n">{{ $total ? number_format(array_sum(array_column($lignes, 'total')) / $total * 100, 2, ',', ' ').' %' : '' }}</td>
                <td class="n">{{ array_sum(array_column($lignes, 'numeraire')) }}</td>
                <td class="n">{{ array_sum(array_column($lignes, 'nature')) }}</td>
                <td class="n">{{ array_sum(array_column($lignes, 'total')) }}</td>
            </tr>
        @endif
        </tbody>
    </table>
    @if(! empty($apercu) && ! $lignes)<p class="vide">Aucun associé sur la fiche client : complétez les associés (ou le gérant associé) pour remplir le tableau.</p>@endif
    <p class="pied">Établi d’après la fiche client le {{ now()->format('d/m/Y') }}.</p>
@if(! empty($apercu))</div>@if(request()->boolean('imprimer'))<script>window.addEventListener('load', () => window.print());</script>@endif @endif
</body>
</html>
