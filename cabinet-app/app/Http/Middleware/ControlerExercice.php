<?php

namespace App\Http\Middleware;

use App\Exceptions\HorsExercice;
use App\Support\Exercice;
use Closure;
use Illuminate\Http\Request;

/**
 * Saisie de la comptabilité : la date saisie (champ « date ») et toute écriture passée ou modifiée pendant la requête
 * doivent appartenir à l'exercice en cours du dossier.
 */
class ControlerExercice
{
    public function handle(Request $r, Closure $next)
    {
        $client = (int) ($r->input('client') ?: session('dossier'));
        if ($client && $r->filled('date') && ! Exercice::contient($client, (string) $r->input('date'))) {
            return (new HorsExercice(Exercice::courant($client), Exercice::annee((string) $r->input('date'))))->render($r);
        }
        Exercice::$actif = (bool) $client;
        try {
            return $next($r);
        } finally {
            Exercice::$actif = false;
        }
    }
}
