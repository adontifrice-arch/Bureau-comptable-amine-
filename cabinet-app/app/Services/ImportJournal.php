<?php

namespace App\Services;

use App\Models\Ecriture;
use App\Models\ModeleImport;
use App\Services\Releves\LecteurReleve;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Journal & écritures → « Importer Excel » : un tableau Excel (ou CSV) passé en écritures dans un journal du dossier.
 * - achats : une facture par ligne (date, n°, fournisseur, HT, TVA, FODEC, timbre, TTC) → charge + TVA déductible + FODEC + timbre / fournisseur ;
 * - ventes : une facture par ligne → client / produit + TVA collectée + FODEC + timbre ;
 *   les comptes des colonnes HT, TVA, FODEC et timbre sont demandés à l'import (voir comptesFactures) ;
 * - paie : état de paie (une ligne par salarié) → une écriture de paie du mois, comme la paie de l'application ;
 * - caisse : état de caisse (date, libellé, compte, recette, dépense) → une écriture par opération contre le compte de caisse ;
 * - libre : lignes date · n° de pièce · compte · libellé · débit · crédit → une écriture par pièce (OD, amortissements, à-nouveaux…).
 * Tout le fichier est contrôlé avant l'enregistrement : une seule erreur et rien n'est passé.
 */
class ImportJournal
{
    public const TYPES = [
        'achat' => 'Tableau des achats',
        'vente' => 'Tableau des ventes',
        'paie' => 'État de paie',
        'caisse' => 'État de caisse',
        'libre' => 'État libre (OD, amortissements, à-nouveaux…)',
    ];

    /** Données de chaque type, dans l'ordre du formulaire des modèles d'import (clés de COLONNES). */
    public const CHAMPS = [
        'achat' => ['date' => 'Date', 'reference' => 'N° facture', 'tiers' => 'Fournisseur', 'compte_tiers' => 'Compte fournisseur', 'compte' => 'Compte de charge',
            'libelle' => 'Libellé', 'ht' => 'Montant HT', 'taux' => 'Taux de TVA', 'tva' => 'TVA', 'fodec' => 'FODEC', 'timbre' => 'Timbre', 'ttc' => 'TTC'],
        'vente' => ['date' => 'Date', 'reference' => 'N° facture', 'tiers' => 'Client', 'compte_tiers' => 'Compte client', 'compte' => 'Compte de produit',
            'libelle' => 'Libellé', 'ht' => 'Montant HT', 'taux' => 'Taux de TVA', 'tva' => 'TVA', 'fodec' => 'FODEC', 'timbre' => 'Timbre', 'ttc' => 'TTC'],
        'paie' => ['date' => 'Date', 'nom' => 'Nom / matricule', 'brut' => 'Salaire brut', 'cnssS' => 'CNSS salariale', 'ir' => 'IRPP', 'css' => 'CSS',
            'acompte' => 'Acompte', 'retenues' => 'Autres retenues', 'net' => 'Net à payer', 'cnssP' => 'CNSS patronale', 'tfp' => 'TFP', 'fop' => 'FOPROLOS'],
        'caisse' => ['date' => 'Date', 'reference' => 'N° pièce', 'libelle' => 'Libellé', 'compte' => 'Compte de contrepartie', 'recette' => 'Recette',
            'depense' => 'Dépense', 'montant' => 'Montant (recette +, dépense −)'],
        'libre' => ['date' => 'Date', 'piece' => 'N° pièce', 'compte' => 'Compte', 'libelle' => 'Libellé', 'reference' => 'Référence', 'debit' => 'Débit', 'credit' => 'Crédit'],
    ];

    /** Colonnes indispensables, en texte (« Date ; HT ou TTC »). */
    public static function requisesTexte(string $type): string
    {
        return collect(self::REQUISES[$type])->map(fn ($g) => collect($g)->map(fn ($k) => self::CHAMPS[$type][$k])->implode(' ou '))->implode(' ; ');
    }

    /** Type proposé pour un journal. */
    public static function typeDuJournal(string $journal): string
    {
        return match ($journal) { 'ACH' => 'achat', 'VTE' => 'vente', 'PAI' => 'paie', 'CAI' => 'caisse', default => 'libre' };
    }

