<?php

namespace Tests\Feature;

use App\Models\Cabinet;
use App\Models\Client;
use App\Models\Declaration;
use App\Models\Ecriture;
use App\Models\FactureRecue;
use App\Models\FactureVente;
use App\Models\MissionAudit;
use App\Models\NoteFrais;
use App\Models\User;
use App\Services\Compta;
use App\Services\ElFatoora\WebService;
use App\Services\Releves\LecteurReleve;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Correctifs de l'audit de sécurité et de logique métier (décembre 2026). */
class SecuriteAuditTest extends TestCase
{
    use RefreshDatabase;

    private Cabinet $cabinet;
    private User $chef;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cabinet = Cabinet::creer('Cabinet test');
        $this->chef = User::factory()->create(['cabinet_id' => $this->cabinet->id, 'role' => 'chef', 'status' => 'active']);
        $this->actingAs($this->chef);
        $this->client = Client::factory()->create();
        session(['dossier' => $this->client->id]);
    }

    private function collaborateur(array $champs = []): User
    {
        return User::factory()->create($champs + ['cabinet_id' => $this->cabinet->id, 'role' => 'collaborateur', 'status' => 'active']);
    }

    private function csv(string $contenu): UploadedFile
    {
        $chemin = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($chemin, $contenu);
        return new UploadedFile($chemin, 'f.csv', 'text/csv', null, true);
    }

    public function test_rapport_et_questionnaire_d_audit_sans_script(): void
    {
        $m = MissionAudit::create(['client_id' => $this->client->id, 'annee' => 2026, 'type' => 'Audit légal']);
        $this->post(route('audit.rapport', $m), ['html' => '<p>Opinion</p><img src=x onerror="alert(1)"><script>alert(2)</script>'])->assertSessionHas('ok');
        $html = $m->fresh()->rapport['html'];
        $this->assertStringContainsString('Opinion', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringNotContainsString('<script', $html);

        $this->post(route('audit.qci', $m), ['q' => ['1' => ['a' => "';alert(1);'", 'n' => 'note'], '2' => ['a' => 'N']]]);
        $this->assertSame(['', 'N'], [$m->fresh()->qci['1']['a'], $m->fresh()->qci['2']['a']]);
    }

    public function test_une_facture_d_achat_n_est_comptabilisee_qu_une_fois(): void
    {
        $f = FactureRecue::create(['client_id' => $this->client->id, 'date' => '2026-03-10', 'fournisseur' => 'STEG', 'ht' => 100, 'tva' => 19, 'timbre' => 1, 'compte' => '6062', 'statut' => 'prop']);
        $this->post(route('compta.factures.valider', $f))->assertSessionHas('ok');
        $this->post(route('compta.factures.valider', $f))->assertSessionHas('err');            // double clic
        $this->assertSame(1, Ecriture::where('source', 'fr:'.$f->id)->count());
        // Une facture comptabilisée ne se rejette pas (son écriture resterait orpheline)
        $this->post(route('compta.factures.rejeter', $f))->assertSessionHas('err');
        $this->assertSame('val', $f->fresh()->statut);
    }

    public function test_une_ecriture_desequilibree_ou_vide_est_refusee(): void
    {
        $this->expectException(\RuntimeException::class);
        Compta::passer($this->client->id, '2026-03-10', 'OD', 'Faux', [['compte' => '6061', 'debit' => 100], ['compte' => '401', 'credit' => 90]]);
    }

    public function test_le_meme_fichier_excel_n_est_pas_importe_deux_fois_sans_confirmation(): void
    {
        $f = "Date;N° facture;Fournisseur;Compte;HT;TVA;Timbre;TTC\n05/01/2026;F1;STEG;6061;100;19;1;120\n";
        $this->post(route('compta.import-excel'), ['journal' => 'ACH', 'type' => 'achat', 'fichier' => $this->csv($f)])->assertSessionHas('ok');
        $this->post(route('compta.import-excel'), ['journal' => 'ACH', 'type' => 'achat', 'fichier' => $this->csv($f)])->assertSessionHas('err', fn ($m) => str_contains($m, 'déjà été importé'));
        $this->assertSame(1, Ecriture::where('journal', 'ACH')->count());
        $this->post(route('compta.import-excel'), ['journal' => 'ACH', 'type' => 'achat', 'fichier' => $this->csv($f), 'forcer' => '1'])->assertSessionHas('ok');
        $this->assertSame(2, Ecriture::where('journal', 'ACH')->count());
    }

    public function test_droits_internes_au_cabinet(): void
    {
        $collab = $this->collaborateur();
        $this->actingAs($collab);
        // Suppression d'un dossier entier : chef seulement
        $this->delete(route('clients.destroy', $this->client))->assertSessionHas('err');
        $this->assertNotNull($this->client->fresh());
        // Notes de frais : pas celles d'un collègue, et pas de « remboursé » sans être chef
        $note = NoteFrais::create(['date' => '2026-03-01', 'description' => 'Taxi', 'montant' => 20, 'user_id' => $this->chef->id]);
        $this->delete(route('frais.destroy', $note))->assertForbidden();
        $this->patch(route('frais.toggle', $note))->assertForbidden();
        $this->assertFalse((bool) $note->fresh()->rembourse);
    }

    public function test_un_changement_de_mot_de_passe_deconnecte_les_autres_sessions(): void
    {
        $this->get(route('dashboard'))->assertOk();                                         // session marquée
        $this->chef->forceFill(['password' => 'NouveauMotDePasse1'])->save();                // changé ailleurs
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_url_el_fatoora_limitee_aux_hotes_ttn(): void
    {
        $this->assertTrue(WebService::urlAutorisee('https://elfatoora.tn/ElfatouraServices/EfactService'));
        $this->assertTrue(WebService::urlAutorisee('https://test.elfatoora.tn/x'));
        foreach (['http://elfatoora.tn/x', 'https://127.0.0.1/', 'https://169.254.169.254/latest', 'https://elfatoora.tn.evil.com/', 'https://elfatoora.tn:8443/', 'https://u:p@elfatoora.tn/'] as $u) {
            $this->assertFalse(WebService::urlAutorisee($u), $u);
        }
    }

    public function test_cellules_csv_neutralisees_et_montants_avec_signe_typographique(): void
    {
        $this->assertSame("\"'=HYPERLINK(\"\"x\"\")\"", csv_q('=HYPERLINK("x")'));
        $this->assertSame('"-12,500"', csv_q('-12,500'));
        $this->assertSame("\"'@SUM(A1)\"", csv_q('@SUM(A1)'));
        $this->assertSame(-500.0, LecteurReleve::montant("\u{2212}500,000"));
    }

    public function test_declaration_mensuelle_ventes_importees_fodec_et_credit_reporte(): void
    {
        $c = $this->client->id;
        // Facture de vente avec FODEC : TVA réelle sur HT + FODEC (1 010 × 19 % = 191,900)
        FactureVente::create(['client_id' => $c, 'date' => '2026-10-05', 'tiers' => 'Client A', 'ht' => 1000, 'fodec' => 10, 'tva_taux' => 19, 'tva' => 191.9, 'timbre' => 1, 'compte' => '7061', 'statut' => 'val']);
        // Ventes passées hors facture (import Excel) : comptées en plus
        Compta::passer($c, '2026-10-20', 'VTE', 'Ventes importées', [['compte' => '411', 'debit' => 595], ['compte' => '7061', 'credit' => 500], ['compte' => '4367', 'credit' => 95]], 'imp:x:1');
        // Achat passé hors facture reçue : TVA déductible reprise
        Compta::passer($c, '2026-10-21', 'ACH', 'Achat importé', [['compte' => '6061', 'debit' => 200], ['compte' => '4366', 'debit' => 38], ['compte' => '401', 'credit' => 238]], 'imp:x:2');
        // Crédit de TVA d'août, septembre jamais établi : le crédit n'est pas perdu
        Declaration::create(['client_id' => $c, 'type' => 'men', 'periode' => '2026-08', 'statut' => 'deposee', 'annexes' => [], 'champs' => ['tvd_al' => ['b' => 263.158, 'm' => 50]]]);

        $this->post(route('declarations.prefill'), ['type' => 'men', 'periode' => '2026-10'])->assertSessionHas('ok');
        $f = Declaration::where(['type' => 'men', 'periode' => '2026-10'])->sole()->champs;
        $this->assertEqualsWithDelta(1510, $f['tva19']['b'], 0.001);                         // 1 010 (facture) + 500 (import)
        $this->assertEqualsWithDelta(10, $f['au1a']['m'] ?? $f['au1a']['b'] * 0.01, 0.001); // FODEC en rubrique 1
        $this->assertEqualsWithDelta(38, $f['tvd_al']['m'], 0.001);
        $this->assertEquals(50, $f['tva_prec']['m']);
    }
}
