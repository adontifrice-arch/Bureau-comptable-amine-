<?php

namespace App\Services;

use App\Models\EcritureLigne;

/**
 * Grand livre auxiliaire : pour chaque compte de tiers (fournisseurs 40, clients 41, personnel 42), le solde au 1er janvier,
 * les mouvements de l'exercice avec le solde progressif, puis les totaux du compte, de la section et de l'ensemble.
 */
class GrandLivre
{
    /**
     * @param ?string $section racine de Balances::AUXILIAIRES (40, 41, 42), ou null pour toutes
     * @param ?string $compte  compte ou début de compte (ex. 411 ou 411002), pour restreindre aux tiers concernés
     * @return array{sections: array, T: array{report: float, debit: float, credit: float, solde: float}}
     */
    public static function auxiliaire(int $client, int $annee, ?string $section = null, ?string $compte = null): array
    {
        $racines = array_keys(Balances::AUXILIAIRES);
        if ($section !== null && in_array($section, array_map('strval', $racines), true)) $racines = [$section];
        $debut = $annee.'-01-01';

        $lignes = EcritureLigne::query()->join('ecritures', 'ecritures.id', '=', 'ecriture_lignes.ecriture_id')
            ->whereNull('ecritures.deleted_at')->where('ecritures.client_id', $client)->whereDate('ecritures.date', '<=', $annee.'-12-31')
            ->where(fn ($q) => collect($racines)->each(fn ($rc) => $q->orWhere('ecriture_lignes.compte', 'like', $rc.'%')))
            ->when($compte, fn ($q, $c) => $q->where('ecriture_lignes.compte', 'like', $c.'%'))
            ->orderBy('ecriture_lignes.compte')->orderBy('ecritures.date')->orderBy('ecritures.id')
            ->get(['ecritures.id as ecriture_id', 'ecritures.date', 'ecritures.journal', 'ecritures.libelle', 'ecriture_lignes.compte', 'ecriture_lignes.debit', 'ecriture_lignes.credit']);

        $comptes = [];
        foreach ($lignes as $l) {
            $c = (string) $l->compte;
            $comptes[$c] ??= ['compte' => $c, 'libelle' => Compta::libelle($c), 'report' => 0.0, 'mouvements' => [], 'debit' => 0.0, 'credit' => 0.0];
            $date = $l->date instanceof \DateTimeInterface ? $l->date->format('Y-m-d') : substr((string) $l->date, 0, 10);
            if ($date < $debut) { $comptes[$c]['report'] += $l->debit - $l->credit; continue; }
            $comptes[$c]['mouvements'][] = ['ecriture_id' => $l->ecriture_id, 'date' => $date, 'journal' => $l->journal, 'libelle' => $l->libelle,
                'debit' => (float) $l->debit, 'credit' => (float) $l->credit];
            $comptes[$c]['debit'] += $l->debit;
            $comptes[$c]['credit'] += $l->credit;
        }

        $sections = []; $T = ['report' => 0.0, 'debit' => 0.0, 'credit' => 0.0, 'solde' => 0.0];
        foreach ($racines as $rc) {
            $S = ['report' => 0.0, 'debit' => 0.0, 'credit' => 0.0, 'solde' => 0.0]; $liste = [];
            foreach ($comptes as $c => $x) {
                if (! str_starts_with($c, (string) $rc)) continue;
                $x['report'] = r3($x['report']); $x['debit'] = r3($x['debit']); $x['credit'] = r3($x['credit']);
                $x['solde'] = r3($x['report'] + $x['debit'] - $x['credit']);
                if (! $x['mouvements'] && abs($x['solde']) < 0.0005) continue;        // compte soldé et sans mouvement sur l'exercice
                // Solde progressif de chaque mouvement, à partir du report
                $s = $x['report'];
                foreach ($x['mouvements'] as $i => $m) { $s += $m['debit'] - $m['credit']; $x['mouvements'][$i]['solde'] = r3($s); }
                $liste[] = $x;
                foreach (['report', 'debit', 'credit', 'solde'] as $k) $S[$k] += $x[$k];
            }
            if (! $liste) continue;
            $sections[(string) $rc] = ['titre' => $rc.' — '.Balances::AUXILIAIRES[$rc], 'comptes' => $liste, 'T' => array_map('r3', $S)];
            foreach (['report', 'debit', 'credit', 'solde'] as $k) $T[$k] += $S[$k];
        }
        return ['sections' => $sections, 'T' => array_map('r3', $T)];
    }

    // ---------- Grand livre général ----------

    /**
     * Filtre du grand livre général : plage « du compte … au compte … » (vide : tous les comptes ; une borne comprend ses
     * sous-comptes, 401 → 401001), ou « compte » exact (double-clic de la balance, lettrage) ou racine ; lignes lettrées ou non.
     * @return array{du: string, au: string, exact: bool, lettrage: string, plage: string}
     */
    public static function filtre(\Illuminate\Http\Request $r): array
    {
        $net = fn ($v) => preg_replace('/\s+/', '', (string) $v);
        $cpt = $net($r->input('compte'));
        $exact = $cpt !== '' && $r->boolean('exact');
        [$du, $au] = $cpt !== '' ? [$cpt, $cpt] : [$net($r->input('du')), $net($r->input('au'))];
        if ($du !== '' && $au !== '' && strcmp($du, $au) > 0 && ! str_starts_with($du, $au)) [$du, $au] = [$au, $du];
        $lettrage = in_array($r->input('lettrage'), ['non', 'oui'], true) ? $r->input('lettrage') : 'tous';
        $plage = $du === '' && $au === '' ? 'Tous les comptes' : ($exact ? 'Compte '.$du.' seul' : ($du === $au ? 'Comptes commençant par '.$du
            : 'Du compte '.($du !== '' ? $du : 'premier').' au compte '.($au !== '' ? $au : 'dernier')));
        if ($lettrage !== 'tous') $plage .= $lettrage === 'non' ? ' · lignes non lettrées' : ' · lignes lettrées';
        return compact('du', 'au', 'exact', 'lettrage', 'plage');
    }