    /** Colonnes reconnues par type : clé => motif de l'en-tête (minuscules sans accents), dans l'ordre de priorité. */
    private const COLONNES = [
        'achat' => ['date' => '/^date/', 'compte_tiers' => '/compte\s*(du\s*)?(fournisseur|tiers)/', 'compte' => '/^(compte|cpt|imputation)/',
            'reference' => '/^(n|no|num|numero)\b.*(fact|piece)|^ref|^facture|^piece/', 'tiers' => '/fournisseur|tiers|raison sociale|^nom/',
            'libelle' => '/libel|designation|description|objet|nature/', 'fodec' => '/^(?!taux).*fodec/', 'taux' => '/^(?!.*fodec).*taux/', 'ttc' => '/ttc|net a payer|^total/',
            'ht' => '/\bht\b|hors tax|^base/', 'tva' => '/tva/', 'timbre' => '/timbre/'],
        'vente' => ['date' => '/^date/', 'compte_tiers' => '/compte\s*(du\s*)?(client|tiers)/', 'compte' => '/^(compte|cpt|imputation)/',
            'reference' => '/^(n|no|num|numero)\b.*(fact|piece)|^ref|^facture|^piece/', 'tiers' => '/client|tiers|raison sociale|^nom/',
            'libelle' => '/libel|designation|description|objet|nature/', 'fodec' => '/^(?!taux).*fodec/', 'taux' => '/^(?!.*fodec).*taux/', 'ttc' => '/ttc|net a payer|^total/',
            'ht' => '/\bht\b|hors tax|^base/', 'tva' => '/tva/', 'timbre' => '/timbre/'],
        'paie' => ['date' => '/^date/', 'nom' => '/nom|matricule|salarie|employe|agent/', 'cnssP' => '/cnss.*(patron|employeur)|charges? patronal/',
            'tfp' => '/tfp|formation prof/', 'fop' => '/foprolos/', 'cnssS' => '/cnss/', 'css' => '/css|solidarite/', 'ir' => '/irpp|^ir\b|impot|retenue a la source|^ras\b/',
            'acompte' => '/acompte|avance/', 'retenues' => '/retenue|pret|opposition/', 'brut' => '/^(?!.*imposable).*brut/', 'net' => '/^(?!.*imposable).*net/'],
        'caisse' => ['date' => '/^date/', 'compte' => '/^(compte|cpt|imputation|contrepartie)/', 'reference' => '/^(n|no|num|numero)\b|^ref|^piece|^bon/',
            'libelle' => '/libel|designation|description|objet|nature|operation/', 'recette' => '/recette|entree|encaiss|^debit/', 'depense' => '/depense|sortie|decaiss|^credit/',
            'montant' => '/montant/'],
        'libre' => ['date' => '/^date/', 'piece' => '/piece|ecriture|^(n|no|num|numero)\b/', 'compte' => '/^(compte|cpt|imputation)/',
            'libelle' => '/libel|designation|description|intitul|objet|nature/', 'reference' => '/^ref/', 'debit' => '/debit/', 'credit' => '/credit/'],
    ];

    /** Colonnes indispensables par type (au moins un des groupes). */
    public const REQUISES = [
        'achat' => [['date'], ['ht', 'ttc']], 'vente' => [['date'], ['ht', 'ttc']], 'paie' => [['brut'], ['net']],
        'caisse' => [['date'], ['compte'], ['recette', 'depense', 'montant']], 'libre' => [['date'], ['compte'], ['debit', 'credit']],
    ];

    /** Colonnes de montants des factures dont le compte est demandé à l'import. */
    public const COMPTES_FACTURES = ['ht' => 'HT', 'tva' => 'TVA', 'fodec' => 'FODEC', 'timbre' => 'Droit de timbre'];

    private static function cleComptes(int $client): string
    {
        return 'import-excel.comptes.'.$client;
    }

    /**
     * Comptes des colonnes HT, TVA, FODEC et timbre d'un tableau d'achats ou de ventes : ceux du dernier import du dossier,
     * sinon le paramétrage (charge / produit, 4366 / 4367, 6654 / compte du timbre), complétés par ceux saisis ($saisis).
     */
    public static function comptesFactures(int $client, string $type, array $saisis = []): array
    {
        $achat = $type === 'achat';
        $p = $achat ? Saisie::achat($client) : Saisie::vente($client);
        $c = ['ht' => (string) ($p['compte'] ?? '') ?: ($achat ? '' : '705'), 'tva' => $achat ? '4366' : '4367', 'fodec' => '',
            'timbre' => $achat ? '6654' : ((string) ($p['compte_timbre'] ?? '') ?: '437')];
        $memo = (array) (\App\Models\Setting::get(self::cleComptes($client), [])[$type] ?? []);
        foreach ($c as $k => $_) {
            foreach ([$memo, $saisis] as $src) {
                $v = preg_replace('/[\s.\x{00A0}]/u', '', (string) ($src[$k] ?? ''));
                if ($v !== '') $c[$k] = $v;
            }
        }
        return $c;
    }

