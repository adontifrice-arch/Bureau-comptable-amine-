<?php

namespace App\Http\Controllers;

use App\Models\FactureVente;
use App\Models\ModeleSaisie;
use App\Services\Compta;
use App\Services\Saisie;
use App\Support\CabinetCourant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Paramétrage de la saisie, modèles de factures d'achat / de vente et factures de vente du dossier. */
class SaisieController extends Controller
{
    // ---------- Paramétrage du dossier ----------
    public function parametres(Request $r)
    {
        $client = $this->dossier($r);
        abort_unless($client, 404);
        $cpt = 'nullable|regex:/^\d{1,10}$/';
        $d = $r->validate([
            'achat.compte_tiers' => 'required|regex:/^\d{1,10}$/', 'achat.tva_taux' => 'required|numeric|min:0|max:100',
            'achat.timbre' => 'nullable|numeric|min:0', 'achat.retenue_taux' => 'nullable|numeric|min:0|max:100', 'achat.tva_deductible' => 'nullable|boolean',
            'achat.comptes' => 'nullable|array|max:60', 'achat.comptes.*.compte' => $cpt, 'achat.comptes.*.tva_taux' => 'nullable|numeric|min:0|max:100',
            'vente.compte_tiers' => 'required|regex:/^\d{1,10}$/', 'vente.tva_taux' => 'required|numeric|min:0|max:100',
            'vente.timbre' => 'nullable|numeric|min:0', 'vente.compte_timbre' => 'required|regex:/^\d{1,10}$/',
            'vente.comptes' => 'nullable|array|max:60', 'vente.comptes.*.compte' => 'nullable|regex:/^7\d{0,9}$/', 'vente.comptes.*.tva_taux' => 'nullable|numeric|min:0|max:100',
            'banque.compte' => 'required|regex:/^\d{1,10}$/', 'banque.attente' => 'required|regex:/^\d{1,10}$/',
            'banque.regles' => 'nullable|array|max:100', 'banque.regles.*.mot_cle' => 'nullable|max:100', 'banque.regles.*.compte' => $cpt,
            'comptes.longueur' => 'nullable|in:'.implode(',', array_keys(Saisie::LONGUEURS)), 'convertir' => 'nullable|boolean',
        ], ['regex' => 'Le compte doit être un numéro du plan comptable (chiffres uniquement).',
            'vente.comptes.*.compte.regex' => 'Un compte de vente proposé doit être un compte de produits (classe 7).']);
        $d['achat']['tva_deductible'] = $r->boolean('achat.tva_deductible');
        foreach (['achat', 'vente'] as $k) {
            $d[$k]['timbre'] = (float) ($d[$k]['timbre'] ?? 0);
            // Comptes proposés : lignes sans compte écartées, un compte une seule fois, taux général à défaut de taux
            $d[$k]['comptes'] = collect($d[$k]['comptes'] ?? [])->filter(fn ($x) => trim((string) ($x['compte'] ?? '')) !== '')
                ->map(fn ($x) => ['compte' => trim($x['compte']), 'tva_taux' => (float) ($x['tva_taux'] ?? $d[$k]['tva_taux'])])
                ->unique('compte')->values()->all();
            $d[$k]['compte'] = $d[$k]['comptes'][0]['compte'] ?? '';
        }
        $d['achat']['retenue_taux'] = (float) ($d['achat']['retenue_taux'] ?? 0);
        $d['banque']['regles'] = collect($d['banque']['regles'] ?? [])->filter(fn ($x) => trim($x['mot_cle'] ?? '') !== '' && trim($x['compte'] ?? '') !== '')
            ->map(fn ($x) => ['mot_cle' => trim($x['mot_cle']), 'compte' => trim($x['compte'])])->values()->all();
        $d['comptes'] = ['longueur' => (int) ($d['comptes']['longueur'] ?? 0)];
        unset($d['convertir']);
        // Tous les comptes du paramétrage doivent exister dans le plan comptable
        Compta::exigerNumeros(array_merge([$d['achat']['compte_tiers'], $d['vente']['compte_tiers'], $d['vente']['compte_timbre'], $d['banque']['compte'], $d['banque']['attente']],
            array_column($d['achat']['comptes'], 'compte'), array_column($d['vente']['comptes'], 'compte'), array_column($d['banque']['regles'], 'compte')));
        Saisie::enregistrer($client->id, $d);
        $this->log('Paramétrage de la saisie comptable', $client->id);
        $msg = 'Paramétrage enregistré pour '.$client->nom.'.';
        // Écritures déjà passées : converties à la nouvelle longueur si demandé (401 → 401000), pour une balance homogène
        if ($r->boolean('convertir') && $d['comptes']['longueur'] > 0) {
            $n = Saisie::convertirEcritures($client->id, $d['comptes']['longueur']);
            $this->log('Conversion des comptes des écritures à '.$d['comptes']['longueur'].' chiffres ('.$n.' lignes)', $client->id);
            $msg .= ' '.$n.' ligne(s) d’écriture converties à '.$d['comptes']['longueur'].' chiffres.';
        }
        return back()->with('ok', $msg);
    }

