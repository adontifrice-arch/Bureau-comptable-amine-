<?php

namespace Database\Seeders;

use App\Models\Cabinet;
use App\Models\Compte;
use App\Models\Service;
use App\Models\User;
use App\Support\CabinetCourant;
use Illuminate\Database\Seeder;

/** Données indispensables : premier cabinet, plan comptable, catalogue de services, compte chef comptable. */
class BaseSeeder extends Seeder
{
    private static ?string $mdp = null;

    /**
     * Mot de passe des comptes créés par les seeders : SEED_PASSWORD du .env, sinon un mot de passe aléatoire affiché une fois.
     * Jamais un mot de passe écrit dans le dépôt (il serait connu de quiconque a lu le code).
     */
    public static function motDePasse(?\Illuminate\Console\Command $console = null): string
    {
        if (self::$mdp !== null) return self::$mdp;
        self::$mdp = (string) env('SEED_PASSWORD', '');
        if (self::$mdp === '') {
            self::$mdp = \Illuminate\Support\Str::password(16);
            $console?->warn('Mot de passe des comptes créés (à noter, il ne sera plus affiché) : '.self::$mdp);
        }
        return self::$mdp;
    }

    public function run(): void
    {
        $cabinet = Cabinet::orderBy('id')->first() ?? Cabinet::creer('Cabinet Amine Boudaya');
        // Les seeders suivants (DemoSeeder) travaillent dans ce cabinet.
        CabinetCourant::utiliser($cabinet->id);

        Compte::installerPlan($cabinet->id);
        if (! Service::count()) foreach (config('cabinet.SVC0') as $s) Service::create(['nom' => $s, 'prix' => 0]);
        User::firstOrCreate(['email' => 'admin@cabinet.tn'], [
            'cabinet_id' => $cabinet->id, 'name' => 'Amine Boudaya', 'password' => self::motDePasse($this->command), 'role' => 'chef', 'status' => 'active',
        ]);
    }
}
