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

    public function test_import_excel_factures_comptes_ht_tva_fodec_timbre_demandes(): void
    {
        foreach (['60612' => 'Achats 19 %', '6058' => 'FODEC', '43661' => 'TVA déductible', '66541' => 'Timbre'] as $n => $l) Compte::create(['numero' => $n, 'libelle' => $l, 'client_id' => $this->client->id]);
        $f = $this->csv('achats.csv', "Date;N° facture;Fournisseur;HT;FODEC;TVA;Timbre;TTC\n05/01/2026;F1;STEG;1000;10;191,900;1;1202,900\n");

        // Montant de FODEC sans compte : refusé
        $this->post(route('compta.import-excel'), ['journal' => 'ACH', 'type' => 'achat', 'fichier' => $f, 'comptes' => ['ht' => '60612']])
            ->assertSessionHas('err', fn ($m) => str_contains($m, 'FODEC'));
        $this->assertSame(0, Ecriture::where('journal', 'ACH')->count());

        $this->post(route('compta.import-excel'), ['journal' => 'ACH', 'type' => 'achat', 'fichier' => $f,
            'comptes' => ['ht' => '60612', 'tva' => '43661', 'fodec' => '6058', 'timbre' => '66541']])->assertSessionHas('ok');
        $e = Ecriture::where('journal', 'ACH')->where('reference', 'F1')->firstOrFail();
        $this->assertEqualsCanonicalizing(['60612' => 1000.0, '6058' => 10.0, '43661' => 191.9, '66541' => 1.0],
            $e->lignes->where('debit', '>', 0)->mapWithKeys(fn ($l) => [$l->compte => (float) $l->debit])->all());
        $this->assertSame(1202.9, (float) $e->lignes->firstWhere('compte', '401')->credit);
        // Comptes retenus pour le prochain import du dossier
        $this->assertSame('6058', \App\Services\ImportJournal::comptesFactures($this->client->id, 'achat')['fodec']);
        $this->assertSame('4367', \App\Services\ImportJournal::comptesFactures($this->client->id, 'vente')['tva']);

        $this->post(route('compta.import-excel'), ['journal' => 'ACH', 'type' => 'achat', 'fichier' => $f, 'comptes' => ['tva' => '43A']])
            ->assertSessionHasErrors('comptes.tva');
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

    public function test_modele_d_import_avec_colonnes_ventilees_et_comptes(): void
    {
        foreach (['60611' => 'Achats 7 %', '60612' => 'Achats 19 %', '6058' => 'FODEC', '4353' => 'Retenue à la source'] as $n => $l) Compte::create(['numero' => $n, 'libelle' => $l, 'client_id' => $this->client->id]);
        $this->post(route('compta.modeles-import.store'), ['nom' => 'Achats ventilés', 'type' => 'achat', 'ligne_entete' => 1, 'par_entete' => '1',
            'colonnes' => ['date' => 'Date', 'reference' => 'Facture', 'tiers' => 'Fournisseur', 'ttc' => 'TTC', 'ht' => 'ignoré'],
            'ventilation' => [
                ['libelle' => 'HT 7 %', 'colonne' => 'HT 7%', 'compte' => '60611', 'sens' => 'debit'],
                ['libelle' => 'TVA 7 %', 'colonne' => 'TVA 7%', 'compte' => '4366', 'sens' => 'debit'],
                ['libelle' => 'HT 19 %', 'colonne' => 'HT 19%', 'compte' => '60612', 'sens' => 'debit'],
                ['libelle' => 'TVA 19 %', 'colonne' => 'TVA 19%', 'compte' => '4366', 'sens' => 'debit'],
                ['libelle' => 'FODEC', 'colonne' => 'FODEC', 'compte' => '6058', 'sens' => 'debit'],
                ['libelle' => 'Retenue', 'colonne' => 'RS', 'compte' => '4353', 'sens' => 'credit'],
                ['libelle' => '', 'colonne' => '', 'compte' => ''],                       // ligne vide ignorée
            ]])->assertSessionHas('ok');
        $m = \App\Models\ModeleImport::firstOrFail();
        $this->assertCount(6, $m->ventilation());
        $this->assertArrayNotHasKey('ht', $m->colonnes);                                 // remplacé par les colonnes ventilées

        $f = $this->csv('achats.csv', "Date;Facture;Fournisseur;HT 7%;TVA 7%;HT 19%;TVA 19%;FODEC;RS;TTC\n"
            ."05/01/2026;F1;Alpha;100;7;200;38;3;15;348\n06/01/2026;F2;Beta;;;50;9,5;;;59,5\n");
        $this->post(route('compta.import-excel'), ['journal' => 'ACH', 'modele' => $m->id, 'fichier' => $f])->assertSessionHas('ok');
        $e = Ecriture::where('reference', 'F1')->firstOrFail();
        $l = $e->lignes->mapWithKeys(fn ($x) => [$x->compte => [(float) $x->debit, (float) $x->credit]])->all();
        $this->assertSame([100.0, 0.0], $l['60611']);
        $this->assertSame(45.0, (float) $e->lignes->where('compte', '4366')->sum('debit'));   // TVA 7 % et 19 % : deux lignes au même compte
        $this->assertSame([3.0, 0.0], $l['6058']);
        $this->assertSame([0.0, 15.0], $l['4353']);
        $this->assertSame([0.0, 333.0], $l['401']);                                      // 348 TTC − 15 de retenue
        $this->assertSame(2, $e->lignes->where('compte', '4366')->count());
        $this->assertSame(59.5, (float) Ecriture::where('reference', 'F2')->firstOrFail()->lignes->firstWhere('compte', '401')->credit);

        // TTC différent de la somme des colonnes : tout le fichier est refusé
        $f = $this->csv('achats.csv', "Date;Facture;Fournisseur;HT 7%;TVA 7%;HT 19%;TVA 19%;FODEC;RS;TTC\n07/01/2026;F3;Alpha;100;7;;;;;110\n");
        $this->post(route('compta.import-excel'), ['journal' => 'ACH', 'modele' => $m->id, 'fichier' => $f])->assertSessionHas('err', fn ($x) => str_contains($x, 'TTC'));
        $this->assertSame(0, Ecriture::where('reference', 'F3')->count());

        // Compte manquant sur une colonne ventilée : refusé
        $this->post(route('compta.modeles-import.store'), ['nom' => 'X', 'type' => 'vente', 'ligne_entete' => 1, 'colonnes' => ['date' => 'A'],
            'ventilation' => [['libelle' => 'FODEC', 'colonne' => 'B', 'compte' => '', 'sens' => 'credit']]])->assertSessionHasErrors('ventilation.0.compte');
        $this->get(route('compta.index', ['tab' => 'param']))->assertOk()->assertSee('Colonnes ventilées')->assertSee('HT en suspension');
    }

    public function test_un_compte_absent_du_plan_est_refuse_dans_le_parametrage(): void
    {
        Compta::$controleComptes = true;
        $this->assertNotEmpty(Compta::comptesInexistants(['999991']));
        // Journal ajouté avec un compte associé inexistant : refusé, rien n'est créé
        $this->post(route('compta.journaux'), ['code' => 'BQ9', 'libelle' => 'Banque test', 'compte' => '999991'])->assertSessionHas('err', fn ($m) => str_contains($m, '999991'));
        $this->assertArrayNotHasKey('BQ9', Ecriture::journaux($this->client->id));
        // Modèle de saisie libre et colonnes ventilées d'un modèle d'import : refusés
        $this->post(route('compta.modeles.store'), ['type' => 'achat', 'nom' => 'X', 'comptes' => [['compte' => '999991', 'tva_taux' => 19]]])->assertSessionHas('err', fn ($m) => str_contains($m, '999991'));
        $this->post(route('compta.modeles-import.store'), ['nom' => 'X', 'type' => 'achat', 'ligne_entete' => 1, 'colonnes' => ['date' => 'A'],
            'ventilation' => [['libelle' => 'HT', 'colonne' => 'B', 'compte' => '999991', 'sens' => 'debit']]])->assertSessionHas('err', fn ($m) => str_contains($m, '999991'));
        $this->assertSame(0, \App\Models\ModeleImport::count());
        // Une fois le compte créé (fenêtre « créer le compte »), il passe
        $this->postJson(route('compta.comptes.store'), ['numero' => '999991', 'libelle' => 'Compte test'])->assertCreated();
        $this->post(route('compta.journaux'), ['code' => 'BQ9', 'libelle' => 'Banque test', 'compte' => '999991'])->assertSessionHas('ok');
        // Les pages fournissent le plan au contrôle des champs de compte
        $this->get(route('compta.balance-n1'))->assertOk()->assertSee('window.PLAN', false);
    }

    public function test_grand_livre_general_imprimable_et_exportable_pdf_excel_word(): void
    {
        Compta::passer($this->client->id, '2026-01-05', 'ACH', 'Facture STEG & co', [
            ['compte' => '6061', 'debit' => 100, 'credit' => 0], ['compte' => '4366', 'debit' => 19, 'credit' => 0], ['compte' => '401', 'debit' => 0, 'credit' => 119]]);
        $p = ['annee' => 2026, 'du' => '4', 'au' => '4'];

        $this->get(route('compta.index', ['tab' => 'gl'] + $p))->assertSee(route('compta.grand-livre-general', ['format' => 'xlsx'] + $p));
        $this->get(route('compta.grand-livre-general', ['format' => 'imprimer'] + $p))->assertOk()
            ->assertSee('GRAND LIVRE GÉNÉRAL 2026')->assertSee('Comptes commençant par 4')->assertSee('Total 4366')->assertDontSee('Total 6061')->assertSee('TOTAL GÉNÉRAL (2 comptes)');

        $x = $this->get(route('compta.grand-livre-general', ['format' => 'xlsx'] + $p))->assertOk()->assertDownload(\App\Services\Exports\GrandLivreGeneral::nom($this->client, 2026, 'xlsx'));
        $ws = \PhpOffice\PhpSpreadsheet\IOFactory::load($x->baseResponse->getFile()->getPathname())->getActiveSheet();
        $valeurs = collect($ws->toArray(null, false, false))->flatten()->filter()->map(fn ($v) => (string) $v);
        $this->assertTrue($valeurs->contains('Total 4366') && $valeurs->contains('Facture STEG & co') && ! $valeurs->contains('Total 6061'));

        $d = $this->get(route('compta.grand-livre-general', ['format' => 'docx'] + $p))->assertOk();
        $zip = new \ZipArchive(); $zip->open($d->baseResponse->getFile()->getPathname());
        $xml = $zip->getFromName('word/document.xml'); $zip->close();
        $this->assertStringContainsString('Facture STEG &amp; co', $xml);
        $this->assertStringContainsString('Total 401', $xml);

        $pdf = $this->get(route('compta.grand-livre-general', ['format' => 'pdf'] + $p))->assertOk();
        $contenu = file_get_contents($pdf->baseResponse->getFile()->getPathname());
        $this->assertStringStartsWith('%PDF', $contenu);
        $this->assertStringContainsString('(Total 4366)', $contenu);
        $this->assertStringContainsString('(Facture STEG & co)', $contenu);
        $this->assertStringContainsString(iconv('UTF-8', 'Windows-1252', '(GRAND LIVRE GÉNÉRAL 2026)'), $contenu);
    }

    public function test_dans_l_exercice_n_seules_les_ecritures_de_n_sont_saisies(): void
    {
        $piece = fn ($date) => ['date' => $date, 'journal' => 'OD', 'libelle' => 'Frais', 'lignes' => [
            ['compte' => '6278', 'debit' => 10, 'credit' => 0], ['compte' => '532', 'debit' => 0, 'credit' => 10]]];

        // Exercice 2025 choisi en haut de la Comptabilité : une pièce de 2026 est refusée, une de 2025 acceptée
        $this->get(route('compta.index', ['tab' => 'jnl', 'annee' => 2025]))->assertOk();
        $this->assertSame(2025, \App\Support\Exercice::courant($this->client->id));
        $this->post(route('compta.piece.store'), $piece('2026-01-15'))->assertSessionHasErrors(['date' => \App\Support\Exercice::message(2025, 2026)]);
        $this->assertSame(0, Ecriture::count());
        $this->post(route('compta.piece.store'), $piece('2025-06-30'));
        $this->assertSame(1, Ecriture::whereYear('date', 2025)->count());
        $this->get(route('compta.piece'))->assertSee('Exercice 2025')->assertSee('max="2025-12-31"', false);

        // Import Excel : une ligne hors exercice refuse tout le fichier
        $od = $this->csv('od.csv', "Date;N° pièce;Compte;Libellé;Débit;Crédit\n31/12/2025;1;6811;Dot;100;\n31/12/2025;1;2815;Dot;;100\n02/01/2026;2;6278;Frais;5;\n02/01/2026;2;532;Frais;;5\n");
        $this->post(route('compta.import-excel'), ['journal' => 'OD', 'type' => 'libre', 'fichier' => $od])->assertSessionHas('err', fn ($m) => str_contains($m, 'Exercice 2025'));
        $this->assertSame(1, Ecriture::count());

        // Modification d'une écriture vers une autre année : refusée
        $e = Ecriture::firstOrFail();
        $this->put(route('compta.piece.update', $e), $piece('2026-02-01'))->assertSessionHasErrors('date');
        $this->assertSame('2025-06-30', $e->fresh()->date->format('Y-m-d'));

        // Exercice 2026 : la pièce de 2026 passe ; les traitements automatiques ne sont pas concernés
        $this->get(route('compta.index', ['annee' => 2026]))->assertOk();
        $this->post(route('compta.piece.store'), $piece('2026-01-15'));
        $this->assertSame(1, Ecriture::whereYear('date', 2026)->count());
        Compta::passer($this->client->id, '2024-12-31', 'OD', 'Hors requête de saisie', $piece('')['lignes']);
        $this->assertSame(3, Ecriture::count());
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
