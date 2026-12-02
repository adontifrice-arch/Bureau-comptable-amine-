<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Fiche client : numéro WhatsApp (échange de documents par liens wa.me) et informations complémentaires de l'identification. */
class ClientWhatsappInfosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'collaborateur', 'status' => 'active']));
    }

    private function fiche(array $extra = []): array
    {
        return array_merge(['nom' => 'Alpha Conseil', 'forme' => 'SARL', 'type_personne' => 'morale', 'telephone' => '71 000 000'], $extra);
    }

    public function test_whatsapp_et_informations_complementaires_enregistres_et_affiches(): void
    {
        $this->post(route('clients.store'), $this->fiche([
            'whatsapp' => '98 123 456',
            'infos' => [
                'points_vente' => [['nom' => 'Magasin centre', 'adresse' => '12 rue de Rome, Tunis'], ['nom' => '', 'adresse' => 'Route de Sousse km 4'], ['nom' => '', 'adresse' => '']],
                'telephones' => [['libelle' => 'Comptable', 'numero' => '22 333 444']],
                'emails' => [['libelle' => 'Factures', 'email' => 'factures@alpha.tn']],
                'autres' => [['libelle' => 'Horaires', 'valeur' => '8 h – 17 h']],
            ],
        ]))->assertSessionHasNoErrors();
        $c = Client::where('nom', 'Alpha Conseil')->firstOrFail();
        $this->assertSame('98 123 456', $c->whatsapp);
        $this->assertSame('21698123456', $c->whatsappNumero());
        $this->assertCount(2, $c->infos('points_vente'));                        // ligne vide ignorée
        $this->assertSame('factures@alpha.tn', $c->infos('emails')[0]['email']);

        $this->get(route('clients.show', $c))->assertOk()
            ->assertSee('Points de vente')->assertSee('Magasin centre — 12 rue de Rome, Tunis')->assertSee('Route de Sousse km 4')
            ->assertSee('Téléphone (Comptable)')->assertSee('factures@alpha.tn')->assertSee('Horaires')->assertSee(route('clients.whatsapp', $c));
        $this->get(route('clients.edit', $c))->assertOk()->assertSee('Informations complémentaires')->assertSee('Magasin centre');

        // Contrôles : numéro WhatsApp invalide, e-mail complémentaire invalide ; informations retirées
        $this->put(route('clients.update', $c), $this->fiche(['whatsapp' => 'abc']))->assertSessionHasErrors('whatsapp');
        $this->put(route('clients.update', $c), $this->fiche(['infos' => ['emails' => [['libelle' => '', 'email' => 'pas-un-mail']]]]))->assertSessionHasErrors('infos.emails.0.email');
        $this->put(route('clients.update', $c), $this->fiche(['whatsapp' => '+33 6 12 34 56 78']))->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertNull($c->infos_complementaires);
        $this->assertSame('33612345678', $c->whatsappNumero());
    }

    public function test_envoi_et_reception_de_documents_par_whatsapp(): void
    {
        Storage::fake();
        $c = Client::factory()->create(['whatsapp' => '98123456']);
        $doc = Document::create(['client_id' => $c->id, 'categorie' => 'Statuts', 'nom' => 'statuts.pdf', 'chemin' => 'ged/x.pdf', 'date' => now()]);

        // Conversation et envoi d'un document : redirection vers wa.me avec le message
        $this->get(route('clients.whatsapp', $c))->assertRedirect('https://wa.me/21698123456?text='.rawurlencode('Bonjour,'));
        $r = $this->get(route('clients.whatsapp', [$c, 'document' => $doc->id]));
        $this->assertStringStartsWith('https://wa.me/21698123456?text=', $r->headers->get('Location'));
        $this->assertStringContainsString(rawurlencode('« statuts.pdf »'), $r->headers->get('Location'));
        $this->get(route('clients.show', [$c, 'tab' => 'documents']))->assertOk()->assertSee('Classer un document reçu par WhatsApp')
            ->assertSee(route('clients.whatsapp', [$c, 'document' => $doc->id]), false);

        // Document d'un autre client : introuvable
        $autre = Document::create(['client_id' => Client::factory()->create()->id, 'categorie' => 'Statuts', 'nom' => 'x.pdf', 'chemin' => 'ged/y.pdf', 'date' => now()]);
        $this->get(route('clients.whatsapp', [$c, 'document' => $autre->id]))->assertNotFound();

        // Document reçu par WhatsApp : classé dans la GED avec son origine
        $this->post(route('ged.store'), ['client_id' => $c->id, 'whatsapp' => 1, 'categorie' => 'Divers', 'description' => 'Reçu par WhatsApp',
            'fichiers' => [UploadedFile::fake()->create('facture.pdf', 20, 'application/pdf')]])->assertSessionHas('ok');
        $recu = Document::where('nom', 'facture.pdf')->firstOrFail();
        $this->assertSame('whatsapp', $recu->origine);
        $this->get(route('clients.show', [$c, 'tab' => 'documents']))->assertSee('Reçu par WhatsApp');

        // Sans numéro WhatsApp : message d'aide
        $sans = Client::factory()->create(['whatsapp' => null]);
        $this->get(route('clients.whatsapp', $sans))->assertSessionHas('err');
    }
}
