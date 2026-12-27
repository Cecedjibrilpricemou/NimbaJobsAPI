<?php

namespace Tests\Feature;

use App\Models\BureauClient;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Mandat;
use App\Models\Membre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot C1 « Cabinets » : compte cabinet, mandats des clients, droits et cloisonnement. */
class CabinetMandatsTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Entreprise $cabinet;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->patron, $this->cabinet] = $this->compte('patron@cabinet.test', 'Cabinet Kaloum RH');
    }

    private function compte(string $email, string $nom): array
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $e = Entreprise::create(['user_id' => $u->id, 'nom_entreprise' => $nom, 'secteur_activite' => 'Ressources humaines',
            'contact' => 'Mariama Bah', 'statut' => 'valider']);
        return [$u, $e];
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function membre(string $role, string $email): User
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Membre::create(['entreprise_id' => $this->cabinet->id, 'user_id' => $u->id, 'email' => $email, 'prenom' => 'Awa', 'nom' => 'Diallo',
            'role' => $role, 'statut' => Membre::ACTIF, 'accepte_le' => now()]);
        return $u;
    }

    private function activer(): void
    {
        $this->comme($this->patron)->putJson('/api/entreprise/me/cabinet', ['actif' => true])->assertOk()->assertJsonPath('cabinet', true);
    }

    public function test_pages_reservees_au_compte_cabinet(): void
    {
        $this->comme($this->patron)->getJson('/api/entreprise/me/mandats')->assertForbidden()->assertJsonPath('cabinet_requis', true);
        $this->comme($this->patron)->getJson('/api/entreprise/me/droits')->assertJsonPath('cabinet', false)
            ->assertJsonMissingPath('permissions.mandats');
        $this->assertNotContains('mandats', $this->comme($this->patron)->getJson('/api/entreprise/me/droits')->json('permissions'));

        $this->activer();
        $this->comme($this->patron)->getJson('/api/entreprise/me/droits')->assertJsonPath('cabinet', true);
        $this->assertContains('mandats', $this->comme($this->patron)->getJson('/api/entreprise/me/droits')->json('permissions'));
        $this->comme($this->patron)->getJson('/api/entreprise/me/mandats')->assertOk()->assertJsonCount(0, 'mandats');
        $this->assertTrue(HistoriqueActivite::where('action', 'cabinet_active')->exists());

        // Retour en compte entreprise : les mandats restent, la page se ferme
        $this->comme($this->patron)->postJson('/api/entreprise/me/mandats', ['nouveau_client' => 'Société minière', 'poste' => 'Géologue'])->assertCreated();
        $this->comme($this->patron)->putJson('/api/entreprise/me/cabinet', ['actif' => false])->assertOk()->assertJsonPath('cabinet', false);
        $this->comme($this->patron)->getJson('/api/entreprise/me/mandats')->assertForbidden();
        $this->assertSame(1, Mandat::count());
    }

    public function test_creer_modifier_et_cloturer_un_mandat(): void
    {
        $this->activer();
        $client = BureauClient::forceCreate(['entreprise_id' => $this->cabinet->id, 'nom' => 'Banque du Golfe', 'type' => 'entreprise']);
        $m = $this->comme($this->patron)->postJson('/api/entreprise/me/mandats', [
            'client_id' => $client->id, 'poste' => 'Chargé de clientèle', 'nombre_postes' => 3, 'lieu' => 'Conakry',
            'type_contrat' => 'cdi', 'date_limite' => now()->addDays(10)->toDateString(), 'conditions' => 'Licence, 2 ans d\'expérience',
            'responsable_id' => $this->patron->id,
        ])->assertCreated()->assertJsonPath('mandat.reference', 'M-1')->assertJsonPath('mandat.client.nom', 'Banque du Golfe')
            ->assertJsonPath('mandat.nombre_postes', 3)->assertJsonPath('mandat.jours_restants', 10)->assertJsonPath('mandat.responsable.nom', 'Mariama Bah')
            ->json('mandat');

        // Nouveau client créé à la volée : numéro suivant
        $this->comme($this->patron)->postJson('/api/entreprise/me/mandats', ['nouveau_client' => 'ONG Santé Plus', 'poste' => 'Comptable'])
            ->assertCreated()->assertJsonPath('mandat.reference', 'M-2')->assertJsonPath('mandat.client.nom', 'ONG Santé Plus');
        $this->assertTrue(BureauClient::where('nom', 'ONG Santé Plus')->where('entreprise_id', $this->cabinet->id)->exists());

        $this->comme($this->patron)->putJson("/api/entreprise/me/mandats/{$m['id']}", ['nombre_postes' => 2, 'statut' => 'pourvu'])
            ->assertOk()->assertJsonPath('mandat.statut', 'pourvu')->assertJsonPath('mandat.jours_restants', null);
        $this->assertNotNull(Mandat::find($m['id'])->cloture_le);
        $this->assertTrue(HistoriqueActivite::where('action', 'mandat_statut')->exists());
        $this->assertTrue(HistoriqueActivite::where('action', 'mandat_modifie')->exists());

        // Réouvert : la date de clôture s'efface
        $this->comme($this->patron)->putJson("/api/entreprise/me/mandats/{$m['id']}", ['statut' => 'ouvert'])->assertOk();
        $this->assertNull(Mandat::find($m['id'])->cloture_le);

        // Filtres et ordre : en cours d'abord
        $this->comme($this->patron)->getJson('/api/entreprise/me/mandats?statut=en_cours')->assertOk()->assertJsonCount(2, 'mandats');
        $this->comme($this->patron)->getJson("/api/entreprise/me/mandats?client_id={$client->id}")->assertJsonCount(1, 'mandats');
        $this->comme($this->patron)->getJson('/api/entreprise/me/mandats?q=compta')->assertJsonCount(1, 'mandats')
            ->assertJsonPath('mandats.0.poste', 'Comptable');

        // Un client qui a des mandats ne se supprime pas
        $this->comme($this->patron)->deleteJson("/api/bureau/clients/{$client->id}")->assertStatus(422);
    }

    public function test_validation_et_cloisonnement_entre_cabinets(): void
    {
        $this->activer();
        $this->comme($this->patron)->postJson('/api/entreprise/me/mandats', ['poste' => 'Chauffeur'])->assertStatus(422);
        $this->comme($this->patron)->postJson('/api/entreprise/me/mandats', ['nouveau_client' => 'X', 'poste' => 'Chauffeur', 'nombre_postes' => 0])
            ->assertStatus(422);

        [$autre, $autreCabinet] = $this->compte('autre@cabinet.test', 'Autre cabinet');
        $autreCabinet->cabinet = true;
        $autreCabinet->save();
        $clientAutre = BureauClient::forceCreate(['entreprise_id' => $autreCabinet->id, 'nom' => 'Client secret', 'type' => 'entreprise']);
        $intrus = User::create(['email' => 'intrus@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);

        // Client ou responsable d'un autre cabinet : refusé
        $this->comme($this->patron)->postJson('/api/entreprise/me/mandats', ['client_id' => $clientAutre->id, 'poste' => 'Chauffeur'])
            ->assertStatus(422)->assertJsonPath('message', 'Client introuvable.');
        $this->comme($this->patron)->postJson('/api/entreprise/me/mandats', ['nouveau_client' => 'Y', 'poste' => 'Chauffeur', 'responsable_id' => $intrus->id])
            ->assertStatus(422);

        $id = $this->comme($autre)->postJson('/api/entreprise/me/mandats', ['client_id' => $clientAutre->id, 'poste' => 'Directeur'])
            ->assertCreated()->assertJsonPath('mandat.reference', 'M-1')->json('mandat.id');
        $this->comme($this->patron)->getJson("/api/entreprise/me/mandats/{$id}")->assertNotFound();
        $this->comme($this->patron)->putJson("/api/entreprise/me/mandats/{$id}", ['poste' => 'Piratage'])->assertNotFound();
        $this->comme($this->patron)->getJson('/api/entreprise/me/mandats')->assertJsonCount(0, 'mandats')->assertJsonCount(0, 'clients');
    }

    public function test_droits_des_membres(): void
    {
        $this->activer();
        $recruteur = $this->membre('recruteur', 'recruteur@cabinet.test');
        $lecteur = $this->membre('lecteur', 'lecteur@cabinet.test');

        $this->comme($recruteur)->postJson('/api/entreprise/me/mandats', ['nouveau_client' => 'Hôtel Riviera', 'poste' => 'Réceptionniste'])
            ->assertCreated();
        $this->comme($lecteur)->getJson('/api/entreprise/me/mandats')->assertForbidden()->assertJsonPath('permission_refusee', true);
        // Seul qui peut modifier le profil passe le compte en cabinet
        $this->comme($recruteur)->putJson('/api/entreprise/me/cabinet', ['actif' => false])->assertForbidden();
        $this->comme($recruteur)->getJson('/api/entreprise/me/membres')->assertForbidden();
        $this->comme($this->patron)->getJson('/api/entreprise/me/membres')->assertOk()
            ->assertJsonFragment(['valeur' => 'mandats', 'libelle' => 'Cabinet : gérer les mandats des clients']);
    }
}
