<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\CabinetCourant;

/**
 * Déclarations → Paramètres : bases de calcul des impôts et taxes, modifiables par le cabinet.
 * - taux par défaut des rubriques de la déclaration mensuelle (retenues à la source, TFP, FOPROLOS, TVA, autres taxes, timbre, TCL) ;
 * - impôt sur les sociétés : taux par défaut, minimum d'impôt, contribution conjoncturelle, contribution sociale de solidarité ;
 * - impôt sur le revenu : barème, minimum d'impôt, déductions pour charges de famille, seuil de la CSS ;
 * - acompte provisionnel et taxe au profit du fonds d'encouragement des salariés ;
 * - comptes repris dans la déclaration annuelle (retenues à la source, cotisations sociales, acomptes, excédent), par défaut et par dossier.
 * Valeurs par défaut = législation en vigueur ; seules les valeurs modifiées sont enregistrées (Setting « declarations »).
 */
class ParametresFiscaux
{
    /** Paramètres de l'IS, de l'IR et communs : clé => [libellé, valeur par défaut, unité]. */
    public const IS = [
        'taux' => ['Taux de l’IS par défaut', 15, '%'],
        'min_taux' => ['Minimum d’impôt : taux sur le chiffre d’affaires local TTC', 0.2, '%'],
        'min_taux_reduit' => ['Minimum d’impôt : taux réduit (IS à 10 %, produits homologués)', 0.1, '%'],
        'min_plancher' => ['Minimum d’impôt : montant minimal', 500, 'D'],
        'min_plancher_reduit' => ['Minimum d’impôt : montant minimal réduit', 300, 'D'],
        'cc_taux' => ['Contribution conjoncturelle : taux', 4, '%'],
        'cc_min' => ['Contribution conjoncturelle : minimum', 10000, 'D'],
        'css_taux' => ['CSS : taux (IS à 15 % et 20 %)', 3, '%'],
        'css_min' => ['CSS : minimum (IS à 15 % et 20 %)', 400, 'D'],
        'css_taux_35' => ['CSS : taux (IS à 35 % et 40 %)', 4, '%'],
        'css_min_35' => ['CSS : minimum (IS à 35 % et 40 %)', 500, 'D'],
        'css_taux_10' => ['CSS : taux (IS à 10 %)', 3, '%'],
        'css_min_10' => ['CSS : minimum (IS à 10 %)', 200, 'D'],
        'css_exo' => ['CSS : montant des entreprises exonérées ou sans bénéfice', 400, 'D'],
    ];

    public const IR = [
        'min_taux' => ['Minimum d’impôt BIC / BNC : taux sur le chiffre d’affaires TTC', 0.2, '%'],
        'min_plancher' => ['Minimum d’impôt : montant minimal', 300, 'D'],
        'min_taux_reduit' => ['Minimum d’impôt : taux réduit', 0.1, '%'],
        'min_plancher_reduit' => ['Minimum d’impôt : montant minimal réduit', 200, 'D'],
        'chef' => ['Déduction du chef de famille', 300, 'D'],
        'enf1' => ['Déduction par enfant à charge', 100, 'D'],
        'enf2' => ['Déduction par enfant étudiant sans bourse (moins de 25 ans)', 1000, 'D'],
        'enf3' => ['Déduction par enfant handicapé', 2000, 'D'],
        'parents_taux' => ['Parents à charge : taux du revenu net', 5, '%'],
        'parents_max' => ['Parents à charge : plafond par parent', 450, 'D'],
        'css_seuil' => ['CSS : revenu net en dessous duquel salariés et retraités sont exonérés', 5000, 'D'],
    ];

    public const COMMUNS = [
        'acompte' => ['Acompte provisionnel : part de l’impôt de l’année précédente', 30, '%'],
        'fonds' => ['Taxe au profit du fonds d’encouragement des salariés', 7, '%'],
    ];

    /** Comptes repris par « Pré-remplir » de la déclaration annuelle : clé => [libellé, compte par défaut]. */
    public const COMPTES = [
        'rs' => ['Retenues à la source subies', '434100'],
        'coti' => ['Cotisations sociales des non-salariés (déclaration IR)', '647500'],
        'acp' => ['Acomptes provisionnels payés', '434200'],
        'exc' => ['Excédent d’impôt de la déclaration de l’année précédente', '434500'],
    ];

    private static array $cache = [];

    public static function oublier(): void
    {
        self::$cache = [];
    }

    /** Paramètres enregistrés du cabinet (valeurs modifiées seulement). */
    private static function enregistres(): array
    {
        return self::$cache[CabinetCourant::id() ?? 0] ??= (array) Setting::get('declarations', []);
    }

