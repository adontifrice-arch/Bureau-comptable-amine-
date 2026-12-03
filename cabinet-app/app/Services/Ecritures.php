<?php

namespace App\Services;

use App\Models\Ecriture;
use App\Models\FactureRecue;
use App\Models\FactureVente;
use App\Models\Immobilisation;
use App\Models\Paie;
use App\Models\ReleveLigne;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Modification, suppression et restauration des écritures comptables.
 * - Droit : chef comptable, ou collaborateur autorisé par lui (users.droit_ecritures).
 * - Supprimer place l'écriture dans « Pièces supprimées » et remet sa pièce d'origine en attente (facture à valider, paie transmise,
 *   ligne de relevé à comptabiliser, acquisition à comptabiliser) ; restaurer fait l'inverse, sauf si la pièce a été comptabilisée entre-temps.
 */
class Ecritures
{
    public static function autorise(?User $u): bool
    {
        return $u !== null && ($u->estChef() || (bool) $u->droit_ecritures);
    }

    /** Sources d'écritures liées à une pièce de l'application (modifiables seulement par la pièce elle-même). */
    public const SOURCES_PIECES = ['fr', 'fv', 'paie', 'rb', 'pret', 'immo', 'amo'];

    /** [type, id] de la pièce d'origine (« fr:12 » → ['fr', '12']). */
    private static function source(Ecriture $e): array
    {
        return array_pad(explode(':', (string) $e->source, 2), 2, null);
    }

    public static function supprimer(Ecriture $e, User $u, ?string $motif = null): void
    {
        \App\Support\Exercice::exiger($e->client_id, $e->date);                  // pièce de l'exercice en cours seulement
        DB::transaction(function () use ($e, $u, $motif) {
            [$type, $id] = self::source($e);
            match ($type) {
                'fr' => FactureRecue::whereKey($id)->update(['statut' => 'prop', 'valide_par' => null]),
                'fv' => FactureVente::whereKey($id)->update(['statut' => 'prop', 'valide_par' => null]),
                'paie' => Paie::whereKey($id)->update(['statut' => 'transmise']),
                'rb' => ReleveLigne::whereKey($id)->update(['statut' => 'att', 'ecriture_id' => null]),
                'immo' => Immobilisation::whereKey($id)->update(['acquisition_ecriture_id' => null]),
                default => null,                        // amo : les dotations liées ne comptent plus tant que l'écriture est supprimée
            };
            $e->forceFill(['supprime_par' => $u->id, 'motif_suppression' => $motif ? mb_substr(trim($motif), 0, 255) : null])->save();
            $e->delete();
        });
    }

    public static function restaurer(Ecriture $e): void
    {
        if (! $e->trashed()) return;
        \App\Support\Exercice::exiger($e->client_id, $e->date);
        [$type, $id] = self::source($e);
        if ($e->source && Ecriture::where('client_id', $e->client_id)->where('source', $e->source)->exists()) {
            throw new RuntimeException('La pièce d’origine a été comptabilisée à nouveau depuis la suppression : restaurer cette écriture la compterait deux fois.');
        }
        DB::transaction(function () use ($e, $type, $id) {
            $e->restore();
            $e->forceFill(['supprime_par' => null, 'motif_suppression' => null])->save();
            match ($type) {
                'fr' => FactureRecue::whereKey($id)->update(['statut' => 'val', 'valide_par' => $e->valide_par]),
                'fv' => FactureVente::whereKey($id)->update(['statut' => 'val', 'valide_par' => $e->valide_par]),
                'paie' => Paie::whereKey($id)->update(['statut' => 'val']),
                'rb' => ReleveLigne::whereKey($id)->update(['statut' => 'cpt', 'ecriture_id' => $e->id]),
                'immo' => Immobilisation::whereKey($id)->update(['acquisition_ecriture_id' => $e->id]),
                default => null,
            };
        });
    }

    /** Modification : date, journal, libellé et lignes (au moins deux, équilibrées). */
    public static function modifier(Ecriture $e, array $d): void
    {
        $lignes = collect($d['lignes'])->filter(fn ($l) => trim((string) ($l['compte'] ?? '')) !== '' && ((float) ($l['debit'] ?? 0) || (float) ($l['credit'] ?? 0)))
            ->map(fn ($l) => ['compte' => Saisie::normaliser($l['compte'], Saisie::longueur($e->client_id)), 'debit' => r3($l['debit'] ?? 0), 'credit' => r3($l['credit'] ?? 0)]
                // Libellé et référence de ligne (saisie par pièce) : conservés tels quels lorsqu'ils ne sont pas transmis.
                + array_intersect_key($l, array_flip(['libelle', 'reference'])))->values();
        if ($lignes->count() < 2) throw new RuntimeException('Saisissez au moins deux lignes.');
        // Pièce comptabilisée depuis une facture, une paie, un relevé… : la modifier la désynchroniserait de sa pièce (et des déclarations)
        [$type] = self::source($e);
        if (in_array($type, self::SOURCES_PIECES, true)) {
            throw new RuntimeException('Cette écriture vient d’une pièce (facture, paie, relevé, prêt, immobilisation) : supprimez-la, corrigez la pièce puis validez-la de nouveau.');
        }
        \App\Support\Exercice::exiger($e->client_id, $e->date);                  // ni sortir une pièce d'un autre exercice…
        \App\Support\Exercice::exiger($e->client_id, $d['date']);                // … ni l'y faire entrer
        // Comptes contrôlés tels que saisis (avant complément par des zéros)
        Compta::exigerComptes(collect($d['lignes'])->all());
        if (abs($lignes->sum('debit') - $lignes->sum('credit')) > 0.0005) {
            throw new RuntimeException('Écriture déséquilibrée : débit '.tnd($lignes->sum('debit')).' ≠ crédit '.tnd($lignes->sum('credit')).'.');
        }
        DB::transaction(function () use ($e, $d, $lignes) {
            // Une pièce changée de journal prend le numéro suivant de son nouveau journal.
            $e->update(['date' => $d['date'], 'journal' => $d['journal'], 'libelle' => $d['libelle']]
                + ($d['journal'] !== $e->journal ? ['numero' => Ecriture::prochainNumero($e->client_id, $d['journal'])] : [])
                + (array_key_exists('reference', $d) ? ['reference' => $d['reference']] : []));
            // Une ligne inchangée (même compte, mêmes montants) garde sa lettre et son pointage bancaire ; une ligne modifiée les perd
            // (son lettrage apparaît alors parmi les lettrages invalides, et elle redevient à pointer).
            $anciennes = $e->lignes()->where(fn ($q) => $q->whereNotNull('lettre')->orWhereNotNull('pointe_le'))->get()
                ->map(fn ($l) => ['cle' => $l->compte.'|'.r3($l->debit).'|'.r3($l->credit), 'lettre' => $l->lettre, 'lettre_le' => $l->lettre_le, 'pointe_le' => $l->pointe_le])->all();
            $e->lignes()->delete();
            foreach ($lignes as $l) {
                $i = collect($anciennes)->search(fn ($x) => $x['cle'] === $l['compte'].'|'.r3($l['debit']).'|'.r3($l['credit']));
                if ($i !== false) { $l += array_intersect_key($anciennes[$i], array_flip(['lettre', 'lettre_le', 'pointe_le'])); unset($anciennes[$i]); }
                $e->lignes()->create($l);
            }
        });
    }
}
