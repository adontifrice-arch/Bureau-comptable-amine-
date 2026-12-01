<?php

namespace App\Models;

use App\Models\Concerns\AppartientAuCabinet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Écriture comptable. Supprimée, elle reste dans « Pièces supprimées » (restaurable) et n'entre plus dans les états. */
class Ecriture extends Model
{
    use AppartientAuCabinet, SoftDeletes;

    public const JOURNAUX = ['OD' => 'Opérations diverses', 'VTE' => 'Ventes', 'ACH' => 'Achats', 'BQ' => 'Banque', 'CAI' => 'Caisse', 'PAI' => 'Paie', 'AMO' => 'Amortissements', 'AN' => 'À-nouveaux'];

    /** Journaux passés par l'application seulement (paie, amortissements) : pas proposés à la saisie manuelle. */
    public const AUTOMATIQUES = ['PAI', 'AMO'];

    /** Journaux du dossier : journaux standard, puis ceux ajoutés au dossier (code => libellé). */
    public static function journaux(?int $client): array
    {
        $j = array_replace(self::JOURNAUX, array_intersect_key(self::libellesStandard($client), self::JOURNAUX));
        foreach (self::journauxAjoutes($client) as $x) $j[$x['code']] ??= $x['libelle'];
        return $j;
    }

    /** Libellés des journaux standard modifiés pour le dossier (code => libellé). */
    public static function libellesStandard(?int $client): array
    {
        return $client ? array_filter((array) Setting::get('journaux_libelles.'.$client, []), fn ($l) => trim((string) $l) !== '') : [];
    }

    public static function enregistrerLibellesStandard(int $client, array $libelles): void
    {
        Setting::put('journaux_libelles.'.$client, array_filter(array_intersect_key($libelles, self::JOURNAUX), fn ($l, $k) => trim((string) $l) !== '' && $l !== self::JOURNAUX[$k], ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Change le code d'un journal ajouté au dossier : écritures (supprimées comprises), relevés, modèles de factures
     * et écritures proposées passent au nouveau code ; la numérotation des pièces continue.
     */
    public static function renommerJournal(int $client, string $ancien, string $nouveau): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($client, $ancien, $nouveau) {
            static::withTrashed()->where('client_id', $client)->where('journal', $ancien)->update(['journal' => $nouveau]);
            foreach (['releves', 'modeles_factures', 'ecritures_proposees'] as $table) {
                if (\Illuminate\Support\Facades\Schema::hasColumn($table, 'journal') && \Illuminate\Support\Facades\Schema::hasColumn($table, 'client_id')) {
                    \Illuminate\Support\Facades\DB::table($table)->where('client_id', $client)->where('journal', $ancien)->update(['journal' => $nouveau]);
                }
            }
        });
    }

    /** Journaux ajoutés au dossier : [['code' => 'BQ2', 'libelle' => 'Banque BIAT'], …]. */
    public static function journauxAjoutes(?int $client): array
    {
        return $client ? array_values((array) Setting::get('journaux.'.$client, [])) : [];
    }

    public static function enregistrerJournaux(int $client, array $journaux): void
    {
        Setting::put('journaux.'.$client, array_values($journaux));
    }

    /** Compte associé à chaque journal du dossier (code => compte), ex. BQ => 532, CAI => 541 : proposé à la saisie des écritures du journal. */
    public static function comptesJournaux(?int $client): array
    {
        return $client ? array_filter((array) Setting::get('journaux_comptes.'.$client, []), fn ($c) => (string) $c !== '') : [];
    }

    public static function enregistrerComptesJournaux(int $client, array $comptes): void
    {
        Setting::put('journaux_comptes.'.$client, array_filter(array_map(fn ($c) => trim((string) $c), $comptes), fn ($c) => $c !== ''));
    }

    /**
     * Journaux de banque du dossier (code => libellé) : BQ, les journaux dont le code commence par BQ
     * et ceux associés à un compte de banque (53…).
     */
    public static function journauxBanque(?int $client): array
    {
        $comptes = self::comptesJournaux($client);
        return array_filter(self::journaux($client), fn ($l, $k) => str_starts_with((string) $k, 'BQ') || str_starts_with((string) ($comptes[$k] ?? ''), '53'), ARRAY_FILTER_USE_BOTH);
    }

    /** Compte de banque d'un journal de banque : son compte associé, sinon le compte de banque du paramétrage (532). */
    public static function compteBanque(int $client, string $journal): string
    {
        return (string) (self::comptesJournaux($client)[$journal] ?? '') ?: ((string) (\App\Services\Saisie::banque($client)['compte'] ?? '') ?: '532');
    }

    /** Journaux proposés à la saisie d'une écriture manuelle. */
    public static function journauxSaisie(?int $client): array
    {
        return array_diff_key(self::journaux($client), array_flip(self::AUTOMATIQUES));
    }

    /** Numéro de la prochaine pièce du journal dans le dossier (00000001, 00000002…), pièces supprimées comprises. */
    public static function prochainNumero(int $client, string $journal): string
    {
        $max = static::withoutGlobalScopes()->where('client_id', $client)->where('journal', $journal)->max('numero');
        return str_pad((string) ((int) $max + 1), 8, '0', STR_PAD_LEFT);
    }

    protected static function booted(): void
    {
        // Toute écriture reçoit le numéro de pièce suivant de son journal (saisie, factures, paie, banque…).
        static::creating(function (Ecriture $e) {
            if (! $e->numero && $e->client_id) $e->numero = static::prochainNumero($e->client_id, (string) $e->journal);
        });
    }

    protected $table = 'ecritures';
    protected $guarded = [];
    protected $casts = ['date'=>'date'];
    public function client() { return $this->belongsTo(Client::class); }
    public function lignes() { return $this->hasMany(EcritureLigne::class); }
    public function validePar() { return $this->belongsTo(User::class, 'valide_par'); }
    public function supprimePar() { return $this->belongsTo(User::class, 'supprime_par'); }

    public function total(): float { return round((float) $this->lignes->sum('debit'), 3); }

    /** Pièce à l'origine de l'écriture (facture, paie, ligne de relevé…), pour l'affichage. */
    public function origine(): ?string
    {
        if (! $this->source) return null;
        [$type, $id] = array_pad(explode(':', $this->source, 2), 2, null);
        return match ($type) {
            'fr' => 'Facture d’achat'.(($f = FactureRecue::find($id)) ? ' '.$f->fournisseur.($f->reference ? ' n° '.$f->reference : '') : ''),
            'fv' => 'Facture de vente'.(($f = FactureVente::find($id)) ? ' '.$f->tiers.($f->reference ? ' n° '.$f->reference : '') : ''),
            'paie' => ($p = Paie::find($id)) ? $p->libelle() : 'Paie',
            'rb' => 'Relevé bancaire'.(($l = ReleveLigne::find($id)) ? ' — '.$l->libelle : ''),
            'immo' => 'Acquisition d’immobilisation'.(($i = Immobilisation::find($id)) ? ' — '.$i->designation : ''),
            'amo' => 'Dotations aux amortissements '.$id,
            'bal' => 'Reprise de la balance '.$id,
            'imp' => 'Import Excel du '.($this->created_at?->format('d/m/Y') ?? ''),
            'pret' => 'Versement d’un prêt au personnel'.(($p = Pret::with('salarie')->find($id)) ? ' — '.$p->salarie?->nomComplet() : ''),
            default => $this->source,
        };
    }
}
