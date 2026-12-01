<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - Relevés bancaires : journal de banque choisi à l'import (BQ, BQ2…) et mois du relevé (AAAA-MM).
 * - Plan comptable propre à un dossier : un compte importé pour un dossier (client_id) ne s'affiche que dans ce dossier ;
 *   les comptes sans dossier restent communs au cabinet. Un numéro est unique par cabinet et par dossier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('releves', function (Blueprint $t) {
            $t->string('journal', 10)->default('BQ')->after('compte_banque');
            $t->string('mois', 7)->nullable()->after('journal');
        });
        Schema::table('comptes', function (Blueprint $t) {
            $t->foreignId('client_id')->nullable()->after('cabinet_id')->constrained()->cascadeOnDelete();
        });
        Schema::table('comptes', function (Blueprint $t) {
            $t->dropUnique(['cabinet_id', 'numero']);
            $t->unique(['cabinet_id', 'client_id', 'numero']);
        });
    }

    public function down(): void
    {
        Schema::table('comptes', function (Blueprint $t) {
            $t->dropUnique(['cabinet_id', 'client_id', 'numero']);
        });
        \Illuminate\Support\Facades\DB::table('comptes')->whereNotNull('client_id')->delete();
        Schema::table('comptes', function (Blueprint $t) {
            $t->dropConstrainedForeignId('client_id');
            $t->unique(['cabinet_id', 'numero']);
        });
        Schema::table('releves', fn (Blueprint $t) => $t->dropColumn(['journal', 'mois']));
    }
};
