<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Échéances fiscales et sociales du mois en cours, pour chaque cabinet (à planifier le 1er de chaque mois)
Artisan::command('echeances:generer {--mois= : mois au format AAAA-MM (par défaut le mois en cours)}', function () {
    $m = \Carbon\Carbon::createFromFormat('Y-m', $this->option('mois') ?: now()->format('Y-m'))->startOfMonth();
    foreach (\App\Models\Cabinet::pluck('id') as $cab) {
        $n = \App\Support\CabinetCourant::pour($cab, fn () => \App\Services\EcheancesFiscales::genererCabinet($m->year, $m->month));
        $this->info("Cabinet $cab : $n échéance(s) ajoutée(s) pour ".$m->format('m/Y').'.');
    }
})->purpose('Génère les échéances fiscales et sociales du mois');

// Nouveau cabinet et son chef comptable (l'inscription libre est fermée)
Artisan::command('cabinet:creer {nom : nom du cabinet} {email : e-mail du chef comptable} {chef : nom du chef comptable}', function () {
    if (\App\Models\User::where('email', $this->argument('email'))->exists()) { $this->error('Cette adresse e-mail a déjà un compte.'); return 1; }
    $mdp = \Illuminate\Support\Str::password(16);
    \Illuminate\Support\Facades\DB::transaction(function () use ($mdp) {
        $cabinet = \App\Models\Cabinet::creer($this->argument('nom'));
        \App\Models\User::create(['cabinet_id' => $cabinet->id, 'name' => $this->argument('chef'), 'email' => $this->argument('email'),
            'password' => $mdp, 'role' => 'chef', 'status' => 'active']);
    });
    $this->info('Cabinet « '.$this->argument('nom').' » créé. Chef : '.$this->argument('email'));
    $this->warn('Mot de passe provisoire (à changer à la première connexion, il ne sera plus affiché) : '.$mdp);
})->purpose('Crée un cabinet et son chef comptable');

\Illuminate\Support\Facades\Schedule::command('echeances:generer')->monthlyOn(1, '06:00');

// Sauvegardes automatiques programmées dans Paramètres → Sauvegardes (vérifiées chaque minute, chaque cabinet)
Artisan::command('sauvegardes:auto', function () {
    foreach (\App\Models\Cabinet::pluck('id') as $cab) {
        $s = \App\Services\Sauvegardes::executerSiEchue($cab);
        if ($s) $this->info("Cabinet $cab : sauvegarde {$s->fichier} ({$s->statut}).");
    }
})->purpose('Fait les sauvegardes automatiques arrivées à échéance');

\Illuminate\Support\Facades\Schedule::command('sauvegardes:auto')->everyMinute()->withoutOverlapping();

// Documents reçus des clients : lecture et aiguillage en arrière-plan (tâches en file), traités chaque minute
\Illuminate\Support\Facades\Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=1')->everyMinute()->withoutOverlapping();

// Formalités du RNE et leurs check-lists (documents demandés), relues sur le site officiel
Artisan::command('rne:formalites', function () {
    $this->info('Lecture de '.\App\Services\Rne\Formalites::PAGE.' et des fiches de chaque formalité…');
    $n = \App\Services\Rne\Formalites::actualiser(fn ($code) => $this->line('  '.$code));
    $this->info("$n formalité(s) enregistrée(s) dans database/data/rne_formalites.json.");
})->purpose('Met à jour les formalités du RNE et leurs check-lists depuis le site officiel');
