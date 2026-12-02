<?php

namespace Tests\Feature;

use App\Models\Acte;
use App\Models\Client;
use App\Models\User;
use App\Services\Exports\ListeAssocies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Fiche client : apport mixte, associé personne physique ou société, objet social et activités secondaires, gouvernorat (« Fait à … »). */
class ClientRemarquesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'collaborateur', 'status' => 'active']));
    }

    private function fiche(array $extra = []): array
    {
        return array_merge([
            'nom' => 'Alpha Conseil', 'forme' => 'SARL', 'type_personne' => 'morale', 'nb_parts' => 100, 'valeur_nominale' => 10, 'capital' => '',
            'adresse' => 'Rue de Marseille 1001', 'gouvernorat' => 'Tunis',
            'objet_social' => 'Le conseil en gestion', 'activites_secondaires' => ['La formation professionnelle', '  ', 'L’édition de logiciels'],
            'gerant_civilite' => 'M', 'gerant_nom' => 'Sami Ben Ali', 'gerant_associe' => '0',
            'associes' => [
                ['type_personne' => 'physique', 'civilite' => 'Mme', 'nom' => 'Leila Trabelsi', 'cin' => '01234567', 'identifiant_unique' => '9999999Z', 'rcs' => 'X',
                    'parts' => 60, 'parts_de' => 1, 'parts_a' => 60, 'apport' => 'mixte', 'parts_nature' => 20],
                ['type_personne' => 'morale', 'civilite' => 'M', 'nom' => 'STE Holding Beta', 'identifiant_unique' => '1805005M', 'cin' => '123', 'naissance_date' => '1980-01-01',
                    'adresse' => 'Sfax', 'parts' => 40, 'parts_de' => 61, 'parts_a' => 100, 'apport' => 'numeraire', 'parts_nature' => 5],
            ],
        ], $extra);
    }

    public function test_fiche_associes_objet_et_gouvernorat(): void
    {
        $this->post(route('clients.store'), $this->fiche())->assertSessionHasNoErrors();
        $c = Client::with('associes')->sole();
        [$leila, $ste] = [$c->associes->firstWhere('nom', 'Leila Trabelsi'), $c->associes->firstWhere('nom', 'STE Holding Beta')];

        // Personne physique : ni identifiant unique ni RCS ; société : ni civilité, ni CIN, ni naissance
        $this->assertSame(['physique', null, null, '01234567'], [$leila->type_personne, $leila->identifiant_unique, $leila->rcs, $leila->cin]);
        $this->assertSame(['morale', '1805005M', null, null, null], [$ste->type_personne, $ste->identifiant_unique, $ste->civilite, $ste->cin, $ste->naissance_date]);
        // Apport mixte : 20 parts en nature, 40 en numéraire ; parts en nature ignorées pour un apport en numéraire
        $this->assertSame(['mixte', 20], [$leila->apport, $leila->parts_nature]);
        $this->assertNull($ste->parts_nature);
        $L = collect(ListeAssocies::lignes($c))->keyBy('nom');
        $this->assertSame([40, 20, 60], [$L['LEILA TRABELSI']['numeraire'], $L['LEILA TRABELSI']['nature'], $L['LEILA TRABELSI']['total']]);
        $this->assertSame('STE', $L['STE HOLDING BETA']['genre']);

        $this->assertSame('Tunis', $c->gouvernorat);
        $this->assertSame(['La formation professionnelle', 'L’édition de logiciels'], $c->activites_secondaires);
        $this->assertSame("Le conseil en gestion\nLa formation professionnelle\nL’édition de logiciels", $c->objetComplet());

        $this->get(route('clients.show', $c))->assertOk()->assertSee('Gouvernorat')->assertSee('Activité secondaire 2')
            ->assertSee('En numéraire (40 parts) et en nature (20 parts)');
        $this->get(route('clients.edit', $c))->assertOk()->assertSee('Ajouter une activité secondaire')->assertSee('dont parts en nature');
        $this->get(route('actes.create', $c))->assertOk()->assertSee("Le conseil en gestion\nLa formation professionnelle", false);
    }

    public function test_controles_de_l_apport_mixte_et_du_gouvernorat(): void
    {
        $f = $this->fiche();
        $f['associes'][0]['parts_nature'] = '';
        $this->post(route('clients.store'), $f)->assertSessionHasErrors('associes.0.parts_nature');
        $f['associes'][0]['parts_nature'] = 60;   // toutes les parts : c'est un apport en nature
        $this->post(route('clients.store'), $f)->assertSessionHasErrors('associes.0.parts_nature');
        $this->post(route('clients.store'), $this->fiche(['gouvernorat' => 'Paris']))->assertSessionHasErrors('gouvernorat');
        $this->post(route('clients.store'), $this->fiche(['gerant_associe' => '1', 'gerant_parts' => 10, 'gerant_apport' => 'mixte', 'nb_parts' => 110]))->assertSessionHasErrors('gerant_parts_nature');
    }

    public function test_actes_faits_au_gouvernorat(): void
    {
        $this->post(route('clients.store'), $this->fiche(['adresse' => 'Avenue Habib Bourguiba 2036 Soukra', 'gouvernorat' => 'Ariana']))->assertSessionHasNoErrors();
        $c = Client::sole();

        $this->post(route('actes.store', $c), ['type' => 'sarl', 'date' => '2026-03-15', 'objet' => $c->objetComplet()])->assertSessionHasNoErrors();
        $h = Acte::latest('id')->first()->contenu;
        $this->assertStringContainsString('Fait à ARIANA en autant d’exemplaires que de droit.', $h);
        $this->assertStringContainsString('La formation professionnelle.', $h);
        $this->assertStringContainsString('la somme de QUATRE CENTS (400) dinars en numéraire et des biens en nature évalués à la somme de DEUX CENTS (200) dinars', $h);
        $this->assertStringContainsString('la société STE Holding Beta, identifiant unique n° 1805005M, dont le siège est à Sfax', $h);

        foreach (['ago', 'cession'] as $type) {
            $this->post(route('actes.store', $c), ['type' => $type, 'date' => '2026-05-30', 'ordre' => ['Pouvoirs pour formalités'], 'cedant' => 'Leila Trabelsi', 'cessionnaire' => 'Ali'])->assertSessionHasNoErrors();
            $this->assertStringContainsString('Fait à Ariana en autant d’exemplaires que de droit', Acte::latest('id')->first()->contenu, $type);
        }
    }
}
