<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fiche client : objet social, activités secondaires, gouvernorat du siège ; gérant associé avec apport mixte.
 * Associés : nature (personne physique ou morale) et parts en nature d'un apport mixte (numéraire et nature).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $t) {
            $t->text('objet_social')->nullable();
            $t->json('activites_secondaires')->nullable();
            $t->string('gouvernorat', 40)->nullable();
            $t->unsignedInteger('gerant_parts_nature')->nullable();
        });
        Schema::table('associes', function (Blueprint $t) {
            $t->string('type_personne', 10)->default('physique');
            $t->unsignedInteger('parts_nature')->nullable();
        });
        // Associés déjà saisis avec un identifiant unique ou un RCS : sociétés
        DB::table('associes')->where(fn ($q) => $q->whereNotNull('identifiant_unique')->orWhereNotNull('rcs'))->update(['type_personne' => 'morale']);
    }

    public function down(): void
    {
        Schema::table('associes', fn (Blueprint $t) => $t->dropColumn(['type_personne', 'parts_nature']));
        Schema::table('clients', fn (Blueprint $t) => $t->dropColumn(['objet_social', 'activites_secondaires', 'gouvernorat', 'gerant_parts_nature']));
    }
};