    // ---------- Modèles ----------
    private function modele(Request $r): array
    {
        $d = $r->validate(['type' => 'required|in:achat,vente', 'nom' => 'required|max:100', 'tiers' => 'nullable|max:255', 'matricule_fiscal' => 'nullable|max:50',
            'description' => 'nullable|max:255', 'compte' => 'nullable|regex:/^\d{1,10}$/', 'tva_taux' => 'nullable|numeric|min:0|max:100',
            'comptes' => 'nullable|array|max:30', 'comptes.*.compte' => 'nullable|regex:/^\d{1,10}$/', 'comptes.*.tva_taux' => 'nullable|numeric|min:0|max:100',
            'timbre' => 'nullable|numeric|min:0', 'retenue_taux' => 'nullable|numeric|min:0|max:100', 'tva_deductible' => 'nullable|boolean'],
            ['regex' => 'Le compte doit être un numéro du plan comptable (chiffres uniquement).']);
        // Lignes « compte · taux » : sans compte écartées, un compte une seule fois ; le premier est appliqué au modèle
        $lignes = $d['comptes'] ?? ($d['compte'] ?? null ? [['compte' => $d['compte'], 'tva_taux' => $d['tva_taux'] ?? null]] : []);
        $taux = (float) ($d['tva_taux'] ?? ($lignes[0]['tva_taux'] ?? null) ?? 19);
        $lignes = collect($lignes)->filter(fn ($x) => trim((string) ($x['compte'] ?? '')) !== '')
            ->map(fn ($x) => ['compte' => trim($x['compte']), 'tva_taux' => (float) ($x['tva_taux'] ?? $taux)])->unique('compte')->values()->all();
        Compta::exigerNumeros(array_column($lignes, 'compte'));
        $d['comptes'] = $lignes;
        $d['compte'] = $lignes[0]['compte'] ?? null;
        $d['tva_taux'] = $lignes[0]['tva_taux'] ?? $taux;
        return ['timbre' => (float) ($d['timbre'] ?? 0), 'retenue_taux' => (float) ($d['retenue_taux'] ?? 0), 'tva_deductible' => $r->boolean('tva_deductible', true)] + $d;
    }

    public function modeleStore(Request $r)
    {
        $client = $this->dossier($r);
        abort_unless($client, 404);
        $m = ModeleSaisie::create($this->modele($r) + ['client_id' => $client->id]);
        return back()->with('ok', 'Modèle « '.$m->nom.' » créé.');
    }

    public function modeleUpdate(Request $r, ModeleSaisie $modele)
    {
        $modele->update($this->modele($r));
        return back()->with('ok', 'Modèle modifié.');
    }

    public function modeleDestroy(ModeleSaisie $modele)
    {
        $modele->delete();
        return back()->with('ok', 'Modèle supprimé.');
    }

    // ---------- Factures de vente ----------
    private function vente(Request $r): array
    {
        // Lignes « compte · HT · taux · TVA » (ou, saisie à une seule ligne, champs ht / compte / tva_taux / tva)
        $ventilee = $r->has('lignes');
        $d = $r->validate(['date' => 'required|date', 'tiers' => 'required|max:255', 'matricule_fiscal' => 'nullable|max:50', 'reference' => 'nullable|max:100',
            'description' => 'nullable|max:255', 'timbre' => 'nullable|numeric|min:0', 'fichier' => 'nullable|file|max:20480|mimes:pdf,jpg,jpeg,png,webp'] + ['suspension_ref' => 'nullable|max:20'] + FactureVente::reglesSuspension() + ($ventilee
            ? ['lignes' => 'required|array|min:1|max:50', 'lignes.*.compte' => 'nullable|regex:/^7\d{0,9}$/', 'lignes.*.ht' => 'nullable|numeric|min:0',
                'lignes.*.tva_taux' => 'nullable|numeric|min:0|max:100', 'lignes.*.tva' => 'nullable|numeric|min:0']
            : ['ht' => 'required|numeric|min:0.001', 'tva_taux' => 'nullable|numeric|min:0', 'tva' => 'nullable|numeric|min:0', 'compte' => 'nullable|regex:/^7\d{0,9}$/']),
            ['compte.regex' => 'Le compte de vente doit être un compte de produits (classe 7).', 'lignes.*.compte.regex' => 'Un compte de vente doit être un compte de produits (classe 7).']);
        unset($d['fichier']);
        $lignes = $ventilee ? $d['lignes'] : [['compte' => $d['compte'] ?? '', 'ht' => $d['ht'], 'tva_taux' => $d['tva_taux'] ?? null, 'tva' => $r->filled('tva') ? $d['tva'] : null]];
        $v = FactureVente::ventiler($lignes, (float) ($d['tva_taux'] ?? Saisie::vente((int) session('dossier'))['tva_taux']));
        if ($v['ht'] <= 0) throw \Illuminate\Validation\ValidationException::withMessages(['lignes' => 'Saisissez au moins une ligne avec un montant HT.']);
        unset($d['lignes']);
        $d = $v + $d;
        $d['timbre'] = $d['timbre'] ?? 0;
        return FactureVente::appliquerSuspension($d, $r->boolean('tva_suspension'));
    }

