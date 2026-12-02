<?php

namespace Tests\Feature;

use App\Models\Cabinet;
use App\Models\Client;
use App\Models\Compte;
use App\Models\Ecriture;
use App\Models\Releve;
use App\Models\User;
use App\Services\Compta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Grand livre avec à-nouveaux, import du relevé dans un journal de banque et un mois, code et libellé des journaux,
 * import Excel dans les journaux, import du plan comptable du dossier.
 */
class RemarquesComptaTest extends TestCase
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
        $this->client = Client::factory()->create();
        session(['dossier' => $this->client->id]);
    }

    private function csv(string $nom, string $contenu): UploadedFile
    {
        $chemin = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($chemin, $contenu);
        return new UploadedFile($chemin, $nom, 'text/csv', null, true);
    }

    public function test_grand_livre_affiche_les_a_nouveaux(): void
    {
        Compta::passer($this->client->id, '2025-12-31', 'AN', 'Balance 2025 reprise', [
            ['compte' => '532', 'debit' => 5000, 'credit' => 0], ['compte' => '101', 'debit' => 0, 'credit' => 5000]], 'bal:2025');
        Compta::passer($this->client->id, '2026-02-10', 'BQ', 'Frais bancaires', [
            ['compte' => '6278', 'debit' => 20, 'credit' => 0], ['compte' => '532', 'debit' => 0, 'credit' => 20]]);

        $this->get(route('compta.index', ['tab' => 'gl', 'annee' => 2026, 'compte' => '532']))->assertOk()
            ->assertSee('À-nouveaux — solde d’ouverture au 01/01/2026')
            ->assertViewHas('mouvements', fn ($m) => $m->count() === 2 && ($m->first()->an ?? false) && (float) $m->first()->debit === 5000.0 && $m->last()->journal === 'BQ');
        // Vue des seules lignes lettrées : pas d'à-nouveaux
        $this->get(route('compta.index', ['tab' => 'gl', 'annee' => 2026, 'compte' => '532', 'lettrage' => 'oui']))->assertDontSee('solde d’ouverture au 01/01/2026');
    }

    public function test_grand_livre_de_tous_les_comptes_ou_d_une_plage(): void
    {
        Compta::passer($this->client->id, '2026-01-05', 'ACH', 'Facture STEG', [
            ['compte' => '6061', 'debit' => 100, 'credit' => 0], ['compte' => '4366', 'debit' => 19, 'credit' => 0], ['compte' => '401001', 'debit' => 0, 'credit' => 119]]);
        Compta::passer($this->client->id, '2026-02-10', 'BQ', 'Règlement STEG', [
            ['compte' => '401001', 'debit' => 119, 'credit' => 0], ['compte' => '532', 'debit' => 0, 'credit' => 119]]);
        $comptes = fn ($p) => $this->get(route('compta.index', ['tab' => 'gl', 'annee' => 2026] + $p))->assertOk()->viewData('mouvements')->pluck('compte')->map(fn ($c) => (string) $c)->unique()->values()->all();

        // Par défaut : tout le grand livre, dans l'ordre du plan
        $this->assertSame(['401001', '4366', '532', '6061'], $comptes([]));
        $this->get(route('compta.index', ['tab' => 'gl', 'annee' => 2026]))->assertSee('Tous les comptes')->assertSee('Total 401001')->assertSee('Total général · 4 compte(s)');
        // Du compte … au compte … (bornes comprenant leurs sous-comptes)
        $this->assertSame(['401001', '4366'], $comptes(['du' => '401', 'au' => '4366']));
        $this->assertSame(['532', '6061'], $comptes(['du' => '5']));
        $this->assertSame(['401001', '4366', '532'], $comptes(['au' => '532']));
        $this->assertSame(['401001', '4366'], $comptes(['du' => '4366', 'au' => '401']));   // bornes inversées
        $this->assertSame(['401001'], $comptes(['du' => '401', 'au' => '401']));
        // Solde du compte 401001 : facture puis règlement, soldé
        $this->get(route('compta.index', ['tab' => 'gl', 'annee' => 2026, 'du' => '401', 'au' => '401']))->assertSee('Du compte', false)->assertSee('Compte 401 seul, pour le lettrer');
    }

    public function test_import_du_releve_dans_un_journal_de_banque_et_un_mois(): void
    {
        $this->post(route('compta.journaux'), ['code' => 'BQ2', 'libelle' => 'Banque BIAT', 'compte' => '5322'])->assertSessionHas('ok');
        $this->assertArrayHasKey('BQ2', Ecriture::journauxBanque($this->client->id));
        $this->assertArrayNotHasKey('CAI', Ecriture::journauxBanque($this->client->id));

        $f = $this->csv('releve.csv', "Date;Libellé;Débit;Crédit\n05/03/2026;FRAIS TENUE DE COMPTE;12,500;\n02/04/2026;VIREMENT RECU ALPHA;;300,000\n");
        $this->post(route('compta.releves.importer'), ['fichier' => $f])->assertSessionHasErrors(['journal', 'mois']);
        $this->post(route('compta.releves.importer'), ['fichier' => $f, 'journal' => 'CAI', 'mois' => '2026-03'])->assertSessionHasErrors('journal');
        $this->post(route('compta.releves.importer'), ['fichier' => $f, 'journal' => 'BQ2', 'mois' => '2026-03'])
            ->assertSessionHas('ok', fn ($m) => str_contains($m, 'journal BQ2') && str_contains($m, '1 opération(s) datée(s) hors'));
        $releve = Releve::firstOrFail();
        $this->assertSame(['BQ2', '2026-03', '5322'], [$releve->journal, $releve->mois, $releve->compte_banque]);

        $this->post(route('compta.releves.lignes'), ['action' => 'comptabiliser_tout', 'releve' => $releve->id])->assertSessionHas('ok');
        $this->assertSame(2, Ecriture::where('journal', 'BQ2')->count());
        $this->assertSame(0, Ecriture::where('journal', 'BQ')->count());
        $this->assertTrue(Ecriture::where('journal', 'BQ2')->first()->lignes->pluck('compte')->contains('5322'));
    }

    public function test_code_et_libelle_des_journaux(): void
    {
        $this->post(route('compta.journaux'), ['code' => 'BQ2', 'libelle' => 'Banque BIAT', 'compte' => '5322']);
        Compta::passer($this->client->id, '2026-03-10', 'BQ2', 'Remise', [['compte' => '5322', 'debit' => 100, 'credit' => 0], ['compte' => '411', 'debit' => 0, 'credit' => 100]]);

        $this->post(route('compta.journaux'), ['codes' => ['BQ2' => 'bna'], 'libelles' => ['BQ2' => 'Banque BNA', 'ACH' => 'Achats locaux', 'VTE' => ''], 'comptes' => ['BQ2' => '5321']])
            ->assertSessionHas('ok');
        $j = Ecriture::journaux($this->client->id);
        $this->assertSame('Banque BNA', $j['BNA']);
        $this->assertArrayNotHasKey('BQ2', $j);
        $this->assertSame('Achats locaux', $j['ACH']);
        $this->assertSame('Ventes', $j['VTE']);
        $this->assertSame('5321', Ecriture::comptesJournaux($this->client->id)['BNA']);
        $this->assertSame(1, Ecriture::where('journal', 'BNA')->count());
        $this->assertSame('00000002', Ecriture::prochainNumero($this->client->id, 'BNA'));

        // Code déjà pris, code standard non modifiable
        $this->post(route('compta.journaux'), ['codes' => ['BNA' => 'OD'], 'libelles' => ['OD' => 'Opérations diverses']])->assertSessionHas('err');
        $this->post(route('compta.journaux'), ['codes' => ['ACH' => 'ACX'], 'libelles' => ['OD' => 'Opérations diverses']]);
        $this->assertArrayHasKey('ACH', Ecriture::journaux($this->client->id));
        $this->assertArrayNotHasKey('ACX', Ecriture::journaux($this->client->id));
    }

    public function test_import_excel_achats_ventes_caisse_libre_et_paie(): void
    {
        $achats = $this->csv('achats.csv', "Date;N° facture;Fournisseur;Compte;HT;TVA;Timbre;TTC\n05/01/2026;F1;STEG;6061;1000,000;190,000;1,000;1191,000\n06/01/2026;F2;SONEDE;6061;100;19;1;120\nTotal;;;;1100;209;2;1311\n");
        $this->post(route('compta.import-excel'), ['journal' => 'ACH', 'type' => 'achat', 'fichier' => $achats])->assertSessionHas('ok');
        $e = Ecriture::where('journal', 'ACH')->where('reference', 'F1')->firstOrFail();
        $this->assertEqualsCanonicalizing(['6061' => 1000.0, '4366' => 190.0, '6654' => 1.0], $e->lignes->where('debit', '>', 0)->mapWithKeys(fn ($l) => [$l->compte => (float) $l->debit])->all());
        $this->assertSame(1191.0, (float) $e->lignes->firstWhere('compte', '401')->credit);
        $this->assertSame(2, Ecriture::where('journal', 'ACH')->count());       // ligne de total ignorée

        $ventes = $this->csv('ventes.csv', "Date;Facture;Client;HT;TVA;Timbre;TTC\n10/01/2026;FV1;Alpha;2000;380;1;2381\n");
        $this->post(route('compta.import-excel'), ['journal' => 'VTE', 'type' => 'vente', 'fichier' => $ventes])->assertSessionHas('ok');
        $v = Ecriture::where('journal', 'VTE')->firstOrFail();
        $this->assertSame(2381.0, (float) $v->lignes->firstWhere('compte', '411')->debit);
        $this->assertSame(2000.0, (float) $v->lignes->firstWhere('compte', '705')->credit);

        $caisse = $this->csv('caisse.csv', "Date;Libellé;Compte;Recette;Dépense\n03/01/2026;Retrait banque;58;500;\n04/01/2026;Fournitures;6064;;45,5\n");
        $this->post(route('compta.import-excel'), ['journal' => 'CAI', 'type' => 'caisse', 'fichier' => $caisse])->assertSessionHas('ok');
        $this->assertSame(2, Ecriture::where('journal', 'CAI')->count());
        $this->assertSame(45.5, (float) Ecriture::where('journal', 'CAI')->where('libelle', 'Fournitures')->first()->lignes->firstWhere('compte', '541')->credit);

        $od = $this->csv('od.csv', "Date;N° pièce;Compte;Libellé;Débit;Crédit\n31/12/2026;1;6811;Dotations;1200;\n;1;2815;Dotations;;1200\n31/12/2026;2;6278;Frais;10;\n31/12/2026;2;532;Frais;;10\n");
        $this->post(route('compta.import-excel'), ['journal' => 'AMO', 'type' => 'libre', 'fichier' => $od])->assertSessionHas('ok');
        $this->assertSame(2, Ecriture::where('journal', 'AMO')->count());
        $this->assertSame('2026-12-31', Ecriture::where('journal', 'AMO')->first()->date->format('Y-m-d'));

        $paie = $this->csv('paie.csv', "Nom;Salaire brut;CNSS salariale;IRPP;CSS;Net à payer;CNSS patronale\nA;1500;138,450;120;13,615;1227,935;248,85\nB;1000;92,3;50;9,077;848,623;165,9\n");
        $this->post(route('compta.import-excel'), ['journal' => 'PAI', 'type' => 'paie', 'fichier' => $paie])->assertSessionHas('err', fn ($m) => str_contains($m, 'date'));
        $this->post(route('compta.import-excel'), ['journal' => 'PAI', 'type' => 'paie', 'date' => '2026-01-31', 'fichier' => $paie])->assertSessionHas('ok');
        $p = Ecriture::where('journal', 'PAI')->firstOrFail();
        $this->assertSame(2500.0, (float) $p->lignes->firstWhere('compte', '640')->debit);
        $this->assertSame(2076.558, (float) $p->lignes->firstWhere('compte', '425')->credit);
        $this->assertEqualsWithDelta((float) $p->lignes->sum('debit'), (float) $p->lignes->sum('credit'), 0.0005);

        // Lots : une écriture importée apparaît dans le journal par lot
        $this->get(route('compta.index', ['tab' => 'jnl', 'vue' => 'lots', 'annee' => 2026]))->assertOk()->assertSee('Import Excel du');
    }

    public function test_import_excel_refuse_tout_le_fichier_en_cas_d_erreur(): void
    {
        Compta::$controleComptes = true;
        $od = $this->csv('od.csv', "Date;N° pièce;Compte;Libellé;Débit;Crédit\n31/12/2026;1;6811;Dotations;1200;\n31/12/2026;1;2815;Dotations;;1200\n31/12/2026;2;6278;Frais;10;\n31/12/2026;2;532;Frais;;9\n");
        $this->post(route('compta.import-excel'), ['journal' => 'OD', 'type' => 'libre', 'fichier' => $od])->assertSessionHas('err', fn ($m) => str_contains($m, 'déséquilibrée'));
        $this->assertSame(0, Ecriture::count());

        $inconnu = $this->csv('od.csv', "Date;Compte;Libellé;Débit;Crédit\n31/12/2026;999999;X;10;\n31/12/2026;532;X;;10\n");
        $this->post(route('compta.import-excel'), ['journal' => 'OD', 'type' => 'libre', 'fichier' => $inconnu])->assertSessionHas('err', fn ($m) => str_contains($m, '999999'));
        $this->assertSame(0, Ecriture::count());

        $this->get(route('compta.import-excel.modele', 'achat'))->assertOk()->assertSee('Fournisseur');
    }

    public function test_modeles_d_import_excel_du_parametrage(): void
    {
        // Colonnes repérées par leur lettre, en-tête ligne 3 (titre au-dessus), colonnes non reconnues automatiquement
        $this->post(route('compta.modeles-import.store'), ['nom' => 'Ventes logiciel', 'type' => 'vente', 'journal' => 'VTE', 'ligne_entete' => 3, 'par_entete' => '0',
            'colonnes' => ['date' => 'b', 'reference' => 'A', 'tiers' => 'C', 'ht' => 'E', 'tva' => 'F', 'ttc' => 'G']])->assertSessionHas('ok');
        $m = \App\Models\ModeleImport::firstOrFail();
        $this->assertSame(['date' => 'B', 'reference' => 'A', 'tiers' => 'C', 'ht' => 'E', 'tva' => 'F', 'ttc' => 'G'], $m->colonnes);

        $f = $this->csv('ventes.csv', "Export caisse\n\nPièce;Jour;Acheteur;Divers;Base;Taxe;Somme\nV1;12/01/2026;Alpha;x;100;19;119\nV2;13/01/2026;Beta;;200;38;238\n");
        $this->post(route('compta.import-excel'), ['journal' => 'VTE', 'type' => 'libre', 'fichier' => $f])->assertSessionHas('err');   // sans modèle : en-tête non reconnu
        $this->post(route('compta.import-excel'), ['journal' => 'VTE', 'modele' => $m->id, 'fichier' => $f])->assertSessionHas('ok');
        $e = Ecriture::where('journal', 'VTE')->where('reference', 'V2')->firstOrFail();
        $this->assertSame('2026-01-13', $e->date->format('Y-m-d'));
        $this->assertSame(238.0, (float) $e->lignes->firstWhere('compte', '411')->debit);
        $this->assertSame(2, Ecriture::where('journal', 'VTE')->count());

        // Colonnes repérées par le texte de l'en-tête
        $this->post(route('compta.modeles-import.store'), ['nom' => 'Caisse', 'type' => 'caisse', 'ligne_entete' => 1, 'par_entete' => '1',
            'colonnes' => ['date' => 'Jour', 'compte' => 'Imput.', 'montant' => 'Mouvement']])->assertSessionHas('ok');
        $c = \App\Models\ModeleImport::where('nom', 'Caisse')->firstOrFail();
        $f = $this->csv('caisse.csv', "Jour;Imput.;Mouvement\n03/01/2026;58;500\n04/01/2026;6064;-45,5\n");
        $this->post(route('compta.import-excel'), ['journal' => 'CAI', 'modele' => $c->id, 'fichier' => $f])->assertSessionHas('ok');
        $this->assertSame(2, Ecriture::where('journal', 'CAI')->count());
        $f = $this->csv('caisse.csv', "Date;Compte;Montant\n03/01/2026;58;500\n");
        $this->post(route('compta.import-excel'), ['journal' => 'CAI', 'modele' => $c->id, 'fichier' => $f])->assertSessionHas('err', fn ($e) => str_contains($e, 'introuvable'));

        // Contrôles : colonne indispensable, lettre invalide
        $this->post(route('compta.modeles-import.store'), ['nom' => 'X', 'type' => 'libre', 'ligne_entete' => 1, 'colonnes' => ['date' => 'A', 'compte' => 'B']])->assertSessionHasErrors('colonnes');
        $this->post(route('compta.modeles-import.store'), ['nom' => 'X', 'type' => 'libre', 'ligne_entete' => 1, 'colonnes' => ['date' => 'A1', 'compte' => 'B', 'debit' => 'C']])->assertSessionHasErrors('colonnes.date');

        // Paramétrage : la carte liste les modèles ; un autre dossier n'y a pas accès
        $this->get(route('compta.index', ['tab' => 'param']))->assertOk()->assertSee('Modèles d’import Excel')->assertSee('Ventes logiciel');
        $autre = Client::factory()->create();
        session(['dossier' => $autre->id]);
        $this->delete(route('compta.modeles-import.destroy', $m))->assertNotFound();
        $this->post(route('compta.import-excel'), ['journal' => 'VTE', 'modele' => $m->id, 'fichier' => $this->csv('v.csv', "a\n")])->assertSessionHas('err', fn ($e) => str_contains($e, 'introuvable'));
        session(['dossier' => $this->client->id]);
        $this->delete(route('compta.modeles-import.destroy', $m))->assertSessionHas('ok');
        $this->assertSame(1, \App\Models\ModeleImport::count());
    }

    public function test_import_du_plan_comptable_du_dossier(): void
    {
        $autre = Client::factory()->create();
        $commun = Compta::plan()['401'] ?? null;
        $f = $this->csv('plan.csv', "N° compte;Intitulé du compte\n401001;Fournisseur STEG\n401 002;Fournisseur SONEDE\n401;".$commun."\n411;Clients du dossier\nTOTAL;\n");
        $this->post(route('compta.plan.importer'), ['fichier' => $f])->assertSessionHas('ok', fn ($m) => str_contains($m, '3 ajouté(s)') && str_contains($m, '1 déjà présent'));

        $this->assertSame('Fournisseur STEG', Compta::plan()['401001']);
        $this->assertSame('Fournisseur SONEDE', Compta::plan()['401002']);
        $this->assertSame('Clients du dossier', Compta::plan()['411']);         // intitulé propre au dossier
        $this->assertArrayNotHasKey('401001', Compta::plan($autre->id));        // pas dans un autre dossier
        $this->assertNotSame('Clients du dossier', Compta::plan($autre->id)['411']);
        $this->assertSame(3, Compte::where('client_id', $this->client->id)->count());

        // Le compte importé est utilisable dans le dossier
        Compta::passer($this->client->id, '2026-01-05', 'OD', 'Test', [['compte' => '401001', 'debit' => 10, 'credit' => 0], ['compte' => '532', 'debit' => 0, 'credit' => 10]]);
        $this->get(route('compta.index', ['tab' => 'plan']))->assertOk()->assertSee('Fournisseur STEG')->assertSee('Importer un plan comptable');

        // Retrait : les comptes utilisés restent
        $this->post(route('compta.plan.retirer'))->assertSessionHas('ok');
        $this->assertSame(['401001'], Compte::where('client_id', $this->client->id)->pluck('numero')->all());
    }

    public function test_saisie_par_piece_recherche_et_reference(): void
    {
        $this->get(route('compta.piece'))->assertOk()->assertSee('compteTouche', false)->assertSee("\$watch('ref'", false);
    }
}