    /** Compte de tiers par défaut (paramétrage du dossier, sinon 401 / 411). */
    private static function tiersDefaut(int $client, string $type): string
    {
        $p = $type === 'achat' ? Saisie::achat($client) : Saisie::vente($client);
        return (string) ($p['compte_tiers'] ?: ($type === 'achat' ? '401' : '411'));
    }

    /** Retient les comptes saisis pour le prochain import du dossier. */
    public static function memoriserComptes(int $client, string $type, array $comptes): void
    {
        $tout = (array) \App\Models\Setting::get(self::cleComptes($client), []);
        $tout[$type] = array_intersect_key($comptes, self::COMPTES_FACTURES);
        \App\Models\Setting::put(self::cleComptes($client), $tout);
    }

    /** Lignes du fichier (Excel ou CSV). */
    public static function lire(string $chemin, string $ext): array
    {
        return in_array($ext, ['csv', 'txt'], true) ? LecteurReleve::csv($chemin) : LecteurReleve::tableur($chemin);
    }

    /**
     * Écritures à passer : [['date', 'libelle', 'reference', 'lignes' => [[compte, debit, credit, libelle, reference]…]]…].
     * @throws RuntimeException avec la liste des erreurs (ligne du fichier)
     */
    public static function ecritures(array $rows, string $type, int $client, string $journal, ?string $dateDefaut = null, ?ModeleImport $modele = null, array $comptes = []): array
    {
        [$cols, $debut] = $modele ? self::enteteModele($rows, $modele) : self::entete($rows, $type);
        $erreurs = [];
        $E = match ($type) {
            'achat', 'vente' => $modele && $modele->ventilation()
                ? self::facturesVentilees($rows, $debut, $cols, $type, $client, $modele->ventilation(), $dateDefaut, $erreurs)
                : self::factures($rows, $debut, $cols, $type, self::comptesFactures($client, $type, $comptes) + ['tiers' => self::tiersDefaut($client, $type)], $dateDefaut, $erreurs),
            'paie' => self::paie($rows, $debut, $cols, $dateDefaut, $erreurs),
            'caisse' => self::caisse($rows, $debut, $cols, $client, $journal, $dateDefaut, $erreurs),
            default => self::libre($rows, $debut, $cols, $dateDefaut, $erreurs),
        };
        if (! $erreurs && ! $E) $erreurs[] = 'Aucune ligne à importer sous l’en-tête du tableau.';
        // Comptes absents du plan comptable
        if (! $erreurs && ($m = Compta::comptesInexistants(collect($E)->pluck('lignes')->flatten(1)->filter(fn ($l) => $l['debit'] || $l['credit'])->pluck('compte')->all()))) {
            $erreurs[] = 'Comptes absents du plan comptable : '.implode(', ', $m).'. Ajoutez-les (onglet Plan comptable) puis importez de nouveau.';
        }
        if ($erreurs) throw new RuntimeException(implode("\n", array_slice($erreurs, 0, 15)).(count($erreurs) > 15 ? "\n… et ".(count($erreurs) - 15).' autre(s) erreur(s).' : ''));
        return $E;
    }

    /** Passe les écritures dans le journal ; source « imp:lot:n » (lot = un import). */
    public static function passer(int $client, string $journal, array $E, ?int $user): int
    {
        $lot = now()->format('YmdHis').Str::lower(Str::random(4));
        DB::transaction(function () use ($client, $journal, $E, $user, $lot) {
            foreach (array_values($E) as $i => $e) {
                Compta::passer($client, $e['date'], $journal, Str::limit($e['libelle'], 255, ''), $e['lignes'], 'imp:'.$lot.':'.($i + 1), $user,
                    ['reference' => $e['reference'] ? Str::limit($e['reference'], 60, '') : null]);
            }
        });
        return count($E);
    }

    // ---------- En-tête ----------