    /** Valeur d'un paramètre : groupe is | ir | communs. */
    public static function valeur(string $groupe, string $cle): float
    {
        $def = ['is' => self::IS, 'ir' => self::IR, 'communs' => self::COMMUNS][$groupe][$cle];
        $v = self::enregistres()[$groupe][$cle] ?? null;
        return $v === null || $v === '' ? (float) $def[1] : (float) $v;
    }

    /** Taux par défaut d'une rubrique de la déclaration mensuelle, modifiés par le cabinet (code => taux). */
    public static function tauxMensuels(): array
    {
        return array_map('floatval', array_filter((array) (self::enregistres()['taux'] ?? []), fn ($v) => $v !== null && $v !== ''));
    }

    /** Barème de l'IR : [[plafond de la tranche (INF pour la dernière), taux %]…]. */
    public static function bareme(): array
    {
        $b = self::enregistres()['bareme'] ?? null;
        if (! $b) return DeclarationAnnuelle::BAREME;
        return array_map(fn ($t) => [$t[0] === null || $t[0] === '' ? INF : (float) $t[0], (float) $t[1]], $b);
    }

    /** Comptes repris dans la déclaration annuelle : ceux du dossier, sinon ceux du cabinet, sinon les comptes par défaut. */
    public static function comptes(?int $client = null): array
    {
        $cab = (array) (self::enregistres()['comptes'] ?? []);
        $dos = $client ? (array) Setting::get('declarations.comptes.'.$client, []) : [];
        $out = [];
        foreach (self::COMPTES as $k => [, $def]) $out[$k] = (string) (($dos[$k] ?? '') ?: (($cab[$k] ?? '') ?: $def));
        return $out;
    }

    public static function comptesDossier(int $client): array
    {
        return array_filter((array) Setting::get('declarations.comptes.'.$client, []), fn ($v) => (string) $v !== '');
    }

    /**
     * Rubriques de la déclaration mensuelle reprises directement de la paie clôturée (salaire imposable, salaire brut) :
     * retenue à la source sur salaires (régime commun et étrangers), CSS, TFP et FOPROLOS. Elles n'ont pas de compte à paramétrer.
     */
    public const PAIE_MENSUELLE = ['rs1', 'rs2', 'rs3', 'tfp1', 'tfp2', 'fop'];

    /** Rubriques non reprises d'un compte : crédit de TVA du mois précédent (déclaration précédente), restitution. */
    private const HORS_COMPTES_MENSUELS = ['tva_prec', 'tva_restit'];

    /** Rubriques de la déclaration mensuelle pouvant être reprises d'un compte : section => [code => libellé]. */
    public static function rubriquesComptables(): array
    {
        $out = [];
        foreach (DeclarationMensuelle::LIGNES as $s => $L) foreach ($L as $k => $def) {
            if (in_array($k, self::PAIE_MENSUELLE, true) || in_array($k, self::HORS_COMPTES_MENSUELS, true)) continue;
            $out[$s][$k] = $def[0];
        }
        return $out;
    }

    /** Comptes du cabinet pour la déclaration mensuelle (rubrique => compte). */
    public static function comptesMensuelsCabinet(): array
    {
        return array_filter((array) (self::enregistres()['comptes_men'] ?? []), fn ($v) => (string) $v !== '');
    }

    public static function comptesMensuelsDossier(int $client): array
    {
        return array_filter((array) Setting::get('declarations.comptes_men.'.$client, []), fn ($v) => (string) $v !== '');
    }

    /** Comptes repris dans la déclaration mensuelle : celui du dossier, sinon celui du cabinet ; rubrique sans compte absente. */
    public static function comptesMensuels(?int $client = null): array
    {
        return array_merge(self::comptesMensuelsCabinet(), $client ? self::comptesMensuelsDossier($client) : []);
    }

    public static function enregistrerComptesMensuelsDossier(int $client, array $comptes): void
    {
        Setting::put('declarations.comptes_men.'.$client, array_filter($comptes, fn ($v) => (string) $v !== ''));
    }

    public static function enregistrer(array $p): void
    {
        Setting::put('declarations', $p);
        self::oublier();
    }

    public static function enregistrerComptesDossier(int $client, array $comptes): void
    {
        Setting::put('declarations.comptes.'.$client, array_filter($comptes, fn ($v) => (string) $v !== ''));
    }

    /** Tous les paramètres enregistrés (pour l'écran). */
    public static function tout(): array
    {
        return self::enregistres();
    }
}
