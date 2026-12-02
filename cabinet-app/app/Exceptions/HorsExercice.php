<?php

namespace App\Exceptions;

use App\Support\Exercice;
use RuntimeException;

/** Écriture refusée : sa date n'est pas dans l'exercice en cours de la comptabilité (Support\Exercice). */
class HorsExercice extends RuntimeException
{
    public function __construct(public readonly int $exercice, public readonly ?int $annee = null)
    {
        parent::__construct(Exercice::message($exercice, $annee));
    }

    /** Retour au formulaire avec le message (JSON 422 pour un appel en arrière-plan). */
    public function render($request)
    {
        if ($request->expectsJson()) return response()->json(['message' => $this->getMessage(), 'errors' => ['date' => [$this->getMessage()]]], 422);
        return back()->withInput()->withErrors(['date' => $this->getMessage()]);
    }
}
