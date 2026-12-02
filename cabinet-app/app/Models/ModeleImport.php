<?php

namespace App\Models;

use App\Models\Concerns\AppartientAuCabinet;
use Illuminate\Database\Eloquent\Model;

/**
 * Modèle d'import Excel d'un dossier : type de tableau, journal proposé, ligne d'en-tête et colonne de chaque donnée.
 * « colonnes » : clé (voir ImportJournal::CHAMPS) => lettre de colonne Excel (« C »), ou texte de l'en-tête (« Montant HT »)
 * si « par_entete ».
 */
class ModeleImport extends Model
{
    use AppartientAuCabinet;

    protected $table = 'modeles_import';
    protected $guarded = [];
    protected $casts = ['colonnes' => 'array', 'ventilation' => 'array', 'ligne_entete' => 'integer', 'par_entete' => 'boolean'];

    /** Types pouvant ventiler leurs montants par colonne (HT 7 %, TVA 7 %, FODEC…). */
    public const VENTILABLES = ['achat', 'vente'];

    /**
     * Colonnes ventilées d'un modèle d'achats ou de ventes : [{libelle, colonne, compte, sens}] ; chaque montant passe au
     * compte indiqué (débit ou crédit), le compte du tiers reçoit le solde.
     */
    public function ventilation(): array
    {
        if (! in_array($this->type, self::VENTILABLES, true)) return [];
        return array_values(array_filter(array_map(fn ($v) => [
            'libelle' => trim((string) ($v['libelle'] ?? '')), 'colonne' => trim((string) ($v['colonne'] ?? '')),
            'compte' => preg_replace('/\s+/', '', (string) ($v['compte'] ?? '')), 'sens' => ($v['sens'] ?? '') === 'credit' ? 'credit' : 'debit',
        ], (array) $this->ventilation), fn ($v) => $v['colonne'] !== '' && $v['compte'] !== ''));
    }

    /** Colonnes renseignées. */
    public function colonnesDefinies(): array
    {
        return array_filter(array_map(fn ($v) => trim((string) $v), (array) $this->colonnes), fn ($v) => $v !== '');
    }

    /** Lettre de colonne Excel (A, B… Z, AA…) → indice (0 pour A) ; null si ce n'est pas une lettre de colonne. */
    public static function indiceLettre(string $v): ?int
    {
        $v = strtoupper(trim($v));
        if (! preg_match('/^[A-Z]{1,3}$/', $v)) return null;
        $n = 0;
        foreach (str_split($v) as $c) $n = $n * 26 + (ord($c) - 64);
        return $n - 1;
    }
}