    private static function norm($v): string
    {
        $t = Str::lower(Str::ascii(is_scalar($v) ? (string) $v : ''));
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9%]+/', ' ', $t)));
    }

    /** Colonnes (clé => indice) et première ligne de données. */
    private static function entete(array $rows, string $type): array
    {
        $defs = self::COLONNES[$type];
        foreach (array_slice($rows, 0, 30, true) as $i => $row) {
            $c = [];
            foreach (array_values((array) $row) as $k => $v) {
                $t = self::norm($v);
                if ($t === '') continue;
                foreach ($defs as $cle => $motif) {
                    if (! isset($c[$cle]) && preg_match($motif, $t)) { $c[$cle] = $k; break; }
                }
            }
            $ok = collect(self::REQUISES[$type])->every(fn ($groupe) => collect($groupe)->contains(fn ($g) => isset($c[$g])));
            if ($ok) return [$c, $i + 1];
        }
        $attendu = ['achat' => 'Date, N° facture, Fournisseur, Compte, HT, TVA, FODEC, Timbre, TTC', 'vente' => 'Date, N° facture, Client, Compte, HT, TVA, FODEC, Timbre, TTC',
            'paie' => 'Nom, Salaire brut, CNSS salariale, IRPP, CSS, Net à payer (CNSS patronale, TFP, FOPROLOS facultatives)',
            'caisse' => 'Date, Libellé, Compte, Recette, Dépense', 'libre' => 'Date, N° pièce, Compte, Libellé, Débit, Crédit'][$type];
        throw new RuntimeException('En-tête du tableau non reconnu. Colonnes attendues pour un '.mb_strtolower(self::TYPES[$type]).' : '.$attendu.'. Téléchargez le modèle pour l’exemple.');
    }

    /**
     * Colonnes d'un modèle d'import : lettre de colonne, ou texte cherché dans la ligne d'en-tête (égal, sinon contenu).
     * Les données commencent sous la ligne d'en-tête (ligne 1 sans en-tête).
     */
    private static function enteteModele(array $rows, ModeleImport $m): array
    {
        $type = $m->type;
        $L = max(0, (int) $m->ligne_entete);
        $entete = $L > 0 ? array_map(fn ($v) => self::norm($v), array_values((array) ($rows[$L - 1] ?? []))) : [];
        $c = []; $erreurs = [];
        $trouver = function (string $cle, string $libelle, string $v) use ($m, $entete, $L, &$c, &$erreurs) {
            if (! $m->par_entete) {
                $i = ModeleImport::indiceLettre($v);
                if ($i === null) $erreurs[] = $libelle.' : « '.$v.' » n’est pas une lettre de colonne.';
                else $c[$cle] = $i;
                return;
            }
            $t = self::norm($v);
            $i = array_search($t, $entete, true);                                // en-tête identique, sinon le contenant
            if ($i === false) foreach ($entete as $k => $e) { if ($t !== '' && $e !== '' && str_contains($e, $t)) { $i = $k; break; } }
            if ($i === false) $erreurs[] = $libelle.' : colonne « '.$v.' » introuvable '.($L > 0 ? 'ligne '.$L.' du fichier' : '(le modèle n’a pas de ligne d’en-tête)').'.';
            else $c[$cle] = $i;
        };
        foreach ($m->colonnesDefinies() as $cle => $v) {
            if (isset(self::CHAMPS[$type][$cle])) $trouver($cle, self::CHAMPS[$type][$cle], $v);
        }
        // Colonnes ventilées : clés v0, v1…
        $vent = $m->ventilation();
        foreach ($vent as $i => $v) $trouver('v'.$i, $v['libelle'], $v['colonne']);
        foreach ($vent ? [['date']] : self::REQUISES[$type] as $g) {
            if (! collect($g)->contains(fn ($k) => isset($c[$k]))) {
                $erreurs[] = 'Colonne indispensable non définie : '.collect($g)->map(fn ($k) => self::CHAMPS[$type][$k])->implode(' ou ').'.';
            }
        }
        if ($erreurs) throw new RuntimeException('Modèle d’import « '.$m->nom.' » : '.implode(' ', $erreurs));
        return [$c, $L];
    }

    // ---------- Valeurs ----------

    private static function cel(array $row, array $cols, string $cle)
    {
        return isset($cols[$cle]) ? ($row[$cols[$cle]] ?? null) : null;
    }

    private static function texte(array $row, array $cols, string $cle): string
    {
        $v = self::cel($row, $cols, $cle);
        if ($v instanceof \DateTimeInterface) return $v->format('d/m/Y');
        if (is_float($v) && floor($v) == $v) $v = (int) $v;
        return trim(preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : ''));
    }

    private static function montant(array $row, array $cols, string $cle): float
    {
        return r3(LecteurReleve::montant(self::cel($row, $cols, $cle)) ?? 0.0);
    }

    private static function compte(array $row, array $cols, string $cle): string
    {
        return preg_replace('/[\s.\x{00A0}]/u', '', self::texte($row, $cols, $cle));
    }

    /** Ligne vide, ou ligne de total / sous-total : ignorée. */
    private static function ignorer(array $row): bool
    {
        $txt = collect($row)->filter(fn ($v) => is_string($v) && trim($v) !== '');
        if (collect($row)->every(fn ($v) => $v === null || (is_string($v) && trim($v) === ''))) return true;
        return $txt->contains(fn ($v) => preg_match('/^(sous[\s-]?)?(total|totaux)\b|^cumul|^report/i', Str::ascii(trim($v))));
    }

    private static function date(array $row, array $cols, ?string $defaut, int $n, array &$erreurs): ?string
    {
        $brut = self::cel($row, $cols, 'date');
        $d = LecteurReleve::date($brut);
        if (! $d && ($brut === null || $brut === '') && $defaut) return $defaut;
        if (! $d) $erreurs[] = 'Ligne '.$n.' : date absente ou invalide'.(is_scalar($brut) && (string) $brut !== '' ? ' (« '.$brut.' »)' : '').'.';
        return $d;
    }

    // ---------- Types ----------

    /** $C : comptes des colonnes HT, TVA, FODEC et timbre (comptesFactures) ; une colonne « Compte » remplie prime pour le HT. */
    private static function factures(array $rows, int $debut, array $cols, string $type, array $C, ?string $dateDefaut, array &$erreurs): array
    {
        $achat = $type === 'achat';
        $E = [];
        foreach (array_slice($rows, $debut, null, true) as $i => $row) {
            $row = array_values((array) $row); $n = $i + 1;
            if (self::ignorer($row)) continue;
            $ht = self::montant($row, $cols, 'ht'); $tva = self::montant($row, $cols, 'tva'); $fod = self::montant($row, $cols, 'fodec');
            $tim = self::montant($row, $cols, 'timbre'); $ttc = self::montant($row, $cols, 'ttc');
            if (! $ht && ! $ttc) continue;                                          // ligne sans montant
            if (! isset($cols['tva']) && isset($cols['taux']) && $ht) $tva = r3(($ht + $fod) * LecteurReleve::montant(self::cel($row, $cols, 'taux')) / 100);
            if (! $ht) $ht = r3($ttc - $tva - $fod - $tim);
            $calc = r3($ht + $fod + $tva + $tim);
            if ($ttc && abs($ttc - $calc) > 0.0015) { $erreurs[] = 'Ligne '.$n.' : TTC '.n3($ttc).' ≠ HT + FODEC + TVA + timbre ('.n3($calc).').'; continue; }
            $date = self::date($row, $cols, $dateDefaut, $n, $erreurs);
            $compte = self::compte($row, $cols, 'compte') ?: $C['ht'];
            if ($compte === '') { $erreurs[] = 'Ligne '.$n.' : compte de '.($achat ? 'charge' : 'produit').' absent (compte de la colonne HT ou colonne « Compte »).'; continue; }
            if (! ctype_digit($compte)) { $erreurs[] = 'Ligne '.$n.' : compte « '.$compte.' » invalide.'; continue; }
            $manque = collect(['tva' => $tva, 'fodec' => $fod, 'timbre' => $tim])->filter(fn ($m, $k) => $m && ! ctype_digit((string) $C[$k]))->keys();
            if ($manque->isNotEmpty()) {
                $erreurs[] = 'Ligne '.$n.' : indiquez le compte de la colonne '.$manque->map(fn ($k) => self::COMPTES_FACTURES[$k])->implode(', ').'.'; continue;
            }
            $tiers = self::compte($row, $cols, 'compte_tiers') ?: $C['tiers'];
            if (! ctype_digit($tiers)) { $erreurs[] = 'Ligne '.$n.' : compte de tiers « '.$tiers.' » invalide.'; continue; }
            if (! $date) continue;
            $ref = self::texte($row, $cols, 'reference'); $nom = self::texte($row, $cols, 'tiers');
            $lib = self::texte($row, $cols, 'libelle') ?: 'Facture '.($ref !== '' ? $ref.' ' : '').($nom !== '' ? '– '.$nom : '');
            $L = $achat ? [
                ['compte' => $compte, 'debit' => $ht, 'credit' => 0],
                ['compte' => $C['fodec'], 'debit' => $fod, 'credit' => 0],
                ['compte' => $C['tva'], 'debit' => $tva, 'credit' => 0],
                ['compte' => $C['timbre'], 'debit' => $tim, 'credit' => 0],
                ['compte' => $tiers, 'debit' => 0, 'credit' => $calc],
            ] : [
                ['compte' => $tiers, 'debit' => $calc, 'credit' => 0],
                ['compte' => $compte, 'debit' => 0, 'credit' => $ht],
                ['compte' => $C['fodec'], 'debit' => 0, 'credit' => $fod],
                ['compte' => $C['tva'], 'debit' => 0, 'credit' => $tva],
                ['compte' => $C['timbre'], 'debit' => 0, 'credit' => $tim],
            ];
            $E[] = ['date' => $date, 'libelle' => trim($lib), 'reference' => $ref ?: null, 'lignes' => self::sens($L), 'ligne' => $n];
        }
        return $E;
    }

    /**
     * Achats ou ventes selon les colonnes ventilées d'un modèle : chaque montant non nul passe à son compte, dans son sens ;
     * le compte du tiers reçoit le solde (TTC, diminué par exemple d'une retenue à la source portée dans l'autre sens).
     * Une colonne TTC, si elle est indiquée, doit égaler la somme des montants du sens habituel (débit à l'achat, crédit à la vente).
     */
    private static function facturesVentilees(array $rows, int $debut, array $cols, string $type, int $client, array $vent, ?string $dateDefaut, array &$erreurs): array
    {
        $achat = $type === 'achat';
        $p = $achat ? Saisie::achat($client) : Saisie::vente($client);
        $tiersDefaut = (string) ($p['compte_tiers'] ?: ($achat ? '401' : '411'));
        $habituel = $achat ? 'debit' : 'credit';
        $E = [];
        foreach (array_slice($rows, $debut, null, true) as $i => $row) {
            $row = array_values((array) $row); $n = $i + 1;
            if (self::ignorer($row)) continue;
            $m = []; foreach ($vent as $k => $v) $m[$k] = self::montant($row, $cols, 'v'.$k);
            if (! array_filter($m)) continue;                                      // ligne sans montant
            $date = self::date($row, $cols, $dateDefaut, $n, $erreurs);
            $tiers = self::compte($row, $cols, 'compte_tiers') ?: $tiersDefaut;
            if (! ctype_digit($tiers)) { $erreurs[] = 'Ligne '.$n.' : compte de tiers « '.$tiers.' » invalide.'; continue; }
            $L = []; $solde = 0.0; $brut = 0.0;
            foreach ($vent as $k => $v) {
                if (! $m[$k]) continue;
                $L[] = ['compte' => $v['compte'], 'debit' => $v['sens'] === 'debit' ? $m[$k] : 0, 'credit' => $v['sens'] === 'credit' ? $m[$k] : 0];
                $solde += $v['sens'] === 'debit' ? $m[$k] : -$m[$k];
                if ($v['sens'] === $habituel) $brut += $m[$k];
            }
            $solde = r3($solde);
            $ttc = self::montant($row, $cols, 'ttc');
            if (isset($cols['ttc']) && $ttc && abs($ttc - r3($brut)) > 0.0015) {
                $erreurs[] = 'Ligne '.$n.' : TTC '.n3($ttc).' ≠ somme des colonnes ('.n3(r3($brut)).').'; continue;
            }
            if (! $date) continue;
            $L[] = ['compte' => $tiers, 'debit' => $solde < 0 ? -$solde : 0, 'credit' => $solde > 0 ? $solde : 0];
            $ref = self::texte($row, $cols, 'reference'); $nom = self::texte($row, $cols, 'tiers');
            $lib = self::texte($row, $cols, 'libelle') ?: 'Facture '.($ref !== '' ? $ref.' ' : '').($nom !== '' ? '– '.$nom : '');
            $E[] = ['date' => $date, 'libelle' => trim($lib), 'reference' => $ref ?: null, 'lignes' => self::sens($L), 'ligne' => $n];
        }
        return $E;
    }

    /** Montant négatif (avoir) : passé dans l'autre sens. */
    private static function sens(array $L): array
    {
        return array_values(array_map(fn ($l) => $l['debit'] < 0 || $l['credit'] < 0 ? ['compte' => $l['compte'], 'debit' => r3(-$l['credit']), 'credit' => r3(-$l['debit'])] + $l : $l,
            array_filter($L, fn ($l) => (float) $l['debit'] || (float) $l['credit'])));
    }

    private static function paie(array $rows, int $debut, array $cols, ?string $dateDefaut, array &$erreurs): array
    {
        $t = array_fill_keys(['brut', 'cnssS', 'cnssP', 'ir', 'css', 'tfp', 'fop', 'acompte', 'retenues', 'net'], 0.0);
        $nb = 0; $date = null;
        foreach (array_slice($rows, $debut, null, true) as $i => $row) {
            $row = array_values((array) $row); $n = $i + 1;
            if (self::ignorer($row)) continue;
            if (! self::montant($row, $cols, 'brut') && ! self::montant($row, $cols, 'net')) continue;
            foreach ($t as $k => $_) $t[$k] += self::montant($row, $cols, $k);
            if (! $date && isset($cols['date'])) $date = LecteurReleve::date(self::cel($row, $cols, 'date'));
            $nb++;
        }
        $t = array_map('r3', $t);
        $date ??= $dateDefaut;
        if (! $date) { $erreurs[] = 'Indiquez la date de l’écriture de paie (fin du mois) : le tableau n’a pas de colonne Date.'; return []; }
        if (! $nb) return [];
        $retenu = r3($t['net'] + $t['acompte'] + $t['cnssS'] + $t['ir'] + $t['css'] + $t['retenues']);
        if (abs($retenu - $t['brut']) > 0.0015) {
            $erreurs[] = 'État de paie déséquilibré : brut '.n3($t['brut']).' ≠ net + acomptes + CNSS salariale + IRPP + CSS + retenues ('.n3($retenu).'), écart '.n3(abs($retenu - $t['brut'])).'.';
            return [];
        }
        $L = PaieCalc::lignes(['brut' => $t['brut'], 'cnssP' => $t['cnssP'], 'tfp' => $t['tfp'], 'fop' => $t['fop'], 'net' => $t['net'], 'acompte' => $t['acompte'],
            'cnssS' => $t['cnssS'], 'ras' => r3($t['ir'] + $t['css']), 'retenues' => $t['retenues']]);
        return [['date' => $date, 'libelle' => 'Paie '.mois_fr(substr($date, 0, 7)).' ('.$nb.' salarié'.($nb > 1 ? 's' : '').') — import Excel', 'reference' => null, 'lignes' => $L, 'ligne' => $debut + 1]];
    }

    private static function caisse(array $rows, int $debut, array $cols, int $client, string $journal, ?string $dateDefaut, array &$erreurs): array
    {
        $caisse = (string) (Ecriture::comptesJournaux($client)[$journal] ?? '') ?: '541';
        $E = [];
        foreach (array_slice($rows, $debut, null, true) as $i => $row) {
            $row = array_values((array) $row); $n = $i + 1;
            if (self::ignorer($row)) continue;
            $rec = self::montant($row, $cols, 'recette'); $dep = self::montant($row, $cols, 'depense');
            if (! $rec && ! $dep && isset($cols['montant'])) { $m = self::montant($row, $cols, 'montant'); [$rec, $dep] = [max($m, 0), max(-$m, 0)]; }
            $m = r3($rec - $dep);
            if (! $m) continue;
            $date = self::date($row, $cols, $dateDefaut, $n, $erreurs);
            $cp = self::compte($row, $cols, 'compte');
            if ($cp === '' || ! ctype_digit($cp)) { $erreurs[] = 'Ligne '.$n.' : compte de contrepartie absent ou invalide.'; continue; }
            if (! $date) continue;
            $lib = self::texte($row, $cols, 'libelle') ?: ($m > 0 ? 'Recette de caisse' : 'Dépense de caisse');
            $E[] = ['date' => $date, 'libelle' => $lib, 'reference' => self::texte($row, $cols, 'reference') ?: null, 'ligne' => $n, 'lignes' => $m > 0
                ? [['compte' => $caisse, 'debit' => $m, 'credit' => 0], ['compte' => $cp, 'debit' => 0, 'credit' => $m]]
                : [['compte' => $cp, 'debit' => -$m, 'credit' => 0], ['compte' => $caisse, 'debit' => 0, 'credit' => -$m]]];
        }
        return $E;
    }

    /** Une écriture par n° de pièce ; sans colonne de pièce, une écriture se ferme dès que ses lignes s'équilibrent. */
    private static function libre(array $rows, int $debut, array $cols, ?string $dateDefaut, array &$erreurs): array
    {
        $E = []; $cur = null; $cle = null;
        $fermer = function () use (&$cur, &$E, &$erreurs) {
            if (! $cur) return;
            $D = r3(array_sum(array_column($cur['lignes'], 'debit'))); $C = r3(array_sum(array_column($cur['lignes'], 'credit')));
            if (abs($D - $C) > 0.0005) $erreurs[] = 'Pièce commençant ligne '.$cur['ligne'].' déséquilibrée : débit '.n3($D).' ≠ crédit '.n3($C).'.';
            elseif (count($cur['lignes']) < 2) $erreurs[] = 'Pièce ligne '.$cur['ligne'].' : une seule ligne.';
            else $E[] = $cur;
            $cur = null;
        };
        $dernierLib = '';
        foreach (array_slice($rows, $debut, null, true) as $i => $row) {
            $row = array_values((array) $row); $n = $i + 1;
            if (self::ignorer($row)) continue;
            $d = self::montant($row, $cols, 'debit'); $c = self::montant($row, $cols, 'credit');
            $cp = self::compte($row, $cols, 'compte');
            if (! $d && ! $c) continue;                                          // ligne sans montant : ignorée (jamais d'écriture vide)
            if ($cp === '' || ! ctype_digit($cp)) { $erreurs[] = 'Ligne '.$n.' : compte absent ou invalide.'; continue; }
            if ($d < 0 || $c < 0) [$d, $c] = [max($d, 0) + max(-$c, 0), max($c, 0) + max(-$d, 0)];
            $piece = self::texte($row, $cols, 'piece');
            $dateBrute = self::cel($row, $cols, 'date');
            $date = ($dateBrute === null || $dateBrute === '') && $cur ? $cur['date'] : self::date($row, $cols, $dateDefaut, $n, $erreurs);
            if (! $date) continue;
            $nouvelle = isset($cols['piece']) ? ($piece !== '' && $piece !== $cle) || ! $cur : ! $cur;
            if (isset($cols['piece']) && $piece === '' && $cur) $nouvelle = false;
            if ($nouvelle) {
                $fermer();
                $cle = $piece;
                $lib = self::texte($row, $cols, 'libelle') ?: $dernierLib ?: 'Écriture importée';
                $cur = ['date' => $date, 'libelle' => $lib, 'reference' => self::texte($row, $cols, 'reference') ?: ($piece !== '' ? $piece : null), 'lignes' => [], 'ligne' => $n];
            }
            $lib = self::texte($row, $cols, 'libelle');
            if ($lib !== '') $dernierLib = $lib;
            $cur['lignes'][] = ['compte' => $cp, 'debit' => $d, 'credit' => $c, 'libelle' => $lib !== '' ? Str::limit($lib, 255, '') : null,
                'reference' => self::texte($row, $cols, 'reference') ?: null];
            // Sans n° de pièce : l'écriture se ferme quand elle s'équilibre
            if (! isset($cols['piece']) && count($cur['lignes']) >= 2) {
                $s = r3(array_sum(array_column($cur['lignes'], 'debit')) - array_sum(array_column($cur['lignes'], 'credit')));
                if (abs($s) < 0.0005) $fermer();
            }
        }
        $fermer();
        return $E;
    }

    // ---------- Modèles ----------

    /** Fichier modèle (CSV ouvert par Excel) de chaque type. */
    public static function modele(string $type): string
    {
        $L = match ($type) {
            'achat' => [['Date', 'N° facture', 'Fournisseur', 'Compte fournisseur', 'Compte', 'HT', 'FODEC', 'TVA', 'Timbre', 'TTC'],
                ['05/01/2026', 'F2026-001', 'STEG', '401001', '6061', '1000,000', '0,000', '190,000', '1,000', '1191,000']],
            'vente' => [['Date', 'N° facture', 'Client', 'Compte client', 'Compte', 'HT', 'FODEC', 'TVA', 'Timbre', 'TTC'],
                ['10/01/2026', 'FV-0001', 'Société Alpha', '411001', '705', '2000,000', '0,000', '380,000', '1,000', '2381,000']],
            'paie' => [['Matricule', 'Nom', 'Salaire brut', 'CNSS salariale', 'IRPP', 'CSS', 'Acompte', 'Autres retenues', 'Net à payer', 'CNSS patronale', 'TFP', 'FOPROLOS'],
                ['001', 'Ben Ali Mohamed', '1500,000', '138,450', '120,000', '13,615', '0', '0', '1227,935', '248,850', '30,000', '15,000']],
            'caisse' => [['Date', 'N° pièce', 'Libellé', 'Compte', 'Recette', 'Dépense'],
                ['03/01/2026', 'BC01', 'Retrait banque pour caisse', '58', '500,000', ''], ['04/01/2026', 'BC02', 'Achat fournitures', '6064', '', '45,500']],
            default => [['Date', 'N° pièce', 'Compte', 'Libellé', 'Débit', 'Crédit'],
                ['31/12/2026', '1', '6811', 'Dotations aux amortissements', '1200,000', ''], ['31/12/2026', '1', '2815', 'Dotations aux amortissements', '', '1200,000']],
        };
        return "\xEF\xBB\xBF".implode("\r\n", array_map(fn ($r) => implode(';', $r), $L))."\r\n";
    }
}