    /** Paramètres d'adresse du filtre (liens d'impression et d'export). */
    public static function parametres(array $f, int $annee): array
    {
        return array_filter(['annee' => $annee, 'du' => $f['exact'] ? null : $f['du'], 'au' => $f['exact'] ? null : $f['au'],
            'compte' => $f['exact'] ? $f['du'] : null, 'exact' => $f['exact'] ? 1 : null, 'lettrage' => $f['lettrage'] !== 'tous' ? $f['lettrage'] : null],
            fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Lignes du grand livre général, dans l'ordre du plan (401 < 4011 < 532) puis des dates : à-nouveaux de chaque compte
     * (solde d'ouverture au 01/01 : reprise de la balance N-1, écritures antérieures ; vue « toutes les lignes ») puis mouvements.
     */
    public static function general(int $client, int $annee, array $f): \Illuminate\Support\Collection
    {
        ['du' => $du, 'au' => $au, 'exact' => $exact, 'lettrage' => $lettrage] = $f;
        $dansPlage = fn (string $c) => $exact ? $c === $du
            : ($du === '' || strcmp($c, $du) >= 0 || str_starts_with($c, $du)) && ($au === '' || strcmp($c, $au) <= 0 || str_starts_with($c, $au));
        $col = 'ecriture_lignes.compte';
        $mvt = \Illuminate\Support\Facades\DB::table('ecriture_lignes')->join('ecritures', 'ecritures.id', '=', 'ecriture_lignes.ecriture_id')
            ->whereNull('ecritures.deleted_at')->where('ecritures.client_id', $client)->whereYear('ecritures.date', $annee)
            ->when($exact, fn ($q) => $q->where($col, $du))
            ->when(! $exact && $du !== '', fn ($q) => $q->where(fn ($w) => $w->where($col, '>=', $du)->orWhere($col, 'like', $du.'%')))
            ->when(! $exact && $au !== '', fn ($q) => $q->where(fn ($w) => $w->where($col, '<=', $au)->orWhere($col, 'like', $au.'%')))
            ->when($lettrage === 'non', fn ($q) => $q->whereNull('ecriture_lignes.lettre'))
            ->when($lettrage === 'oui', fn ($q) => $q->whereNotNull('ecriture_lignes.lettre'))
            ->orderBy('ecritures.date')->orderBy('ecritures.id')
            ->select('ecriture_lignes.id', 'ecritures.id as ecriture_id', 'ecritures.date', 'ecritures.journal', 'ecritures.libelle',
                'ecriture_lignes.compte', 'debit', 'credit', 'ecriture_lignes.lettre', 'ecriture_lignes.libelle as libelle_ligne')->get();
        $an = $lettrage !== 'tous' ? collect() : collect(Compta::balance($client, $annee))
            ->filter(fn ($b) => $dansPlage((string) $b['compte']) && ($b['rd'] > 0 || $b['rc'] > 0))
            ->map(fn ($b) => (object) ['id' => null, 'ecriture_id' => null, 'date' => $annee.'-01-01', 'journal' => 'AN', 'an' => true,
                'libelle' => 'À-nouveaux — solde d’ouverture au 01/01/'.$annee, 'compte' => (string) $b['compte'], 'debit' => $b['rd'], 'credit' => $b['rc'],
                'lettre' => null, 'libelle_ligne' => null]);
        return $an->values()->concat($mvt)->sortBy(fn ($m) => (string) $m->compte."\0".(($m->an ?? false) ? 0 : 1), SORT_STRING)->values();
    }

    /**
     * Grand livre général par compte, pour l'impression et les exports : chaque compte avec ses lignes (solde progressif),
     * son total et son solde ; total général.
     * @return array{comptes: array, T: array{debit: float, credit: float, solde: float}}
     */
    public static function generalParCompte(int $client, int $annee, array $f): array
    {
        $comptes = []; $T = ['debit' => 0.0, 'credit' => 0.0];
        foreach (self::general($client, $annee, $f)->groupBy(fn ($m) => (string) $m->compte) as $c => $lignes) {
            $s = 0.0; $L = [];
            foreach ($lignes as $m) {
                $s += $m->debit - $m->credit;
                $libelle = (string) $m->libelle;
                if (! empty($m->libelle_ligne) && $m->libelle_ligne !== $m->libelle) $libelle .= ' — '.$m->libelle_ligne;
                $L[] = ['date' => substr((string) $m->date, 0, 10), 'journal' => $m->journal, 'libelle' => $libelle, 'lettre' => $m->lettre,
                    'debit' => (float) $m->debit, 'credit' => (float) $m->credit, 'solde' => r3($s), 'an' => (bool) ($m->an ?? false)];
            }
            $d = r3($lignes->sum('debit')); $cr = r3($lignes->sum('credit'));
            $comptes[] = ['compte' => (string) $c, 'libelle' => Compta::libelle((string) $c), 'lignes' => $L, 'debit' => $d, 'credit' => $cr, 'solde' => r3($d - $cr)];
            $T['debit'] += $d; $T['credit'] += $cr;
        }
        $T = array_map('r3', $T);
        return ['comptes' => $comptes, 'T' => $T + ['solde' => r3($T['debit'] - $T['credit'])]];
    }
}
