<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\BureauDossier;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Membre;
use App\Models\User;
use App\Services\Bureau;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 8.1 — NimbaJobs Bureau : clients (sans compte) et dossiers,
 * droits « Bureau : voir / gérer », limite Gratuite, historique.
 */
class BureauTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        $this->patron = User::create(['email' => 'patron@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Cabinet test', 'secteur_activite' => 'Finance et comptabilité',
            'contact' => 'Fatou Camara', 'statut' => 'valider',
        ]);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function membre(string $role, string $email): User
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Membre::create(['entreprise_id' => $this->entreprise->id, 'user_id' => $u->id, 'email' => $email, 'prenom' => 'Awa', 'nom' => 'Diallo',
            'role' => $role, 'statut' => Membre::ACTIF, 'accepte_le' => now()]);
        return $u;
    }

    public function test_clients_et_dossiers_numerotes_avec_historique(): void
    {
        $client = $this->comme($this->patron)->postJson('/api/bureau/clients', [
            'nom' => 'Boutique Kaloum', 'type' => 'entreprise', 'telephone' => '+224 620 00 00 05', 'email' => 'contact@boutique.test',
        ])->assertCreated()->json('client');
        $this->comme($this->patron)->postJson('/api/bureau/clients', ['telephone' => 'abc'])
            ->assertStatus(422)->assertJsonValidationErrors(['nom', 'telephone']);

        $admin = $this->membre('administrateur', 'admin@exemple.com');
        $d1 = $this->comme($this->patron)->postJson('/api/bureau/dossiers', [
            'titre' => 'Déclaration TVA 2027', 'client_id' => $client['id'], 'responsable_id' => $admin->id, 'echeance' => now()->subDay()->toDateString(),
        ])->assertCreated()->assertJsonPath('dossier.numero', 1)->assertJsonPath('dossier.statut', 'ouvert')
            ->assertJsonPath('dossier.responsable.nom', 'Awa Diallo')->assertJsonPath('dossier.en_retard', true)->json('dossier');
        $this->comme($admin)->postJson('/api/bureau/dossiers', ['titre' => 'Organisation interne'])
            ->assertCreated()->assertJsonPath('dossier.numero', 2)->assertJsonPath('dossier.client', null);

        // Responsable hors de l'équipe, client d'une autre entreprise, statut à la création : refusés
        $autre = User::create(['email' => 'x@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'X', 'client_id' => 9999, 'statut' => 'termine'])
            ->assertStatus(422)->assertJsonValidationErrors(['client_id', 'statut']);
        $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'X', 'responsable_id' => $autre->id])
            ->assertStatus(422)->assertJsonValidationErrors(['responsable_id']);

        $this->comme($this->patron)->getJson('/api/bureau/dossiers?q=%232')->assertOk()->assertJsonCount(1, 'dossiers')
            ->assertJsonPath('dossiers.0.titre', 'Organisation interne');
        $this->comme($this->patron)->getJson('/api/bureau/dossiers?responsable=' . $admin->id)->assertJsonCount(1, 'dossiers');
        $this->comme($this->patron)->getJson("/api/bureau/clients/{$client['id']}")->assertOk()->assertJsonCount(1, 'dossiers');
        $this->comme($this->patron)->getJson('/api/bureau/clients?q=kaloum')->assertJsonPath('clients.0.dossiers_en_cours_count', 1);

        // Statut : terminé puis archivé (masqué par défaut), jamais supprimé
        $this->comme($admin)->putJson("/api/bureau/dossiers/{$d1['id']}", ['statut' => 'termine'])->assertOk()
            ->assertJsonPath('dossier.en_retard', false);
        $this->comme($admin)->putJson("/api/bureau/dossiers/{$d1['id']}", ['statut' => 'archive'])->assertOk();
        $this->comme($this->patron)->getJson('/api/bureau/dossiers')->assertJsonCount(1, 'dossiers');
        $this->comme($this->patron)->getJson('/api/bureau/dossiers?statut=archive')->assertJsonCount(1, 'dossiers');
        $this->comme($this->patron)->deleteJson("/api/bureau/dossiers/{$d1['id']}")->assertStatus(405);

        // Client avec dossier : pas supprimable
        $this->comme($this->patron)->deleteJson("/api/bureau/clients/{$client['id']}")->assertStatus(422);
        $seul = $this->comme($this->patron)->postJson('/api/bureau/clients', ['nom' => 'Client sans dossier'])->json('client.id');
        $this->comme($this->patron)->deleteJson("/api/bureau/clients/{$seul}")->assertOk();

        $actions = HistoriqueActivite::where('entreprise_id', $this->entreprise->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['bureau_client_cree', 'bureau_dossier_cree', 'bureau_dossier_cree', 'bureau_dossier_statut', 'bureau_dossier_statut',
            'bureau_client_cree', 'bureau_client_supprime'], $actions);
        $statut = HistoriqueActivite::where('action', 'bureau_dossier_statut')->orderBy('id')->first();
        $this->assertSame('#1 Déclaration TVA 2027', $statut->objet);
        $this->assertSame(['ancien_statut' => 'Ouvert', 'nouveau_statut' => 'Terminé'], $statut->details);
    }

    public function test_droits_voir_et_gerer(): void
    {
        $lecteur = $this->membre('lecteur', 'lecteur@exemple.com');
        $recruteur = $this->membre('recruteur', 'recruteur@exemple.com');

        $this->comme($lecteur)->getJson('/api/bureau/dossiers')->assertOk();
        $this->comme($lecteur)->postJson('/api/bureau/clients', ['nom' => 'Client'])->assertForbidden();
        $this->comme($recruteur)->getJson('/api/bureau/clients')->assertForbidden();

        // Rôle personnalisé : « gérer » entraîne « voir »
        $this->comme($this->patron)->postJson('/api/entreprise/me/roles', ['nom' => 'Assistant', 'permissions' => ['bureau_gerer']])
            ->assertCreated();
        $this->assertSame(['bureau', 'bureau_gerer'], \App\Models\RoleEntreprise::where('nom', 'Assistant')->value('permissions'));

        // Un candidat n'a pas accès
        $candidat = User::create(['email' => 'c@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->comme($candidat)->getJson('/api/bureau/dossiers')->assertForbidden();
    }

    public function test_limite_gratuite_de_10_dossiers_en_cours(): void
    {
        for ($i = 1; $i <= Bureau::LIMITE_GRATUIT; $i++) {
            $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => "Dossier {$i}"])->assertCreated();
        }
        $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'Un de trop'])
            ->assertStatus(422)->assertJsonPath('limite_dossiers', true);
        $this->comme($this->patron)->getJson('/api/bureau/dossiers')->assertJsonPath('limite', 10)->assertJsonPath('en_cours', 10)
            ->assertJsonPath('moi', $this->patron->id);

        // Terminer libère une place ; rouvrir au-delà est refusé
        $premier = BureauDossier::where('numero', 1)->value('id');
        $this->comme($this->patron)->putJson("/api/bureau/dossiers/{$premier}", ['statut' => 'termine'])->assertOk();
        $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'Nouveau'])->assertCreated();
        $this->comme($this->patron)->putJson("/api/bureau/dossiers/{$premier}", ['statut' => 'ouvert'])
            ->assertStatus(422)->assertJsonPath('limite_dossiers', true);
        // Mais on peut toujours modifier un dossier en cours
        $deux = BureauDossier::where('numero', 2)->value('id');
        $this->comme($this->patron)->putJson("/api/bureau/dossiers/{$deux}", ['statut' => 'en_attente', 'titre' => 'Dossier 2 bis'])->assertOk();

        // Avec un pass : pas de limite
        Abonnement::create(['entreprise_id' => $this->entreprise->id, 'formule' => 'pro', 'debut_le' => now()->subDay(), 'fin_le' => now()->addMonths(6),
            'statut' => Abonnement::ACTIF, 'origine' => 'offert']);
        $this->comme($this->patron)->putJson("/api/bureau/dossiers/{$premier}", ['statut' => 'ouvert'])->assertOk();
        $this->comme($this->patron)->getJson('/api/bureau/dossiers')->assertJsonPath('limite', null);
    }

    public function test_les_donnees_d_une_autre_entreprise_sont_invisibles(): void
    {
        $id = $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'Confidentiel'])->json('dossier.id');
        $cid = $this->comme($this->patron)->postJson('/api/bureau/clients', ['nom' => 'Client secret'])->json('client.id');

        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'BTP', 'contact' => 'Moussa', 'statut' => 'valider']);
        $this->comme($autre)->getJson("/api/bureau/dossiers/{$id}")->assertNotFound();
        $this->comme($autre)->putJson("/api/bureau/dossiers/{$id}", ['titre' => 'Piraté'])->assertNotFound();
        $this->comme($autre)->getJson("/api/bureau/clients/{$cid}")->assertNotFound();
        $this->comme($autre)->getJson('/api/bureau/dossiers')->assertJsonCount(0, 'dossiers');
        $this->comme($autre)->getJson('/api/bureau/clients')->assertJsonCount(0, 'clients');
    }
}
