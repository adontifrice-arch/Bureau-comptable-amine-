<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modèles d'import Excel des achats et des ventes : colonnes de montants ventilées (HT 7 %, TVA 7 %, HT exonéré, FODEC…),
 * chacune avec son compte et son sens ; le compte du tiers reçoit le solde de la pièce.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modeles_import', function (Blueprint $t) {
            $t->json('ventilation')->nullable()->after('colonnes');   // [{libelle, colonne, compte, sens: debit|credit}]
        });
    }

    public function down(): void
    {
        Schema::table('modeles_import', function (Blueprint $t) {
            $t->dropColumn('ventilation');
        });
    }
};
