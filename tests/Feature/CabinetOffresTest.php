<?php

namespace Tests\Feature;

use App\Models\BureauClient;
use App\Models\Entreprise;
use App\Models\Mandat;
use App\Models\Offre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot C2 « Cabinets » : offre rattachée au mandat d'un client, client confidentiel. */
class CabinetOffresTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Entreprise $cabinet;
    private Mandat $mandat;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->patron, $this->cabinet] = $this->compte('patron@cabinet.test', 'Cabinet Kaloum RH', true);
        $client = BureauClient::forceCreate(['entreprise_id' => $this->cabinet->id, 'nom' => 'Banque Secrète du Golfe', 'type' => 'entreprise']);
        $this->mandat = Mandat::forceCreate(['entreprise_id' => $this->cabinet->id, 'numero' => 1, 'client_id' => $client->id, 'poste' => 'Chargé de clientèle']);
    }

    private function compte(string $email, string $nom, bool $cabinet): array
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $e = Entreprise::create(['user_id' => $u->id, 'nom_entreprise' => $nom, 'secteur_activite' => 'Ressources humaines',
            'contact' => 'Mariama Bah', 'statut' => 'valider']);
        $e->cabinet = $cabinet;
        $e->save();
        return [$u, $e];
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function donnees(array $extra = []): array
    {
        return [
            'titre' => 'Chargé de clientèle ' . uniqid(), 'description' => 'Accueil et conseil des clients', 'duree' => '12 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi', 'remuneration' => 'a_negocier',
            'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addMonths(3)->toDateString(),
        ] + $extra;
    }

    public function test_client_confidentiel_jamais_revele(): void
    {
        $id = $this->comme($this->patron)->postJson('/api/offre', $this->donnees(['mandat_id' => $this->mandat->id, 'client_confidentiel' => true]))
            ->assertCreated()->assertJsonPath('offre.mandat_id', $this->mandat->id)->assertJsonPath('offre.client_confidentiel', true)
            ->assertJsonPath('offre.pour_client', ['confidentiel' => true, 'nom' => null])->json('offre.id');

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/offres/{$id}")->assertOk()->assertJsonPath('pour_client.confidentiel', true)
            ->assertDontSee('Banque Secrète du Golfe')->assertDontSee('"mandat":', false);
        $this->getJson('/api/offre')->assertOk()->assertDontSee('Banque Secrète du Golfe');
        $this->getJson('/api/offresafficher')->assertOk()->assertDontSee('Banque Secrète du Golfe');

        // Le cabinet le voit dans la fiche du mandat
        $this->comme($this->patron)->getJson("/api/entreprise/me/mandats/{$this->mandat->id}")->assertOk()
            ->assertJsonPath('mandat.offres_count', 1)->assertJsonPath('offres.0.id', $id)->assertJsonPath('offres.0.client_confidentiel', true);
    }

    public function test_client_affiche_si_non_confidentiel_et_modification(): void
    {
        $id = $this->comme($this->patron)->postJson('/api/offre', $this->donnees(['mandat_id' => $this->mandat->id]))
            ->assertCreated()->assertJsonPath('offre.pour_client', ['confidentiel' => false, 'nom' => 'Banque Secrète du Golfe'])->json('offre.id');
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/offres/{$id}")->assertJsonPath('pour_client.nom', 'Banque Secrète du Golfe');

        // Passer en confidentiel sans renvoyer le mandat : il est gardé
        $offre = Offre::find($id);
        $this->comme($this->patron)->putJson("/api/offre/{$id}", $this->donnees(['titre' => $offre->titre, 'client_confidentiel' => true]))->assertOk();
        $this->assertSame($this->mandat->id, $offre->fresh()->mandat_id);
        $this->assertTrue($offre->fresh()->client_confidentiel);

        // Détacher du mandat
        $this->comme($this->patron)->putJson("/api/offre/{$id}", $this->donnees(['titre' => $offre->titre, 'mandat_id' => null]))->assertOk();
        $this->assertNull($offre->fresh()->mandat_id);
        $this->assertFalse($offre->fresh()->client_confidentiel);
        $this->assertNull($offre->fresh()->pour_client);
    }

    public function test_mandat_controle(): void
    {
        // Mandat d'un autre cabinet
        [$autre, $autreCabinet] = $this->compte('autre@cabinet.test', 'Autre cabinet', true);
        $this->comme($autre)->postJson('/api/offre', $this->donnees(['mandat_id' => $this->mandat->id]))
            ->assertStatus(422)->assertJsonPath('message', 'Mandat introuvable.');

        // Entreprise qui n'est pas un cabinet
        [$simple] = $this->compte('simple@entreprise.test', 'Entreprise simple', false);
        $this->comme($simple)->postJson('/api/offre', $this->donnees(['mandat_id' => $this->mandat->id]))
            ->assertStatus(422)->assertJsonPath('message', 'Rattacher une offre à un mandat est réservé aux comptes cabinet.');
        // Sans mandat, rien ne change pour elle
        $this->comme($simple)->postJson('/api/offre', $this->donnees())->assertCreated()->assertJsonPath('offre.pour_client', null);

        // Mandat clôturé : pas de nouvelle offre
        $this->mandat->forceFill(['statut' => 'pourvu'])->save();
        $this->comme($this->patron)->postJson('/api/offre', $this->donnees(['mandat_id' => $this->mandat->id]))
            ->assertStatus(422)->assertJsonPath('message', 'Ce mandat est clôturé : rouvrez-le pour y rattacher une offre.');
        $this->assertSame(0, Offre::where('entreprise_id', $this->cabinet->id)->count());
    }
}
