<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Echeance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Module Clients — spécification §3.2 (fiche, gérant, associés) et §3.3 (acomptes provisionnels). */
class ClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-01-10 09:00:00');
        $this->actingAs(User::factory()->create(['role' => 'collaborateur', 'status' => 'active']));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fiche(array $extra = []): array
    {
        return array_merge([
            'nom' => 'Alpha Conseil', 'forme' => 'SARL', 'type_personne' => 'morale', 'matricule_fiscal' => '1234567/a/m/000', 'compte_comptable' => '411001',
            'nb_parts' => 100, 'valeur_nominale' => 10, 'capital' => '',
            'gerant_nom' => 'Sami Ben Ali', 'gerant_associe' => '1', 'gerant_parts' => 60, 'gerant_parts_de' => 1, 'gerant_parts_a' => 60, 'gerant_apport' => 'numeraire',
            'associes' => [
                ['nom' => 'Leila Trabelsi', 'cin' => '01234567', 'carte_sejour' => '', 'passeport' => 'X123', 'passeport_date' => '2020-01-01', 'passeport_validite' => '2030-01-01',
                    'parts' => '', 'parts_de' => 61, 'parts_a' => 100, 'apport' => 'nature'],
                ['nom' => '   ', 'parts' => ''],   // ligne vide du formulaire : ignorée
            ],
        ], $extra);
    }

    public function test_civilite_du_gerant_et_des_associes(): void
    {
        $f = $this->fiche(['gerant_civilite' => 'M']);
        $f['associes'][0]['civilite'] = 'Mme';
        $this->post(route('clients.store'), $f)->assertSessionHasNoErrors();
        $c = Client::sole();
        $this->assertSame(['M', 'Mme'], [$c->gerant_civilite, $c->associes->first()->civilite]);
        $this->get(route('clients.show', $c))->assertOk()->assertSee('Monsieur Sami Ben Ali')->assertSee('Madame Leila Trabelsi');
        $this->get(route('clients.edit', $c))->assertOk()->assertSee('name="gerant_civilite"', false);

        $this->post(route('clients.store'), $this->fiche(['nom' => 'Beta', 'gerant_civilite' => 'Mlle']))->assertSessionHasErrors('gerant_civilite');
    }

    public function test_un_visiteur_non_connecte_est_redirige(): void
    {
        auth()->logout();
        $this->get(route('clients.index'))->assertRedirect(route('login'));
    }

    public function test_creation_complete_avec_valeurs_deduites(): void
    {
        $this->post(route('clients.store'), $this->fiche())->assertSessionHasNoErrors()->assertRedirect();

        $c = Client::with('associes')->sole();
        $this->assertSame('1234567/A/M/000', $c->matricule_fiscal);
        $this->assertEquals(1000, $c->capital);                       // 100 parts × 10 TND
        $this->assertTrue($c->gerant_associe);
        $this->assertCount(1, $c->associes);
        $a = $c->associes->first();
        $this->assertSame(40, $a->parts);                             // déduit de la plage 61 à 100
        $this->assertSame('nature', $a->apport);
        $this->assertSame('2030-01-01', $a->passeport_validite->format('Y-m-d'));

        $this->get(route('clients.show', $c))->assertOk()->assertSee('Leila Trabelsi')->assertSee('Personne morale');
        $this->get(route('clients.edit', $c))->assertOk()->assertSee('Passeport valable jusqu’au');
        $this->get(route('clients.index', ['q' => 'Alpha']))->assertOk()->assertSee('Alpha Conseil');
    }

    public function test_acompte_provisionnel_ajoute_seulement_a_l_entree_du_mois_de_paiement(): void
    {
        $this->post(route('clients.store'), $this->fiche())->assertRedirect();
        $this->assertSame(0, Echeance::where('auto', 'ap')->count());   // janvier : aucun acompte exigible

        Carbon::setTestNow('2026-06-01 08:00:00');
        $this->get(route('echeances.index'))->assertOk()->assertSee('1er acompte provisionnel 2026');
        $ap = Echeance::where('auto', 'ap')->get();
        $this->assertCount(1, $ap);
        $this->assertSame('2026-06-29', $ap->sole()->date_echeance->format('Y-m-d'));   // le 28 (PM) ; 28/06/2026 = dimanche → lundi
    }

    public function test_le_type_de_personne_est_obligatoire(): void
    {
        $this->post(route('clients.store'), $this->fiche(['type_personne' => '']))
            ->assertSessionHasErrors(['type_personne' => 'Cochez « Personne physique » ou « Personne morale ».']);
        $this->assertSame(0, Client::count());
    }

    public function test_le_formulaire_demande_d_abord_la_nature_du_client(): void
    {
        $this->get(route('clients.create'))->assertOk()
            ->assertSee('Nouveau client : personne physique ou personne morale ?')
            ->assertSee('Catégories de revenus')->assertSee('Revenus fonciers');
    }

    public function test_une_personne_physique_a_des_categories_de_revenus_sans_capital_ni_gerant_ni_associes(): void
    {
        $this->post(route('clients.store'), $this->fiche(['type_personne' => 'physique', 'forme' => '']))
            ->assertSessionHasErrors(['categories_revenus' => 'Cochez au moins une catégorie de revenus.']);

        // Les rubriques de société restées dans le formulaire sont ignorées (même incohérentes).
        $this->post(route('clients.store'), $this->fiche(['type_personne' => 'physique', 'forme' => '', 'nom' => 'Ben Ali Sami', 'activite' => 'Pharmacien',
            'categories_revenus' => ['bic', 'fonciers'], 'regime_imposition' => 'reel', 'capital' => 5000, 'gerant_cin' => '01234567']))
            ->assertSessionHasNoErrors();

        $c = Client::sole();
        $this->assertSame(['bic', 'fonciers'], $c->categories_revenus);
        $this->assertSame(['Pharmacien', 'reel', 'Personne physique', '01234567'], [$c->activite, $c->regime_imposition, $c->forme, $c->gerant_cin]);
        $this->assertNull($c->gerant_nom);
        $this->assertNull($c->nb_parts);
        $this->assertEquals(0, $c->capital);
        $this->assertSame(0, $c->associes()->count());
        $this->get(route('clients.show', $c))->assertSee('Bénéfices industriels et commerciaux (BIC)')->assertSee('Revenus fonciers')->assertDontSee('Aucun associé renseigné');
    }

    public function test_pieces_d_identite_selon_la_nationalite(): void
    {
        $f = $this->fiche(['gerant_nationalite' => 'Tunisienne', 'gerant_cin' => '07654321', 'gerant_passeport' => 'P999', 'gerant_carte_sejour' => 'CS1']);
        $f['associes'] = [
            ['nom' => 'Jean Martin', 'nationalite' => 'Française', 'cin' => '01234567', 'passeport' => '19AB123', 'carte_sejour' => 'CS2', 'parts_de' => 61, 'parts_a' => 100],
        ];
        $this->post(route('clients.store'), $f)->assertSessionHasNoErrors();

        $c = Client::sole();
        $this->assertSame(['07654321', null, null], [$c->gerant_cin, $c->gerant_passeport, $c->gerant_carte_sejour]);   // Tunisien : CIN seule
        $a = $c->associes()->sole();
        $this->assertSame([null, '19AB123', 'CS2'], [$a->cin, $a->passeport, $a->carte_sejour]);                      // étranger : passeport et carte de séjour
        $this->get(route('clients.create'))->assertSee('Tunisienne : carte d’identité', false);
    }

    public function test_situation_familiale_et_enfants_a_charge_d_une_personne_physique(): void
    {
        $base = ['nom' => 'Ben Ali Sami', 'type_personne' => 'physique', 'categories_revenus' => ['bnc'], 'situation_familiale' => 'marie', 'parents_charge' => 2];
        $enfants = [
            ['prenom' => 'Yasmine', 'type' => 'moins_20'], ['prenom' => '', 'type' => ''],   // ligne vide ignorée
            ['prenom' => 'Omar', 'type' => 'etudiant'], ['prenom' => 'Ines', 'type' => 'handicape'],
            ['prenom' => 'Adam', 'type' => 'moins_20'], ['prenom' => 'Lina', 'type' => 'handicape'],   // 5e enfant : hors déduction
        ];

        $this->post(route('clients.store'), $base + ['chef_famille' => '1', 'enfants_charge' => [['prenom' => 'Sans type', 'type' => '']]])
            ->assertSessionHasErrors(['enfants_charge.0.type' => 'Précisez le type de chaque enfant à charge.']);

        $this->post(route('clients.store'), $base + ['chef_famille' => '1', 'enfants_charge' => $enfants])->assertSessionHasNoErrors();
        $c = Client::sole();
        $this->assertSame(['marie', true, 2], [$c->situation_familiale, $c->chef_famille, $c->parents_charge]);
        $this->assertCount(5, $c->enfants_charge);
        $this->assertSame(100 + 1000 + 2000 + 100, $c->deductionEnfants());
        $this->get(route('clients.show', $c))->assertSee('Étudiant âgé de 25 ans au plus (1 000 DT)')->assertSee('3 200 DT');

        // Pas chef de famille : les enfants ne sont pas retenus.
        $this->put(route('clients.update', $c), $base + ['chef_famille' => '0', 'enfants_charge' => $enfants])->assertSessionHasNoErrors();
        $this->assertNull($c->fresh()->enfants_charge);
        $this->assertSame(0, $c->fresh()->deductionEnfants());

        // Une personne morale n'a pas de situation familiale.
        $this->put(route('clients.update', $c), $this->fiche(['situation_familiale' => 'marie', 'chef_famille' => '1', 'enfants_charge' => $enfants]))->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], [$c->fresh()->situation_familiale, $c->fresh()->chef_famille, $c->fresh()->enfants_charge]);
    }

    public function test_cadre_legal_de_l_activite(): void
    {
        $vides = array_fill(0, 3, ['cadre' => '', 'organisme' => '', 'numero' => '', 'date_declaration' => '', 'date_entree' => '']);
        $cadres = [
            ['cadre' => '01', 'organisme' => 'API', 'numero' => ' 2024-0457 ', 'date_declaration' => '2024-02-15', 'date_entree' => '2024-06-01'],
            ...$vides,
            ['cadre' => '13', 'organisme' => '', 'numero' => '', 'date_declaration' => '', 'date_entree' => '2020-01-01'],
        ];
        $this->post(route('clients.store'), $this->fiche(['cadres_legaux' => $cadres]))->assertSessionHasNoErrors();

        $c = Client::sole();
        $this->assertCount(2, $c->cadres_legaux);   // lignes vides ignorées
        $this->assertSame(['API', '2024-0457', '2024-02-15'], [$c->cadres_legaux[0]['organisme'], $c->cadres_legaux[0]['numero'], $c->cadres_legaux[0]['date_declaration']]);
        $this->get(route('clients.show', $c))->assertSee('API n° 2024-0457')->assertSee('15/02/2024')->assertSee('01 - Exportation totale')->assertSee('13 - Encouragement des petites et moyennes entreprises');
        $this->get(route('clients.edit', $c))->assertSee('Cadre légal de l’activité de l’entreprise', false)->assertSee('value="2024-0457"', false);

        // Une ligne renseignée doit indiquer son cadre légal ; l'organisme est contrôlé ; 5 lignes au plus.
        $this->put(route('clients.update', $c), $this->fiche(['cadres_legaux' => [['cadre' => '', 'numero' => '12']]]))
            ->assertSessionHasErrors(['cadres_legaux.0.cadre' => 'Choisissez le cadre légal de chaque ligne renseignée.']);
        $this->put(route('clients.update', $c), $this->fiche(['cadres_legaux' => [['cadre' => 'X', 'organisme' => 'CNSS']]]))->assertSessionHasErrors('cadres_legaux.0.organisme');
        $this->put(route('clients.update', $c), $this->fiche(['cadres_legaux' => array_fill(0, 6, ['cadre' => '05'])]))->assertSessionHasErrors('cadres_legaux');
    }

    public function test_une_personne_morale_n_a_pas_de_categories_de_revenus(): void
    {
        $this->post(route('clients.store'), $this->fiche(['categories_revenus' => ['bnc'], 'regime_imposition' => 'reel']))->assertSessionHasNoErrors();
        $this->assertNull(Client::sole()->categories_revenus);
        $this->assertNull(Client::sole()->regime_imposition);
    }

    public function test_acomptes_au_25_pour_une_personne_physique(): void
    {
        Carbon::setTestNow('2026-09-01 08:00:00');
        $this->post(route('clients.store'), ['nom' => 'Dr Karim Jaziri', 'forme' => 'Libéral (BNC)', 'type_personne' => 'physique', 'categories_revenus' => ['bnc']])->assertSessionHasNoErrors();

        $this->assertTrue(Client::sole()->estPhysique());
        $this->assertSame(['2e acompte provisionnel 2026' => '2026-09-25'], Echeance::where('auto', 'ap')->get()->mapWithKeys(fn ($e) => [$e->intitule => $e->date_echeance->format('Y-m-d')])->all());
    }

    public function test_changement_de_nature_deplace_l_acompte_non_coche_sans_recreer_un_supprime(): void
    {
        Carbon::setTestNow('2026-06-01 08:00:00');
        $this->post(route('clients.store'), $this->fiche())->assertRedirect();
        $c = Client::sole();
        $this->assertSame('2026-06-29', Echeance::where('intitule', '1er acompte provisionnel 2026')->sole()->date_echeance->format('Y-m-d'));

        // Passage en personne physique : acompte non coché ramené au 25
        $this->put(route('clients.update', $c), $this->fiche(['type_personne' => 'physique', 'categories_revenus' => ['bic']]))->assertSessionHasNoErrors();
        $ap = Echeance::where('intitule', '1er acompte provisionnel 2026')->sole();
        $this->assertSame('2026-06-25', $ap->date_echeance->format('Y-m-d'));

        // Coché : inchangé ; supprimé : jamais recréé
        $ap->update(['accomplie_le' => '2026-06-20']);
        $this->put(route('clients.update', $c), $this->fiche())->assertSessionHasNoErrors();
        $this->assertSame('2026-06-25', $ap->fresh()->date_echeance->format('Y-m-d'));
        $ap->delete();
        $this->put(route('clients.update', $c), $this->fiche())->assertSessionHasNoErrors();
        $this->assertSame(0, Echeance::where('auto', 'ap')->count());
    }

    public function test_capital_incoherent_refuse(): void
    {
        $this->post(route('clients.store'), $this->fiche(['capital' => 5000]))->assertSessionHasErrors('capital');
        $this->assertSame(0, Client::count());
    }

    public function test_plages_de_parts_qui_se_chevauchent_refusees(): void
    {
        $f = $this->fiche();
        $f['associes'][0]['parts_de'] = 50;
        $this->post(route('clients.store'), $f)->assertSessionHasErrors('associes');
    }

    public function test_nombre_de_parts_incoherent_avec_la_plage(): void
    {
        $f = $this->fiche();
        $f['associes'][0]['parts'] = 30;
        $this->post(route('clients.store'), $f)->assertSessionHasErrors('associes.0.parts');
    }

    public function test_plage_inversee_ou_hors_capital_refusee(): void
    {
        $this->post(route('clients.store'), $this->fiche(['gerant_parts_de' => 60, 'gerant_parts_a' => 1, 'gerant_parts' => '']))->assertSessionHasErrors('gerant_parts_a');

        $f = $this->fiche();
        $f['associes'][0]['parts_a'] = 120;
        $f['associes'][0]['parts_de'] = 61;
        $this->post(route('clients.store'), $f)->assertSessionHasErrors('associes.0.parts_a');
    }

    public function test_total_des_parts_superieur_au_capital_refuse(): void
    {
        $f = $this->fiche();
        $f['associes'][0] = ['nom' => 'Leila Trabelsi', 'parts' => 50, 'apport' => 'numeraire'];
        $this->post(route('clients.store'), $f)->assertSessionHasErrors('nb_parts');
    }

    public function test_matricule_fiscal_et_compte_comptable_controles(): void
    {
        $this->post(route('clients.store'), $this->fiche(['matricule_fiscal' => '12345A']))->assertSessionHasErrors('matricule_fiscal');
        $this->post(route('clients.store'), $this->fiche(['compte_comptable' => '401001']))->assertSessionHasErrors('compte_comptable');
        $this->post(route('clients.store'), $this->fiche(['matricule_fiscal' => '1234567A']))->assertSessionHasNoErrors();
    }

    public function test_gerant_non_associe_efface_ses_parts(): void
    {
        $f = $this->fiche(['gerant_associe' => '0']);
        $f['associes'][0]['parts_de'] = 1;
        $f['associes'][0]['parts_a'] = 100;
        $this->post(route('clients.store'), $f)->assertSessionHasNoErrors();

        $c = Client::sole();
        $this->assertFalse($c->gerant_associe);
        $this->assertNull($c->gerant_parts);
        $this->assertSame(100, $c->associes->first()->parts);
    }

    public function test_modification_remplace_les_associes(): void
    {
        $this->post(route('clients.store'), $this->fiche())->assertRedirect();
        $c = Client::sole();
        $f = $this->fiche(['nom' => 'Alpha Conseil SARL']);
        $f['associes'] = [['nom' => 'Nadia Gharbi', 'parts_de' => 61, 'parts_a' => 100]];

        $this->put(route('clients.update', $c), $f)->assertSessionHasNoErrors()->assertRedirect(route('clients.show', $c));

        $c->refresh();
        $this->assertSame('Alpha Conseil SARL', $c->nom);
        $this->assertSame(['Nadia Gharbi'], $c->associes->pluck('nom')->all());
    }

    public function test_suppression_du_client_et_de_ses_donnees(): void
    {
        $this->post(route('clients.store'), $this->fiche())->assertRedirect();
        $c = Client::sole();

        // Un collaborateur ne supprime pas un dossier entier ; le chef, si
        $this->delete(route('clients.destroy', $c))->assertSessionHas('err');
        $this->assertSame(1, Client::count());
        $this->actingAs(User::factory()->create(['role' => 'chef', 'status' => 'active', 'cabinet_id' => auth()->user()->cabinet_id]));
        $this->delete(route('clients.destroy', $c))->assertRedirect(route('clients.index'));

        $this->assertSame(0, Client::count());
        $this->assertSame(0, Echeance::withTrashed()->count());
        $this->assertDatabaseCount('associes', 0);
    }

    public function test_pieces_de_base_d_une_personne_physique(): void
    {
        $c = Client::create(['nom' => 'Ben Salah Karim', 'type_personne' => 'physique', 'forme' => 'Entreprise individuelle']);
        $this->assertSame(['Patente', 'Déclaration d’existence', 'Extrait RNE', 'Affiliation CNSS', 'Affiliation CNSS (travailleur indépendant)',
            'Déclaration d’investissement API', 'Code en douane'], array_keys($c->piecesDeBase()));
        $this->assertSame(['Patente', 'Déclaration d’existence', 'Extrait RNE'], $c->piecesRequises());

        // Les pièces conditionnelles deviennent requises quand la fiche l'indique
        $c->update(['matricule_independant' => '12345678-01', 'regime_export' => 'totale',
            'cadres_legaux' => [['cadre' => '1', 'organisme' => 'API', 'numero' => '2026-0042', 'date_declaration' => '2026-01-02', 'date_entree' => '2026-01-05']]]);
        $this->assertSame(['Patente', 'Déclaration d’existence', 'Extrait RNE', 'Affiliation CNSS (travailleur indépendant)', 'Déclaration d’investissement API', 'Code en douane'],
            $c->fresh()->piecesRequises());
        foreach (array_keys($c->piecesDeBase()) as $p) $this->assertContains($p, config('cabinet.GC'));     // catégories de la GED

        \App\Models\Document::create(['client_id' => $c->id, 'categorie' => 'Patente', 'nom' => 'patente.pdf', 'chemin' => 'x', 'taille' => 1, 'date' => now()]);
        $this->get(route('clients.show', [$c, 'tab' => 'documents']))->assertOk()->assertSee('1/6')->assertSee('Si applicable')->assertSee('si affilié comme employeur')
            ->assertDontSee('Statuts');
        $this->get(route('ged.index'))->assertOk()->assertSee('1/6');
    }

    public function test_pieces_de_base_d_une_personne_morale(): void
    {
        $c = Client::create(['nom' => 'Alpha SARL', 'type_personne' => 'morale', 'forme' => 'SARL']);
        $this->assertSame(['Statuts', 'Patente', 'Déclaration d’existence', 'Extrait RNE', 'Affiliation CNSS', 'Affiliation CNSS (travailleur indépendant)',
            'Déclaration du bénéficiaire effectif', 'Liste des associés', 'Déclaration d’investissement API', 'Fiche d’investissement BCT', 'Code en douane'], array_keys($c->piecesDeBase()));
        // Toujours requises : statuts, patente, déclaration d'existence, extrait RNE, bénéficiaire effectif, liste des associés
        $this->assertSame(['Statuts', 'Patente', 'Déclaration d’existence', 'Extrait RNE', 'Déclaration du bénéficiaire effectif', 'Liste des associés'], $c->piecesRequises());
        $this->get(route('clients.show', [$c, 'tab' => 'documents']))->assertOk()->assertSee('0/6')->assertSee('Statuts')->assertSee('Si applicable')
            ->assertSee('si la société est non résidente');
        $c->update(['residence' => 'residente']);
        $this->assertNotContains('Fiche d’investissement BCT', $c->fresh()->piecesRequises());

        // Pièces conditionnelles renseignées sur la fiche (fiche BCT : société non résidente)
        $c->update(['residence' => 'non_residente', 'matricule_cnss' => '123456-78', 'matricule_independant' => '87654321-01', 'regime_export' => 'partielle',
            'cadres_legaux' => [['cadre' => '1', 'organisme' => 'API', 'numero' => 'D-77']]]);
        $this->assertCount(11, $c->fresh()->piecesRequises());
        $this->assertContains('Fiche d’investissement BCT', $c->fresh()->piecesRequises());
        $this->get(route('clients.show', [$c, 'tab' => 'documents']))->assertOk()->assertSee('0/11')->assertDontSee('Si applicable');
    }

    public function test_identifiant_unique_d_un_associe_societe(): void
    {
        $fiche = $this->fiche();
        $fiche['associes'][] = ['nom' => 'STE Holding Beta', 'identifiant_unique' => '1805005M', 'nationalite' => 'Tunisienne', 'parts' => '', 'apport' => 'numeraire'];
        $fiche['associes'][] = ['nom' => 'PGAM Management', 'rcs' => '834 651 820 RCS Paris', 'nationalite' => 'Française', 'parts' => '', 'apport' => 'numeraire'];
        $this->post(route('clients.store'), $fiche)->assertSessionHasNoErrors();
        $c = Client::with('associes')->sole();
        $this->assertSame('1805005M', $c->associes->firstWhere('nom', 'STE Holding Beta')->identifiant_unique);
        $this->assertSame('834 651 820 RCS Paris', $c->associes->firstWhere('nom', 'PGAM Management')->rcs);
        $this->get(route('clients.show', $c))->assertOk()->assertSee('Identifiant unique 1805005M')->assertSee('RCS 834 651 820 RCS Paris');
        $this->get(route('clients.edit', $c))->assertOk()->assertSee('Identifiant unique')->assertSee('société étrangère');
        $lignes = collect(\App\Services\Exports\ListeAssocies::lignes($c));
        $ligne = $lignes->firstWhere('nom', 'STE HOLDING BETA');
        $this->assertSame(['STE', 'MF', '1805005M'], [$ligne['genre'], $ligne['type'], $ligne['numero']]);
        // Société étrangère : RCS, et « STE » même sans « STE » dans le nom
        $ligne = $lignes->firstWhere('nom', 'PGAM MANAGEMENT');
        $this->assertSame(['STE', 'RCS', '834 651 820 RCS Paris'], [$ligne['genre'], $ligne['type'], $ligne['numero']]);
    }

    public function test_liste_des_associes_generee_d_apres_la_fiche(): void
    {
        \Illuminate\Support\Facades\Storage::fake();
        $c = Client::create(['nom' => 'Image Media Production', 'type_personne' => 'morale', 'forme' => 'SARL', 'matricule_fiscal' => '1805005/M/A/M/000',
            'capital' => 24000, 'nb_parts' => 2400, 'valeur_nominale' => 10,
            'gerant_nom' => 'Ahmed Ghezal', 'gerant_civilite' => 'M', 'gerant_associe' => true, 'gerant_parts' => 240, 'gerant_apport' => 'numeraire',
            'gerant_cin' => '06809833', 'gerant_nationalite' => 'Tunisienne', 'gerant_naissance_date' => '1980-11-05']);
        $c->associes()->create(['civilite' => 'M', 'nom' => 'Wajdi Krifi', 'passeport' => '18DH54816', 'nationalite' => 'Française', 'naissance_date' => '1990-12-12', 'parts' => 1800, 'apport' => 'numeraire']);
        $c->associes()->create(['nom' => 'STE PGAM Management', 'identifiant_unique' => '834651820', 'parts_de' => 2041, 'parts_a' => 2400, 'apport' => 'nature', 'nationalite' => 'Française']);

        $l = \App\Services\Exports\ListeAssocies::lignes($c->fresh());
        $this->assertSame(['AHMED GHEZAL', 'WAJDI KRIFI', 'STE PGAM MANAGEMENT'], array_column($l, 'nom'));
        $this->assertSame(['MR', 'MR', 'STE'], array_column($l, 'genre'));
        $this->assertSame(['CIN', 'PASSEPORT', 'MF'], array_column($l, 'type'));
        $this->assertSame(['06809833', '18DH54816', '834651820'], array_column($l, 'numero'));     // identifiant unique de l'associé société
        $this->assertSame([[240, 0], [1800, 0], [0, 360]], array_map(fn ($x) => [$x['numeraire'], $x['nature']], $l));
        $this->assertSame('1805005M', \App\Services\Exports\ListeAssocies::identifiant($c));

        // Excel au modèle du cabinet
        $r = $this->get(route('clients.liste-associes', [$c, 'format' => 'xlsx']))->assertOk()->assertDownload('Liste des associes - Image Media Production.xlsx');
        $ws = \PhpOffice\PhpSpreadsheet\IOFactory::load($r->baseResponse->getFile()->getPathname())->getActiveSheet();
        $this->assertSame(['TABLEAU DES ASSOCIES/ACTIONNAIRES', '1805005M', 'IMAGE MEDIA PRODUCTION', 'NOM & PRENOM', 'WAJDI KRIFI', '18DH54816'],
            [$ws->getCell('A1')->getValue(), $ws->getCell('C3')->getValue(), $ws->getCell('D3')->getValue(), $ws->getCell('B7')->getValue(), $ws->getCell('B9')->getValue(), $ws->getCell('F9')->getValue()]);
        $this->assertEqualsWithDelta(0.75, $ws->getCell('I9')->getCalculatedValue(), 0.0001);
        $this->assertSame(2400, (int) $ws->getCell('L11')->getCalculatedValue());              // ligne des totaux
        $this->get(route('clients.liste-associes', [$c, 'format' => 'pdf']))->assertOk()->assertDownload('Liste des associes - Image Media Production.pdf');

        // Classement dans la GED, en Excel et en PDF ; une nouvelle génération remplace la précédente
        $this->post(route('clients.liste-associes.ged', $c))->assertSessionHas('ok');
        $this->post(route('clients.liste-associes.ged', $c))->assertSessionHas('ok', fn ($m) => str_contains($m, 'remplacée'));
        $docs = \App\Models\Document::where('client_id', $c->id)->where('categorie', 'Liste des associés')->get();
        $this->assertEqualsCanonicalizing(['xlsx', 'pdf'], $docs->map(fn ($d) => pathinfo($d->nom, PATHINFO_EXTENSION))->all());
        foreach ($docs as $d) \Illuminate\Support\Facades\Storage::assertExists($d->chemin);
        $this->assertStringStartsWith('%PDF', \Illuminate\Support\Facades\Storage::get($docs->firstWhere('mime', 'application/pdf')->chemin));
        $this->assertContains('Liste des associés', $c->fresh()->piecesRequises());
        $this->get(route('clients.show', [$c, 'tab' => 'documents']))->assertOk()->assertSee('Régénérer d’après la fiche');

        // Sans associé : rien n'est généré
        $vide = Client::create(['nom' => 'Beta SARL', 'type_personne' => 'morale', 'forme' => 'SARL']);
        $this->post(route('clients.liste-associes.ged', $vide))->assertSessionHas('err');
    }
}
