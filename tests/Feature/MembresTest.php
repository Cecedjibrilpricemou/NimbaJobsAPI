<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Entreprise;
use App\Models\Membre;
use App\Models\Offre;
use App\Models\User;
use App\Services\Premium;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 4.1 — membres d'un compte entreprise : invitation par email, rôles prêts
 * à l'emploi, droits vérifiés à chaque demande, retrait immédiat, limite par formule.
 */
class MembresTest extends TestCase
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
    }

    /** Invite puis accepte : renvoie le compte du nouveau membre */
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
        $this->postJson("/api/public/invitations/{$jeton}", ['password' => $this->mdp, 'password_confirmation' => $this->mdp, 'cgu' => true])->assertOk();
        return User::where('email', $email)->firstOrFail();
    }

    private function offre(User $auteur)
    {
        return $this->actingAs($auteur, 'api')->postJson('/api/offre', [
            'titre' => 'Stage ' . uniqid(), 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage',
            'remuneration' => 'a_negocier', 'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addMonths(3)->toDateString(),
        ]);
    }

    public function test_invitation_acceptee_et_membre_dans_la_meme_entreprise(): void
    {
        $recruteur = $this->membre('awa@exemple.com', 'recruteur');

        $this->assertSame($this->entreprise->id, $recruteur->entreprise->id);
        $this->assertNotNull($recruteur->email_verified_at);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com') && $m->titre === 'Un membre a rejoint votre équipe');

        $id = $this->offre($recruteur)->assertCreated()->json('offre.id');
        $this->assertSame($this->entreprise->id, Offre::find($id)->entreprise_id);
        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/offres')->assertOk()->assertJsonCount(1);

        $this->actingAs($recruteur, 'api')->getJson('/api/entreprise/me/droits')
            ->assertJsonPath('proprietaire', false)->assertJsonPath('role', 'recruteur')->assertJsonPath('permissions', ['offres', 'candidatures', 'decider']);
        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/droits')->assertJsonPath('proprietaire', true);

        // Les membres ne sont pas des entreprises dans le back-office
        $liste = $this->actingAs($this->admin, 'api')->getJson('/api/entrepriseliste')->json('liste_des_entreprises');
        $this->assertSame(['rh@exemple.com'], collect($liste)->pluck('email')->all());
    }

    public function test_permissions_par_role(): void
    {
        Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Partenaire');
        $recruteur = $this->membre('awa@exemple.com', 'recruteur');
        $lecteur = $this->membre('ali@exemple.com', 'lecteur');
        $administrateur = $this->membre('fanta@exemple.com', 'administrateur');

        $this->actingAs($recruteur, 'api')->getJson('/api/entreprise/me/abonnement')->assertForbidden()->assertJsonPath('permission_refusee', true);
        $this->actingAs($recruteur, 'api')->getJson('/api/entreprise/me/membres')->assertForbidden();
        $this->actingAs($recruteur, 'api')->postJson('/api/entreprise/parametre', ['localisation' => 'Kaloum'])->assertForbidden();
        $this->actingAs($recruteur, 'api')->deleteJson('/api/compte', ['password' => $this->mdp])->assertForbidden();

        $this->offre($lecteur)->assertForbidden();
        $this->actingAs($lecteur, 'api')->getJson('/api/entreprise/me/offres')->assertOk();
        $this->actingAs($lecteur, 'api')->getJson('/api/candidature')->assertOk();

        $this->actingAs($administrateur, 'api')->getJson('/api/entreprise/me/membres')->assertOk()->assertJsonCount(3, 'membres');
        $this->actingAs($administrateur, 'api')->getJson('/api/entreprise/me/abonnement')->assertForbidden();
        $this->actingAs($administrateur, 'api')->putJson("/api/entreprise/me/membres/{$administrateur->membre->id}", ['role' => 'lecteur'])->assertStatus(422);
        $this->actingAs($administrateur, 'api')->putJson("/api/entreprise/me/membres/{$lecteur->membre->id}", ['role' => 'recruteur'])->assertOk();
        $this->offre($lecteur->fresh())->assertCreated();
    }

    public function test_retrait_coupe_l_acces_tout_de_suite(): void
    {
        $recruteur = $this->membre('awa@exemple.com', 'recruteur');
        $this->actingAs($recruteur, 'api')->getJson('/api/entreprise/me/offres')->assertOk();

        $this->actingAs($this->patron, 'api')->postJson("/api/entreprise/me/membres/{$recruteur->membre->id}/retirer")->assertOk();
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com') && $m->titre === 'Votre accès est retiré');

        $this->actingAs($recruteur->fresh(), 'api')->getJson('/api/entreprise/me/offres')->assertForbidden()->assertJsonPath('acces_retire', true);
        $this->postJson('/api/login', ['email' => 'awa@exemple.com', 'password' => $this->mdp, 'espace' => 'pro'])
            ->assertForbidden()->assertJsonPath('acces_retire', true);
        $this->assertSame(Membre::RETIRE, Membre::first()->statut); // rien n'est supprimé

        // Réinvitée, elle garde son compte et son mot de passe
        $this->actingAs($this->patron, 'api')->postJson('/api/entreprise/me/membres', ['email' => 'awa@exemple.com', 'prenom' => 'Awa', 'nom' => 'Diallo', 'role' => 'lecteur'])->assertCreated();
        $this->assertSame(1, Membre::count());
        $jeton = null;
        Mail::assertQueued(EmailSimple::class, function (EmailSimple $m) use (&$jeton) {
            if ($m->hasTo('awa@exemple.com') && str_contains((string) $m->lien, '/invitation/')) { $jeton = basename($m->lien); }
            return true;
        });
        $this->getJson("/api/public/invitations/{$jeton}")->assertJsonPath('compte_existant', true);
        $this->postJson("/api/public/invitations/{$jeton}")->assertOk();
        $this->actingAs($recruteur->fresh(), 'api')->getJson('/api/entreprise/me/droits')->assertJsonPath('role', 'lecteur');
    }

    public function test_email_deja_utilise_et_invitation_expiree(): void
    {
        User::create(['email' => 'candidat@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->actingAs($this->patron, 'api')->postJson('/api/entreprise/me/membres', ['email' => 'Candidat@exemple.com', 'prenom' => 'A', 'nom' => 'B', 'role' => 'lecteur'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->actingAs($this->patron, 'api')->postJson('/api/entreprise/me/membres', ['email' => 'neuf@exemple.com', 'prenom' => 'A', 'nom' => 'B', 'role' => 'lecteur'])->assertCreated();
        $jeton = null;
        Mail::assertQueued(EmailSimple::class, function (EmailSimple $m) use (&$jeton) {
            if ($m->hasTo('neuf@exemple.com')) { $jeton = basename($m->lien); }
            return true;
        });
        $this->travel(8)->days();
        $this->getJson("/api/public/invitations/{$jeton}")->assertStatus(410);
        $this->postJson("/api/public/invitations/{$jeton}", ['password' => $this->mdp, 'password_confirmation' => $this->mdp, 'cgu' => true])->assertStatus(410);
        $this->assertFalse(User::where('email', 'neuf@exemple.com')->exists());
    }

    public function test_limite_selon_la_formule_puis_lecture_seule_a_la_fin_du_pass(): void
    {
        $premier = $this->membre('awa@exemple.com', 'recruteur');
        $this->actingAs($this->patron, 'api')->postJson('/api/entreprise/me/membres', ['email' => 'ali@exemple.com', 'prenom' => 'Ali', 'nom' => 'Camara', 'role' => 'recruteur'])
            ->assertStatus(422)->assertJsonPath('code', 'limite_membres')->assertJsonPath('limite', 1);

        $pass = Premium::offrirPass($this->entreprise, 'pro', 1, $this->admin, 'Essai');
        $second = $this->membre('ali@exemple.com', 'recruteur');
        $this->offre($second)->assertCreated();

        // Fin du pass : retour à Gratuit (1 membre), le plus ancien garde ses droits
        $this->travelTo($pass->fin_le->copy()->addDay());
        $this->offre($premier->fresh())->assertCreated();
        $this->offre($second->fresh())->assertForbidden();
        $this->actingAs($second->fresh(), 'api')->getJson('/api/entreprise/me/offres')->assertOk();
        $this->actingAs($second->fresh(), 'api')->getJson('/api/entreprise/me/droits')->assertJsonPath('lecture_seule', true);

        // Le propriétaire choisit : le premier passe en lecture seule, le second retrouve ses droits
        $this->actingAs($this->patron, 'api')->putJson("/api/entreprise/me/membres/{$second->membre->id}/lecture-seule", ['lecture_seule' => false])
            ->assertStatus(422)->assertJsonPath('code', 'limite_membres');
        $this->actingAs($this->patron, 'api')->putJson("/api/entreprise/me/membres/{$premier->membre->id}/lecture-seule", ['lecture_seule' => true])->assertOk();
        $this->offre($second->fresh())->assertCreated();
        $this->offre($premier->fresh())->assertForbidden();
        $this->assertSame(2, Membre::where('statut', Membre::ACTIF)->count());
    }

    public function test_un_membre_ne_voit_que_son_entreprise(): void
    {
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'BTP', 'contact' => '+224 620 00 00 01', 'statut' => 'valider']);
        $offreAutre = $this->offre($autre)->assertCreated()->json('offre.id');

        $recruteur = $this->membre('awa@exemple.com', 'recruteur');
        $this->assertContains($this->actingAs($recruteur, 'api')->getJson("/api/offrescandidature/{$offreAutre}")->status(), [403, 404]);
        $this->assertContains($this->actingAs($recruteur, 'api')->putJson("/api/offre/{$offreAutre}", ['titre' => 'Piratée'])->status(), [403, 404]);
        $this->assertNotSame('Piratée', Offre::find($offreAutre)->titre);
        $this->actingAs($recruteur, 'api')->getJson('/api/entreprise/me/offres')->assertOk()->assertJsonCount(0);
    }

    public function test_admin_voit_les_membres_et_coupe_un_acces(): void
    {
        $recruteur = $this->membre('awa@exemple.com', 'recruteur');
        $this->actingAs($this->patron, 'api')->getJson("/api/admin/entreprises/{$this->patron->id}/membres")->assertForbidden();
        $this->actingAs($this->admin, 'api')->getJson("/api/admin/entreprises/{$this->patron->id}/membres")->assertOk()
            ->assertJsonPath('membres.0.email', 'awa@exemple.com')->assertJsonPath('membres.0.statut', 'actif');
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/membres/{$recruteur->membre->id}/retirer", ['motif' => 'Usurpation signalée'])->assertOk();
        $this->actingAs($recruteur->fresh(), 'api')->getJson('/api/entreprise/me/offres')->assertForbidden();
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com') && in_array('Motif : Usurpation signalée', $m->lignes, true));
    }
}
