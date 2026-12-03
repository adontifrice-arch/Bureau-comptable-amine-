<?php

namespace App\Http\Controllers;

use App\Models\Ecriture;
use App\Models\ModeleImport;
use App\Services\ImportJournal;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Comptabilité → Paramétrage → « Modèles d'import Excel » du dossier. */
class ModeleImportController extends Controller
{
    public function store(Request $r)
    {
        $client = $this->dossier($r);
        abort_unless($client, 404);
        $m = ModeleImport::create($this->valeurs($r, $client->id) + ['client_id' => $client->id]);
        $this->log('Modèle d’import Excel « '.$m->nom.' » créé', $client->id);
        return redirect()->route('compta.index', ['tab' => 'param'])->with('ok', 'Modèle d’import « '.$m->nom.' » créé.');
    }

    public function update(Request $r, ModeleImport $modele)
    {
        $client = $this->dossier($r);
        abort_unless($client && $modele->client_id === $client->id, 404);
        $modele->update($this->valeurs($r, $client->id));
        $this->log('Modèle d’import Excel « '.$modele->nom.' » modifié', $client->id);
        return redirect()->route('compta.index', ['tab' => 'param'])->with('ok', 'Modèle d’import modifié.');
    }

    public function destroy(Request $r, ModeleImport $modele)
    {
        $client = $this->dossier($r);
        abort_unless($client && $modele->client_id === $client->id, 404);
        $modele->delete();
        $this->log('Modèle d’import Excel « '.$modele->nom.' » supprimé', $client->id);
        return redirect()->route('compta.index', ['tab' => 'param'])->with('ok', 'Modèle d’import supprimé.');
    }

    private function valeurs(Request $r, int $client): array
    {
        $d = $r->validate([
            'nom' => 'required|max:100',
            'type' => ['required', Rule::in(array_keys(ImportJournal::TYPES))],
            'journal' => ['nullable', Rule::in(array_keys(Ecriture::journaux($client)))],
            'ligne_entete' => 'required|integer|min:0|max:100',
            'par_entete' => 'nullable|boolean',
            'colonnes' => 'nullable|array',
            'colonnes.*' => 'nullable|string|max:100',
            'ventilation' => 'nullable|array|max:40',
            'ventilation.*.libelle' => 'nullable|string|max:60',
            'ventilation.*.colonne' => 'nullable|string|max:100',
            'ventilation.*.compte' => 'nullable|string|max:20',
            'ventilation.*.sens' => 'nullable|in:debit,credit',
        ], ['journal.in' => 'Choisissez un journal du dossier.']);
        $parEntete = $r->boolean('par_entete');
        $champs = ImportJournal::CHAMPS[$d['type']];
        $cols = [];
        foreach ($champs as $cle => $libelle) {
            $v = trim((string) ($d['colonnes'][$cle] ?? ''));
            if ($v === '') continue;
            if (! $parEntete && ModeleImport::indiceLettre($v) === null) {
                throw ValidationException::withMessages(["colonnes.$cle" => $libelle.' : indiquez la lettre de la colonne Excel (A, B, C… AA).']);
            }
            $cols[$cle] = $parEntete ? $v : strtoupper($v);
        }
        if ($parEntete && (int) $d['ligne_entete'] === 0) {
            throw ValidationException::withMessages(['ligne_entete' => 'Pour repérer les colonnes par leur en-tête, indiquez la ligne de l’en-tête.']);
        }
        // Colonnes ventilées (achats, ventes) : libellé, colonne, compte et sens de chaque montant
        $vent = [];
        if (in_array($d['type'], ModeleImport::VENTILABLES, true)) {
            foreach (array_values($d['ventilation'] ?? []) as $i => $v) {
                $col = trim((string) ($v['colonne'] ?? '')); $cpt = preg_replace('/\s+/', '', (string) ($v['compte'] ?? ''));
                $lib = trim((string) ($v['libelle'] ?? '')) ?: 'Colonne '.($i + 1);
                if ($col === '' && $cpt === '') continue;
                if ($col === '') throw ValidationException::withMessages(["ventilation.$i.colonne" => $lib.' : indiquez la colonne du fichier.']);
                if (! $parEntete && ModeleImport::indiceLettre($col) === null) {
                    throw ValidationException::withMessages(["ventilation.$i.colonne" => $lib.' : indiquez la lettre de la colonne Excel (A, B, C… AA).']);
                }
                if (! preg_match('/^\d{1,20}$/', $cpt)) throw ValidationException::withMessages(["ventilation.$i.compte" => $lib.' : indiquez le numéro de compte.']);
                $vent[] = ['libelle' => $lib, 'colonne' => $parEntete ? $col : strtoupper($col), 'compte' => $cpt, 'sens' => ($v['sens'] ?? '') === 'credit' ? 'credit' : 'debit'];
            }
        }
        \App\Services\Compta::exigerNumeros(array_column($vent, 'compte'));        // comptes des colonnes : dans le plan comptable
        if ($vent) {
            // Montants ventilés : HT, taux, TVA, FODEC, timbre et compte de charge / produit ne servent plus ; la date reste indispensable
            $cols = array_diff_key($cols, array_flip(['ht', 'taux', 'tva', 'fodec', 'timbre', 'compte']));
            if (! isset($cols['date'])) throw ValidationException::withMessages(['colonnes.date' => 'Indiquez la colonne de la date.']);
        } else {
            $manque = collect(ImportJournal::REQUISES[$d['type']])
                ->reject(fn ($g) => collect($g)->contains(fn ($k) => isset($cols[$k])));
            if ($manque->isNotEmpty()) {
                throw ValidationException::withMessages(['colonnes' => 'Colonnes indispensables pour ce tableau : '.ImportJournal::requisesTexte($d['type'])
                    .(in_array($d['type'], ModeleImport::VENTILABLES, true) ? ' (ou des colonnes ventilées avec leurs comptes)' : '').'.']);
            }
        }
        return ['nom' => $d['nom'], 'type' => $d['type'], 'journal' => $d['journal'] ?? null, 'ligne_entete' => (int) $d['ligne_entete'],
            'par_entete' => $parEntete, 'colonnes' => $cols, 'ventilation' => $vent ?: null];
    }
}