    public function venteStore(Request $r)
    {
        $client = $this->dossier($r);
        abort_unless($client, 404);
        $d = $this->vente($r);
        if ($r->hasFile('fichier')) $d['fichier'] = $r->file('fichier')->store('factures-ventes/'.CabinetCourant::exiger());
        FactureVente::create($d + ['client_id' => $client->id, 'statut' => 'prop']);
        if ($r->boolean('memoriser')) ModeleSaisie::memoriser($client->id, 'vente', $d, $d['tiers']);
        return back()->with('ok', 'Facture de vente enregistrée : en attente de validation par le chef comptable.');
    }

    public function venteUpdate(Request $r, FactureVente $fv)
    {
        if ($fv->statut === 'val') return back()->with('err', 'Facture déjà comptabilisée : annulez d’abord l’écriture.');
        $d = $this->vente($r);
        if ($r->hasFile('fichier')) $d['fichier'] = $r->file('fichier')->store('factures-ventes/'.CabinetCourant::exiger());
        $fv->update($d + ['statut' => 'prop', 'motif_rejet' => null]);
        if ($r->boolean('memoriser')) ModeleSaisie::memoriser($fv->client_id, 'vente', $d, $d['tiers']);
        return back()->with('ok', 'Facture de vente modifiée.');
    }

    public function venteDestroy(FactureVente $fv)
    {
        if ($fv->statut === 'val') return back()->with('err', 'Facture comptabilisée : annulez d’abord l’écriture.');
        if ($fv->fichier) Storage::delete($fv->fichier);
        $fv->delete();
        return back()->with('ok', 'Facture de vente supprimée.');
    }

    public function venteFichier(FactureVente $fv)
    {
        abort_unless($fv->fichier && Storage::exists($fv->fichier), 404);
        return Storage::response($fv->fichier);
    }

    /** Validation par le chef comptable → journal des ventes. */
    public function venteValider(FactureVente $fv)
    {
        if ($fv->statut === 'val') return back()->with('err', 'Facture déjà comptabilisée.');
        if ($fv->selonModele() && ($err = $fv->erreurSelonModele())) return back()->with('err', $err);
        if (! $fv->selonModele() && $fv->compteManquant()) return back()->with('err', 'Choisissez le compte de vente de chaque ligne avant de valider (bouton modifier).');
        $ok = DB::transaction(function () use ($fv) {
            // Passage à « val » conditionnel et atomique : une seule comptabilisation même en cas de double envoi
            if (! FactureVente::whereKey($fv->id)->where('statut', '!=', 'val')->update(['statut' => 'val', 'valide_par' => auth()->id()])) return false;
            Compta::passer($fv->client_id, $fv->date->format('Y-m-d'), $fv->journalEcriture('VTE'), $fv->selonModele() ? $fv->libelleEcriture() : 'Facture '.($fv->reference ?: '').' – '.$fv->tiers, $fv->lignesEcriture(), 'fv:'.$fv->id, auth()->id());
            return true;
        });
        if (! $ok) return back()->with('err', 'Facture déjà comptabilisée.');
        $fv->refresh();
        $this->log('Validation de la facture de vente '.$fv->tiers.' '.$fv->reference, $fv->client_id);
        \App\Services\TraitementPieces::apresValidation($fv->document_id);
        return back()->with('ok', 'Facture validée et comptabilisée au journal des ventes.');
    }

    public function venteRejeter(Request $r, FactureVente $fv)
    {
        if ($fv->statut === 'val') return back()->with('err', 'Facture déjà comptabilisée.');
        $fv->update(['statut' => 'rej', 'motif_rejet' => $r->input('motif') ?: 'Rejetée par le chef comptable']);
        \App\Services\TraitementPieces::apresValidation($fv->document_id);
        return back()->with('ok', 'Facture rejetée.');
    }
}
