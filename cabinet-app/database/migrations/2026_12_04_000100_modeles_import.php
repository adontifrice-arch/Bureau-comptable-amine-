<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modèles d'import Excel du dossier (Comptabilité → Paramétrage) : pour un tableau d'achats, de ventes, de paie, de caisse
 * ou libre, la ligne d'en-tête et la colonne de chaque donnée (lettre Excel ou texte de l'en-tête), et le journal proposé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modeles_import', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cabinet_id')->nullable()->constrained('cabinets')->cascadeOnDelete();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->string('nom');
            $t->string('type', 8);                              // achat | vente | paie | caisse | libre
            $t->string('journal', 10)->nullable();
            $t->unsignedSmallInteger('ligne_entete')->default(1); // 0 : pas d'en-tête, données dès la ligne 1
            $t->boolean('par_entete')->default(false);          // colonnes repérées par le texte de l'en-tête (sinon par leur lettre)
            $t->json('colonnes')->nullable();                   // clé => lettre (« C ») ou en-tête (« Montant HT »)
            $t->timestamps();
            $t->index(['client_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modeles_import');
    }
};
