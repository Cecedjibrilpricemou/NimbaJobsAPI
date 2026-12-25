<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Entreprise;
use App\Models\JournalAbonnement;
use App\Models\Membre;
use App\Models\RoleEntreprise;
use App\Models\User;
use App\Services\Premium;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 4.2 — rôles personnalisés : cases à cocher, changements appliqués tout
 * de suite, suppression refusée tant que le rôle est donné, pas plus de droits
 * que les siens, « abonnement » réservé au propriétaire.
 */
class RolesPersonnalisesTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $admin;
    private Entreprise $entreprise;
    private string $mdp;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->mdp = Str::random(16);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => $this->mdp, 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
        ]);
        // Pass Pro : 5 membres possibles
        Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Tests');
    }

    private function membre(string $email, string $role, ?User $par = null): User
    {
        $this->actingAs($par ?? $this->patron, 'api')->postJson('/api/entreprise/me/membres', ['email' => $email, 'prenom' => 'Awa', 'nom' => 'Diallo', 'role' => $role])
            ->assertCreated();
        $jeton = null;
        Mail::assertQueued(EmailSimple::class, function (EmailSimple $m) use ($email, &$jeton) {
            if ($m->hasTo($email) && $m->lien && str_contains($m->lien, '/invitation/')) {
                $jeton = basename($m->lien);
                return true;
            }
            return false;
        });
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/public/invitations/{$jeton}", ['password' => $this->mdp, 'password_confirmation' => $this->mdp, 'cgu' => true])->assertOk();
        return User::where('email', $email)->firstOrFail();
    }

    private function creerRole(string $nom, array $permissions, ?User $par = null)
    {
        return $this->actingAs($par ?? $this->patron, 'api')->postJson('/api/entreprise/me/roles', ['nom' => $nom, 'permissions' => $permissions]);
    }

    private function offre(User $auteur)
    {
        return $this->actingAs($auteur, 'api')->postJson('/api/offre', [
            'titre' => 'Stage ' . uniqid(), 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage',
            'remuneration' => 'a_negocier', 'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addMonths(3)->toDateString(),
        ]);
    }

    public function test_creer_un_role_et_le_donner(): void
    {
        $r = $this->creerRole('  Chargé   RH ', ['stages', 'decider'])->assertCreated();
        $role = collect($r->json('roles'))->firstWhere('personnalise', true);
        $this->assertSame('Chargé RH', $role['libelle']);
        // « Décider » entraîne « Voir les candidatures »
        $this->assertSame(['candidatures', 'decider', 'stages'], $role['permissions']);
        $this->assertSame(0, $role['utilise_par']);
        $this->assertSame(10, $r->json('max_roles'));
        $this->assertTrue(JournalAbonnement::where('entreprise_id', $this->entreprise->id)->where('action', 'role_cree')->where('auteur_id', $this->patron->id)->exists());

        $membre = $this->membre('awa@exemple.com', $role['valeur']);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com') && str_contains(implode(' ', $m->lignes), '« Chargé RH »'));
        $this->actingAs($membre, 'api')->getJson('/api/entreprise/me/droits')
            ->assertJson(['proprietaire' => false, 'role' => $role['valeur'], 'libelle_role' => 'Chargé RH', 'permissions' => ['candidatures', 'decider', 'stages']]);
        $this->actingAs($membre, 'api')->getJson('/api/candidature')->assertOk();
        $this->offre($membre)->assertForbidden()->assertJson(['permission_refusee' => true]);

        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/membres')
            ->assertJsonPath('membres.0.libelle_role', 'Chargé RH');
        $this->assertSame(1, collect($this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/membres')->json('roles'))->firstWhere('personnalise', true)['utilise_par']);
    }

    public function test_nom_permissions_et_nombre_maximum(): void
    {
        $this->creerRole('Vide', [])->assertStatus(422)->assertJson(['message' => 'Cochez au moins une permission.']);
        $this->creerRole('recruteur', ['offres'])->assertStatus(422);
        $this->creerRole('Propriétaire', ['offres'])->assertStatus(422);
        $this->creerRole('X', ['offres'])->assertStatus(422)->assertJsonValidationErrors('nom');
        $this->creerRole('Stagiaires', ['inconnue'])->assertStatus(422)->assertJsonValidationErrors('permissions.0');
        $this->creerRole('Stagiaires', ['stages'])->assertCreated();
        $this->creerRole('STAGIAIRES', ['offres'])->assertStatus(422)->assertJson(['message' => 'Un rôle porte déjà ce nom.']);

        for ($i = 2; $i <= 10; $i++) {
            $this->creerRole("Rôle {$i}", ['candidatures'])->assertCreated();
        }
        $this->creerRole('Rôle 11', ['candidatures'])->assertStatus(422);
        $this->assertSame(10, RoleEntreprise::where('entreprise_id', $this->entreprise->id)->count());
    }

    public function test_modifier_un_role_s_applique_tout_de_suite(): void
    {
        $id = collect($this->creerRole('Assistant', ['candidatures'])->json('roles'))->firstWhere('personnalise', true)['id'];
        $membre = $this->membre('awa@exemple.com', "perso-{$id}");
        $this->offre($membre)->assertForbidden();

        $this->actingAs($this->patron, 'api')->putJson("/api/entreprise/me/roles/{$id}", ['nom' => 'Assistant offres', 'permissions' => ['candidatures', 'offres']])
            ->assertOk();
        $this->offre($membre->fresh())->assertCreated();
        $this->assertTrue(JournalAbonnement::where('action', 'role_modifie')->exists());
        $this->actingAs($membre->fresh(), 'api')->getJson('/api/entreprise/me/droits')->assertJson(['libelle_role' => 'Assistant offres']);
    }

    public function test_suppression_refusee_tant_que_le_role_est_donne(): void
    {
        $id = collect($this->creerRole('Assistant', ['candidatures'])->json('roles'))->firstWhere('personnalise', true)['id'];
        $membre = $this->membre('awa@exemple.com', "perso-{$id}");
        $this->actingAs($this->patron, 'api')->postJson('/api/entreprise/me/membres', ['email' => 'ibra@exemple.com', 'prenom' => 'Ibra', 'nom' => 'Bah', 'role' => "perso-{$id}"])
            ->assertCreated();

        $this->actingAs($this->patron, 'api')->deleteJson("/api/entreprise/me/roles/{$id}")
            ->assertStatus(422)->assertJson(['message' => 'Ce rôle est donné à 2 personnes (membres ou invitations en cours) : changez d\'abord leur rôle.']);

        $idMembre = Membre::where('user_id', $membre->id)->value('id');
        $this->actingAs($this->patron, 'api')->putJson("/api/entreprise/me/membres/{$idMembre}", ['role' => 'lecteur'])->assertOk();
        $invite = Membre::where('email', 'ibra@exemple.com')->first();
        $this->actingAs($this->patron, 'api')->postJson("/api/entreprise/me/membres/{$invite->id}/retirer")->assertOk();

        $this->actingAs($this->patron, 'api')->deleteJson("/api/entreprise/me/roles/{$id}")->assertOk();
        $this->assertNull(RoleEntreprise::find($id));
        // L'invitation annulée garde une valeur valable pour une réinvitation
        $this->assertSame('lecteur', $invite->fresh()->role);
        $this->assertTrue(JournalAbonnement::where('action', 'role_supprime')->exists());
    }

    public function test_pas_plus_de_droits_que_les_siens(): void
    {
        $adminEquipe = $this->membre('admin-equipe@exemple.com', 'administrateur');

        // « abonnement » : propriétaire seulement
        $this->creerRole('Comptable', ['abonnement'], $adminEquipe)->assertStatus(422)
            ->assertJson(['message' => "Seul le propriétaire du compte peut donner « Gérer l'abonnement et les paiements »."]);
        $comptable = collect($this->creerRole('Comptable', ['abonnement', 'candidatures'])->assertCreated()->json('roles'))->firstWhere('personnalise', true);
        $this->actingAs($adminEquipe->fresh(), 'api')->postJson('/api/entreprise/me/membres', ['email' => 'c@exemple.com', 'prenom' => 'C', 'nom' => 'D', 'role' => $comptable['valeur']])
            ->assertStatus(422)->assertJsonValidationErrors('role');
        $this->actingAs($adminEquipe->fresh(), 'api')->putJson("/api/entreprise/me/roles/{$comptable['id']}", ['nom' => 'Lecture', 'permissions' => ['candidatures']])
            ->assertStatus(422);
        $this->actingAs($adminEquipe->fresh(), 'api')->deleteJson("/api/entreprise/me/roles/{$comptable['id']}")->assertStatus(422);

        // L'administrateur peut créer un rôle dans ses propres droits
        $this->creerRole('Publication', ['offres'], $adminEquipe->fresh())->assertCreated();

        // Un membre qui gère l'équipe sans publier ne crée pas de rôle « offres »
        // (Lot 8.1 : le Lecteur voit aussi le Bureau, d'où « bureau » pour pouvoir inviter un Lecteur)
        $equipe = collect($this->creerRole('Équipe', ['membres', 'candidatures', 'bureau'])->json('roles'))->firstWhere('libelle', 'Équipe');
        $gestionnaire = $this->membre('equipe@exemple.com', $equipe['valeur']);
        $this->creerRole('Publieur', ['offres'], $gestionnaire)->assertStatus(422)->assertJson(['message' => 'Vous ne pouvez pas donner plus de droits que les vôtres.']);
        $this->actingAs($gestionnaire->fresh(), 'api')->postJson('/api/entreprise/me/membres', ['email' => 'r@exemple.com', 'prenom' => 'R', 'nom' => 'S', 'role' => 'recruteur'])
            ->assertStatus(422);
        $this->actingAs($gestionnaire->fresh(), 'api')->postJson('/api/entreprise/me/membres', ['email' => 'l@exemple.com', 'prenom' => 'L', 'nom' => 'M', 'role' => 'lecteur'])
            ->assertCreated();

        // Sans « Gérer les membres et les rôles » : refusé par le middleware
        $recruteur = $this->membre('recrue@exemple.com', 'recruteur');
        $this->creerRole('Autre', ['candidatures'], $recruteur)->assertForbidden()->assertJson(['permission_refusee' => true]);
    }

    public function test_roles_isoles_par_entreprise_et_visibles_par_l_admin(): void
    {
        $id = collect($this->creerRole('Assistant', ['candidatures'])->json('roles'))->firstWhere('personnalise', true)['id'];

        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'Commerce', 'contact' => '+224 620 00 00 01', 'statut' => 'valider']);
        $this->actingAs($autre, 'api')->putJson("/api/entreprise/me/roles/{$id}", ['nom' => 'Pirate', 'permissions' => ['offres']])->assertNotFound();
        $this->actingAs($autre, 'api')->deleteJson("/api/entreprise/me/roles/{$id}")->assertNotFound();
        $this->actingAs($autre, 'api')->postJson('/api/entreprise/me/membres', ['email' => 'x@exemple.com', 'prenom' => 'X', 'nom' => 'Y', 'role' => "perso-{$id}"])
            ->assertStatus(422)->assertJsonValidationErrors('role');

        $roles = collect($this->actingAs($this->admin, 'api')->getJson("/api/admin/entreprises/{$this->patron->id}/membres")->assertOk()->json('roles'));
        $this->assertSame(['candidatures'], $roles->firstWhere('libelle', 'Assistant')['permissions']);
    }
}
