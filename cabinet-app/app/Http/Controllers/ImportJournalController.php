<?php

namespace App\Http\Controllers;

use App\Models\Ecriture;
use App\Models\ModeleImport;
use App\Services\ImportJournal;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Journal & écritures → « Importer Excel » : tableau d'achats, de ventes, état de paie, de caisse ou état libre passé dans un journal. */
class ImportJournalController extends Controller
{
    public function importer(Request $r)
    {
        $client = $this->dossier($r);
        abort_unless($client, 404);
        $d = $r->validate([
            'modele' => 'nullable|integer',
            'journal' => ['required', Rule::in(array_keys(Ecriture::journaux($client->id)))],
            'type' => ['required_without:modele', 'nullable', Rule::in(array_keys(ImportJournal::TYPES))],
            'date' => 'nullable|date',
            'fichier' => 'required|file|max:20480|extensions:xlsx,xls,ods,csv,txt',
            'comptes' => 'nullable|array',
            'comptes.*' => ['nullable', 'regex:/^\d{1,20}$/'],
        ], ['fichier.extensions' => 'Formats acceptés : Excel (.xlsx, .xls, .ods) ou CSV.', 'journal.in' => 'Choisissez un journal du dossier.',
            'comptes.*.regex' => 'Numéro de compte invalide (chiffres seulement).']);
        $modele = null;
        if (! empty($d['modele'])) {
            $modele = ModeleImport::where('client_id', $client->id)->find($d['modele']);
            if (! $modele) return back()->withInput()->with('err', 'Modèle d’import introuvable dans ce dossier.');
            $d['type'] = $modele->type;                                   // le modèle fixe le tableau
        }
        // Factures d'achats ou de ventes : comptes des colonnes HT, TVA, FODEC et timbre saisis à l'import
        $comptes = in_array($d['type'], \App\Models\ModeleImport::VENTILABLES, true) && ! $modele?->ventilation()
            ? array_filter(array_intersect_key((array) ($d['comptes'] ?? []), ImportJournal::COMPTES_FACTURES), fn ($v) => (string) $v !== '') : [];
        $f = $r->file('fichier');
        // Même fichier déjà importé dans ce dossier : refusé sauf confirmation (sinon toutes ses écritures seraient doublées)
        $empreinte = sha1_file($f->getRealPath());
        $cleEmpreintes = 'import-excel.empreintes.'.$client->id;
        $deja = ((array) \App\Models\Setting::get($cleEmpreintes, []))[$empreinte] ?? null;
        if ($deja && ! $r->boolean('forcer')) {
            return back()->withInput()->with('err', 'Ce fichier a déjà été importé le '.($deja['le'] ?? '?').' ('.($deja['n'] ?? '?').' écriture(s) au journal '.($deja['journal'] ?? '?')
                .') : l’importer de nouveau doublerait ses écritures. Cochez « Importer quand même » si c’est voulu.');
        }
        try {
            $rows = ImportJournal::lire($f->getRealPath(), strtolower($f->getClientOriginalExtension()));
            $E = ImportJournal::ecritures($rows, $d['type'], $client->id, $d['journal'], $d['date'] ?? null, $modele, $comptes);
            $n = ImportJournal::passer($client->id, $d['journal'], $E, $r->user()->id);
            if ($comptes) ImportJournal::memoriserComptes($client->id, $d['type'], ImportJournal::comptesFactures($client->id, $d['type'], $comptes));
        } catch (\App\Exceptions\CompteInexistant $e) {
            return back()->withInput()->with('err', 'Import refusé : '.$e->getMessage());
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('err', 'Import refusé, rien n’a été comptabilisé : '.$e->getMessage());
        } catch (\Throwable $e) {
            return back()->withInput()->with('err', 'Lecture du fichier impossible : '.$e->getMessage());
        }
        $empreintes = (array) \App\Models\Setting::get($cleEmpreintes, []);
        $empreintes[$empreinte] = ['le' => now()->format('d/m/Y H:i'), 'n' => $n, 'journal' => $d['journal'], 'fichier' => mb_substr($f->getClientOriginalName(), 0, 120)];
        \App\Models\Setting::put($cleEmpreintes, array_slice($empreintes, -500, null, true));   // 500 derniers fichiers du dossier
        $total = collect($E)->sum(fn ($e) => collect($e['lignes'])->sum('debit'));
        $this->log('Import Excel ('.ImportJournal::TYPES[$d['type']].($modele ? ', modèle « '.$modele->nom.' »' : '').', '.$f->getClientOriginalName().') : '.$n.' écriture(s) au journal '.$d['journal'], $client->id);
        $annee = (int) substr((string) collect($E)->min('date'), 0, 4) ?: now()->year;
        return redirect()->route('compta.index', ['tab' => 'jnl', 'journal' => $d['journal'], 'annee' => $annee])
            ->with('ok', $n.' écriture(s) importée(s) au journal '.$d['journal'].' — total '.tnd($total).'. Elles figurent aussi dans « Journal par lot ».');
    }

    public function modele(string $type)
    {
        abort_unless(isset(ImportJournal::TYPES[$type]), 404);
        return response(ImportJournal::modele($type), 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="modele-import-'.$type.'.csv"']);
    }
}
