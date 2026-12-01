<?php

namespace App\Http\Controllers;

use App\Models\Compte;
use App\Services\Compta;
use App\Services\Releves\LecteurReleve;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Comptabilité → Plan comptable → « Importer un plan comptable » : comptes (numéro, intitulé) lus dans un fichier Excel ou CSV
 * et ajoutés au plan du dossier ouvert seulement. Un compte commun du cabinet de même numéro et de même intitulé n'est pas repris ;
 * d'intitulé différent, l'intitulé importé s'applique à ce dossier.
 */
class PlanComptableController extends Controller
{
    public function importer(Request $r)
    {
        $client = $this->dossier($r);
        abort_unless($client, 404);
        $r->validate(['fichier' => 'required|file|max:10240|extensions:xlsx,xls,ods,csv,txt'],
            ['fichier.extensions' => 'Formats acceptés : Excel (.xlsx, .xls, .ods) ou CSV.']);
        $f = $r->file('fichier');
        $ext = strtolower($f->getClientOriginalExtension());
        try {
            $rows = in_array($ext, ['csv', 'txt'], true) ? LecteurReleve::csv($f->getRealPath()) : LecteurReleve::tableur($f->getRealPath());
        } catch (\Throwable $e) {
            return back()->with('err', 'Lecture du fichier impossible : '.$e->getMessage());
        }
        $comptes = self::lire($rows);
        if (! $comptes) return back()->with('err', 'Aucun compte reconnu : le fichier doit comporter une colonne « Compte » (numéros) et une colonne « Intitulé ».');

        $communs = Compte::whereNull('client_id')->pluck('libelle', 'numero')->all();
        $propres = Compte::where('client_id', $client->id)->get()->keyBy('numero');
        $n = ['ajoutes' => 0, 'modifies' => 0, 'identiques' => 0];
        DB::transaction(function () use ($comptes, $communs, $propres, $client, &$n) {
            foreach ($comptes as $numero => $libelle) {
                if ($c = $propres[$numero] ?? null) {
                    if ($c->libelle !== $libelle) { $c->update(['libelle' => $libelle]); $n['modifies']++; } else $n['identiques']++;
                } elseif (isset($communs[$numero]) && mb_strtolower(trim($communs[$numero])) === mb_strtolower($libelle)) {
                    $n['identiques']++;
                } else {
                    Compte::create(['client_id' => $client->id, 'numero' => (string) $numero, 'libelle' => $libelle, 'personnalise' => true]);
                    $n['ajoutes']++;
                }
            }
        });
        Compta::oublierPlan();
        $this->log('Import du plan comptable du dossier ('.$n['ajoutes'].' compte(s) ajouté(s), '.$n['modifies'].' modifié(s))', $client->id);
        return redirect()->route('compta.index', ['tab' => 'plan'])->with('ok', count($comptes).' compte(s) lu(s) : '.$n['ajoutes'].' ajouté(s) au plan du dossier '.$client->nom
            .', '.$n['modifies'].' intitulé(s) mis à jour, '.$n['identiques'].' déjà présent(s).');
    }

    /** Retire du plan du dossier les comptes importés qui ne sont utilisés par aucune écriture. */
    public function retirer(Request $r)
    {
        $client = $this->dossier($r);
        abort_unless($client, 404);
        $utilises = DB::table('ecriture_lignes')->join('ecritures', 'ecritures.id', '=', 'ecriture_lignes.ecriture_id')
            ->where('ecritures.client_id', $client->id)->distinct()->pluck('ecriture_lignes.compte')->flip();
        $n = 0;
        foreach (Compte::where('client_id', $client->id)->get() as $c) {
            if (isset($utilises[$c->numero])) continue;
            $c->delete();
            $n++;
        }
        Compta::oublierPlan();
        $this->log('Retrait de '.$n.' compte(s) du plan du dossier', $client->id);
        return back()->with('ok', $n.' compte(s) propre(s) au dossier retiré(s). Les comptes utilisés par des écritures sont conservés.');
    }

    /** Fichier modèle à remplir (CSV ouvert par Excel). */
    public function modele()
    {
        $out = "\xEF\xBB\xBFCompte;Intitulé\r\n401001;Fournisseur STEG\r\n411001;Client Société Alpha\r\n60610;Achats de fournitures de bureau\r\n";
        return response($out, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="modele-plan-comptable.csv"']);
    }

    /**
     * Comptes du tableau : numéro => intitulé. En-tête reconnu (compte / numéro / n°, intitulé / libellé / désignation),
     * sinon la première colonne de numéros et la colonne de texte qui la suit. Les lignes de totaux ou de titres sont ignorées.
     */
    public static function lire(array $rows): array
    {
        $norm = fn ($v) => Str::lower(Str::ascii(trim(is_scalar($v) ? (string) $v : '')));
        $cNum = null; $cLib = null; $debut = 0;
        foreach (array_slice($rows, 0, 20, true) as $i => $row) {
            foreach (array_values((array) $row) as $k => $v) {
                $t = $norm($v);
                if ($cNum === null && preg_match('/^(n[o°]?\s*(de\s*)?)?(compte|numero|num|n°|no)\b/', $t) && ! str_contains($t, 'intitul') && ! str_contains($t, 'libel')) $cNum = $k;
                elseif ($cLib === null && preg_match('/intitul|libel|designation|nom du compte|denomination/', $t)) $cLib = $k;
            }
            if ($cNum !== null && $cLib !== null) { $debut = $i + 1; break; }
            $cNum = $cLib = null;
        }
        if ($cNum === null) {
            // Sans en-tête : première colonne qui contient des numéros de compte, intitulé dans la colonne de texte suivante
            foreach (array_slice($rows, 0, 30) as $row) {
                $row = array_values((array) $row);
                foreach ($row as $k => $v) {
                    if (self::numero($v) === null) continue;
                    for ($j = $k + 1; $j < count($row); $j++) if (preg_match('/\pL/u', (string) $row[$j])) { [$cNum, $cLib] = [$k, $j]; break 3; }
                }
            }
            if ($cNum === null) return [];
        }
        $out = [];
        foreach (array_slice($rows, $debut) as $row) {
            $row = array_values((array) $row);
            $numero = self::numero($row[$cNum] ?? null);
            $libelle = trim(preg_replace('/\s+/u', ' ', is_scalar($row[$cLib] ?? null) ? (string) $row[$cLib] : ''));
            if ($numero === null || $libelle === '' || preg_match('/^total/i', Str::ascii($libelle))) continue;
            $out[$numero] = Str::limit($libelle, 255, '');
        }
        return $out;
    }

    /** Numéro de compte d'une cellule (chiffres, espaces ou points tolérés : « 401 001 », « 401.001 »), sinon null. */
    private static function numero($v): ?string
    {
        if (is_float($v) && floor($v) == $v) $v = (string) (int) $v;
        $s = preg_replace('/[\s.\x{00A0}]/u', '', is_scalar($v) ? (string) $v : '');
        return preg_match('/^\d{2,10}$/', $s) ? $s : null;
    }
}
