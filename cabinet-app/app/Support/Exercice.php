<?php

namespace App\Support;

use App\Exceptions\HorsExercice;
use Carbon\CarbonInterface;

/**
 * Exercice en cours de la comptabilité d'un dossier : l'année choisie en haut de l'écran Comptabilité (mémorisée en session,
 * par dossier ; à défaut l'année en cours). Dans l'exercice N, seules les écritures datées de N sont saisies, importées,
 * modifiées ou validées : le contrôle est actif pendant les requêtes de saisie de la comptabilité (middleware « exercice »),
 * pas pour les traitements automatiques, la reprise de la balance N-1 ni la restauration d'une sauvegarde.
 */
class Exercice
{
    /** Contrôle actif pendant la requête en cours. */
    public static bool $actif = false;

    public static function courant(int $client): int
    {
        return (int) (session('exercice.'.$client) ?: now()->year);
    }

    public static function choisir(int $client, int $annee): void
    {
        if ($annee >= 1900 && $annee <= 2200) session(['exercice.'.$client => $annee]);
    }

    /** Bornes des champs de date : min="…" max="…". */
    public static function bornes(int $client): string
    {
        $a = self::courant($client);
        return 'min="'.$a.'-01-01" max="'.$a.'-12-31" title="Exercice '.$a.' : date du 01/01/'.$a.' au 31/12/'.$a.'"';
    }

    /** Date proposée à la saisie : aujourd'hui dans l'exercice en cours, sinon sa dernière journée. */
    public static function dateParDefaut(int $client): string
    {
        $a = self::courant($client);
        return now()->year === $a ? now()->format('Y-m-d') : $a.'-12-31';
    }

    /** Année d'une date (« 2026-03-31 », « 31/03/2026 » ou date Carbon). */
    public static function annee(string|CarbonInterface|null $date): ?int
    {
        if ($date instanceof CarbonInterface) return $date->year;
        $date = trim((string) $date);
        if (preg_match('/^(\d{4})-\d{1,2}-\d{1,2}/', $date, $m)) return (int) $m[1];
        if (preg_match('#^\d{1,2}/\d{1,2}/(\d{4})#', $date, $m)) return (int) $m[1];
        return null;
    }

    public static function contient(int $client, string|CarbonInterface|null $date): bool
    {
        $a = self::annee($date);
        return $a === null || $a === self::courant($client);
    }

    /** Refuse une écriture hors de l'exercice en cours (si le contrôle est actif). */
    public static function exiger(int $client, string|CarbonInterface|null $date): void
    {
        if (self::$actif && ! self::contient($client, $date)) throw new HorsExercice(self::courant($client), self::annee($date));
    }

    public static function message(int $exercice, ?int $annee = null): string
    {
        return 'Exercice '.$exercice.' : seules les écritures datées de '.$exercice.' peuvent être saisies'
            .($annee ? ' (date en '.$annee.'). Pour l’exercice '.$annee.', choisissez l’année '.$annee.' en haut de l’écran Comptabilité.' : '.');
    }
}
