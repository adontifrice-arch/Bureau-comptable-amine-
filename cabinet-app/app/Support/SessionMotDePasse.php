<?php

namespace App\Support;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Sessions liées au mot de passe : la session retient une empreinte du mot de passe (haché) du compte connecté ;
 * après un changement de mot de passe, les autres sessions (autre appareil, session volée) ne correspondent plus
 * et sont déconnectées à leur requête suivante. La session qui change le mot de passe est remise à jour (marquer).
 */
class SessionMotDePasse
{
    private static function cle(string $guard): string
    {
        return 'empreinte_mdp_'.$guard;
    }

    /** Empreinte liée au compte (identifiant) et à son mot de passe haché. */
    private static function empreinte(Authenticatable $u): string
    {
        return $u->getAuthIdentifier().':'.hash_hmac('sha256', (string) $u->getAuthPassword(), (string) config('app.key'));
    }

    /** Retient le mot de passe actuel du compte dans la session courante. */
    public static function marquer(string $guard, Authenticatable $u): void
    {
        if (app()->bound('session')) session()->put(self::cle($guard), self::empreinte($u));
    }

    /** Faux si le mot de passe a changé depuis l'ouverture de la session (première requête : la session est marquée). */
    public static function valide(string $guard, Authenticatable $u): bool
    {
        if (! app()->bound('session')) return true;
        $e = session(self::cle($guard));
        // Session sans empreinte, ou ouverte pour un autre compte (nouvelle connexion) : elle est marquée pour ce compte
        if ($e === null || ! str_starts_with((string) $e, $u->getAuthIdentifier().':')) { self::marquer($guard, $u); return true; }
        return hash_equals((string) $e, self::empreinte($u));
    }
}
