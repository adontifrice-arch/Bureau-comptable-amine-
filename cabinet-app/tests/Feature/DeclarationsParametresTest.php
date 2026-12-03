<?php

namespace Tests\Feature;

use App\Models\Cabinet;
use App\Models\Client;
use App\Models\Declaration;
use App\Models\User;
use App\Services\Compta;
use App\Services\DeclarationAcompte;
use App\Services\DeclarationAnnuelle;
use App\Services\DeclarationMensuelle;
use App\Services\ParametresFiscaux;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Déclarations → Paramètres : bases de calcul modifiables ; déclaration annuelle pré-remplie depuis les comptes de la comptabilité. */
class DeclarationsParametresTest extends TestCase
{
    use RefreshDatabase;

    private User $chef;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $cabinet = Cabinet::creer('Cabinet test');
        $this->chef = User::factory()->create(['cabinet_id' => $cabinet->id, 'role' => 'chef', 'status' => 'active']);
        $this->actingAs($this->chef);
        $this->client = Client::create(['nom' => 'Alpha SARL', 'forme' => 'SARL', 'type_personne' => 'morale', 'matricule_fiscal' => '7654321/C/A/M/000', 'paie_activite' => 'Négoce']);
        session(['dossier' => $this->client->id]);
    }

    public function test_valeurs_par_defaut_inchangees(): void
    {
        $this->assertSame(19.0, (float) DeclarationMensuelle::rubriques()['tva19'][1]);
        $this->assertSame(DeclarationAnnuelle::BAREME, ParametresFiscaux::bareme());
        $c = DeclarationAnnuelle::calculIs(['taux' => 15, 'benef_net' => 0, 'ca_min' => 10000]);
        $this->assertSame(500.0, $c['min']);
        $this->get(route('declarations.parametres'))->assertOk()->assertSee('Comptes repris dans la déclaration annuelle')->assertSee('434100');
    }

    public function test_modification_des_bases_de_calcul(): void
    {
        $this->post(route('declarations.parametres.store'), [
            'is' => ['min_plancher' => 600, 'taux' => ''], 'ir' => ['chef' => 350], 'communs' => ['acompte' => 25],
            'taux' => ['rs4a' => 12, 'tva19' => 19],
            'bareme' => [['haut' => 5000, 'taux' => 0], ['haut' => 20000, 'taux' => 26], ['haut' => '', 'taux' => 35]],
        ])->assertSessionHas('ok');

        $P = ParametresFiscaux::tout();
        $this->assertEquals(['rs4a' => 12], $P['taux']);                     // 19 % = légal : non enregistré
        $this->assertArrayNotHasKey('taux', $P['is']);
        $this->assertSame(600.0, DeclarationAnnuelle::calculIs(['taux' => 15, 'benef_net' => 0, 'ca_min' => 10000])['min']);
        $this->assertSame(120.0, DeclarationMensuelle::valeur(['rs4a' => ['b' => 1000]], 'rs4a')['m']);
        $this->assertSame(10 * 0 + 0.0, DeclarationAnnuelle::bareme(5000));
        $this->assertSame(r3(15000 * 0.26 + 1000 * 0.35), DeclarationAnnuelle::bareme(21000));
        $this->assertSame(350.0, DeclarationAnnuelle::calculIr(['chef' => 1])['ded_chef']);
        $this->assertSame(250.0, DeclarationAcompte::calcul(['impot_th' => 1000])['I']);

        // Barème invalide : deux tranches sans plafond
        $this->post(route('declarations.parametres.store'), ['bareme' => [['haut' => '', 'taux' => 10], ['haut' => '', 'taux' => 20]]])->assertSessionHas('err');

        // Réservé au chef comptable
        $collab = User::factory()->create(['cabinet_id' => $this->chef->cabinet_id, 'role' => 'collaborateur', 'status' => 'active']);
        $this->actingAs($collab)->post(route('declarations.parametres.store'), ['is' => ['min_plancher' => 1]]);
        ParametresFiscaux::oublier();
        $this->assertSame(600.0, ParametresFiscaux::valeur('is', 'min_plancher'));
    }

    public function test_declaration_annuelle_preremplie_depuis_les_comptes(): void
    {
        $passer = fn ($compte, $m, $date = '2026-06-30') => Compta::passer($this->client->id, $date, 'OD', 'Test '.$compte,
            [['compte' => $compte, 'debit' => $m, 'credit' => 0], ['compte' => '532', 'debit' => 0, 'credit' => $m]]);
        $passer('434100', 500); $passer('434110', 250);       // sous-compte compris
        $passer('434200', 3000);
        $passer('434500', 200, '2025-12-31');                 // excédent reporté de l'année précédente

        $this->post(route('declarations.prefill'), ['type' => 'ann', 'periode' => '2026'])
            ->assertSessionHas('ok', fn ($m) => str_contains($m, 'compte 434100'));
        $f = Declaration::where(['client_id' => $this->client->id, 'type' => 'ann', 'periode' => '2026'])->firstOrFail()->champs;
        $this->assertSame(750.0, (float) $f['ded_rs']);
        $this->assertSame(200.0, (float) $f['ded_exc']);
        $this->assertSame(3000.0, (float) $f['acomptes'][0]['montant']);
        $this->assertArrayNotHasKey('ded_coti', $f);                         // IS : pas de cotisations des non-salariés

        // Quittances saisies à la main : conservées
        Declaration::where(['client_id' => $this->client->id, 'type' => 'ann'])->first()->update(['champs' => ['acomptes' => [['recette' => 'Tunis', 'num' => 'Q1', 'date' => '2026-06-25', 'montant' => 1000]]] + $f]);
        $this->post(route('declarations.prefill'), ['type' => 'ann', 'periode' => '2026']);
        $f = Declaration::where(['client_id' => $this->client->id, 'type' => 'ann'])->first()->champs;
        $this->assertSame('Q1', $f['acomptes'][0]['num']);
        $this->assertCount(1, $f['acomptes']);
    }

    public function test_declaration_mensuelle_preremplie_depuis_les_comptes(): void
    {
        $this->get(route('declarations.parametres'))->assertOk()->assertSee('Comptes repris dans la déclaration mensuelle')
            ->assertDontSee('name="comptes_men[rs1]"', false)->assertDontSee('name="comptes_men[fop]"', false)->assertSee('name="comptes_men[rs6]"', false);

        // Cabinet : TVA collectée 4367 et retenues 3 % 4353 ; dossier : TVA déductible propre ; rubrique de la paie ignorée
        $this->post(route('declarations.parametres.store'), [
            'comptes_men' => ['tva19' => '4367', 'rs6' => '435300', 'tvd_al' => '43661', 'rs1' => '4351'],
            'dossier_men' => ['tvd_al' => '43662'],
        ])->assertSessionHas('ok');
        $this->assertArrayNotHasKey('rs1', ParametresFiscaux::comptesMensuels($this->client->id));
        $this->assertSame('43662', ParametresFiscaux::comptesMensuels($this->client->id)['tvd_al']);
        $this->assertSame('43661', ParametresFiscaux::comptesMensuels()['tvd_al']);

        $o = fn ($d, $c, $m) => Compta::passer($this->client->id, '2026-05-20', 'OD', 'Test', [['compte' => $d, 'debit' => $m, 'credit' => 0], ['compte' => $c, 'debit' => 0, 'credit' => $m]]);
        $o('411', '436700', 1900);       // TVA collectée 19 %
        $o('401', '435310', 30);         // retenue 3 % (sous-compte)
        $o('43662', '401', 250);         // TVA déductible du dossier
        $o('43661', '401', 999);         // compte du cabinet remplacé par celui du dossier
        $o('411', '436700', 50);
        Compta::passer($this->client->id, '2026-04-30', 'OD', 'Mois précédent', [['compte' => '411', 'debit' => 500, 'credit' => 0], ['compte' => '436700', 'debit' => 0, 'credit' => 500]]);

        $this->post(route('declarations.prefill'), ['type' => 'men', 'periode' => '2026-05'])->assertSessionHas('ok', fn ($m) => str_contains($m, 'reprise(s) des comptes'));
        $f = Declaration::where(['client_id' => $this->client->id, 'type' => 'men', 'periode' => '2026-05'])->firstOrFail()->champs;
        $this->assertSame(1950.0, DeclarationMensuelle::valeur($f, 'tva19')['m']);
        $this->assertSame(10263.158, DeclarationMensuelle::valeur($f, 'tva19')['b']);
        $this->assertSame(30.0, DeclarationMensuelle::valeur($f, 'rs6')['m']);
        $this->assertSame(1000.0, DeclarationMensuelle::valeur($f, 'rs6')['b']);
        $this->assertSame(250.0, DeclarationMensuelle::valeur($f, 'tvd_al')['m']);
    }

    public function test_comptes_du_dossier_et_cotisations_des_non_salaries(): void
    {
        $pp = Client::create(['nom' => 'Trabelsi Mounir', 'type_personne' => 'physique', 'forme' => 'Commerçant (BIC)', 'matricule_fiscal' => '1234567/R/A/P/000', 'paie_activite' => 'Négoce']);
        session(['dossier' => $pp->id]);
        $this->post(route('declarations.parametres.store'), ['dossier' => ['coti' => '6476']])->assertSessionHas('ok');
        $this->assertSame('6476', ParametresFiscaux::comptes($pp->id)['coti']);
        $this->assertSame('647500', ParametresFiscaux::comptes($this->client->id)['coti']);

        Compta::passer($pp->id, '2026-03-31', 'OD', 'CNSS exploitant', [['compte' => '6476', 'debit' => 1200, 'credit' => 0], ['compte' => '532', 'debit' => 0, 'credit' => 1200]]);
        Compta::passer($pp->id, '2026-03-31', 'OD', 'Autre', [['compte' => '647500', 'debit' => 99, 'credit' => 0], ['compte' => '532', 'debit' => 0, 'credit' => 99]]);
        $this->post(route('declarations.prefill'), ['type' => 'ann', 'periode' => '2026'])->assertSessionHas('ok');
        $f = Declaration::where(['client_id' => $pp->id, 'type' => 'ann'])->firstOrFail()->champs;
        $this->assertSame(1200.0, (float) $f['ded_coti']);
    }
}
