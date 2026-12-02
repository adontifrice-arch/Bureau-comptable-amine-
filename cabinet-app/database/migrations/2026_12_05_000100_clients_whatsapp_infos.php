<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fiche client : numéro WhatsApp (échange de documents par liens WhatsApp) et informations complémentaires
 * (points de vente et leurs adresses, autres téléphones, autres e-mails, autres informations).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $t) {
            $t->string('whatsapp', 30)->nullable()->after('telephone');
            $t->json('infos_complementaires')->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $t) {
            $t->dropColumn(['whatsapp', 'infos_complementaires']);
        });
    }
};
