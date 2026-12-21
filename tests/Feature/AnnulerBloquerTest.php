<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\Stage;
use App\Models\User;
use App\Services\Moderation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Lot A2 : annuler une acceptation (motif obligatoire, dossier clos, email au candidat)
 * et bloquer / débloquer une entreprise (admin).
 */
class AnnulerBloquerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $etudiant;
    private User $patron;
    private Entreprise $entreprise;
    private Offre $offre;
    /** Mot de passe du compte entreprise, tiré au hasard à chaque test. */
    private string $mdp;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->mdp = 'Aa1-' . bin2hex(random_bytes(8));

        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => 'x', 'role' => 'admin']);
        $this->etudiant = User::create(['email' => 'candidat@exemple.com', 'password' => 'x', 'role' => 'etudiant']);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => $this->mdp, 'role' => 'entreprise',
                                      'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
        ]);
        $this->offre = Offre::create([
            'titre' => 'Stage comptable', 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage', 'remuneration' => 'a_negocier',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(),
            'entreprise_id' => $this->entreprise->id,
        ]);
    }

    /** Candidature acceptée après un entretien passé : le dossier de stage est ouvert */
    private function accepter(): Candidature
    {
        $c = Candidature::create([
            'user_id' => $this->etudiant->id, 'offre_id' => $this->offre->id, 'status' => Candidature::STATUS_ENTRETIEN,
            'lettre_motivation' => 'Je suis très motivé par ce stage de comptabilité.', 'cv' => 'cvs/test.pdf',
            'date_entretien' => now()->subHour(), 'lieu_entretien' => 'Kaloum',
        ]);
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'acceptee'])->assertOk();
        return $c->fresh();
    }

    private function stage(Candidature $c): Stage
    {
        return Stage::where('candidature_id', $c->id)->firstOrFail();
    }

    /* ---------------- Annuler l'acceptation ---------------- */

    public function test_le_motif_est_obligatoire(): void
    {
        $c = $this->accepter();

        $this->actingAs($this->patron, 'api')->postJson("/api/candidature/{$c->id}/annuler-acceptation", [])
            ->assertStatus(422)->assertJsonPath('errors.motif.0', "Indiquez le motif de l'annulation : il sera envoyé au candidat.");
        $this->actingAs($this->patron, 'api')->postJson("/api/candidature/{$c->id}/annuler-acceptation", ['motif' => 'Court'])
            ->assertStatus(422);
        $this->assertSame(Candidature::STATUS_ACCEPTEE, $c->fresh()->status);
    }

    public function test_annuler_clot_le_stage_meme_commence_et_previent_le_candidat(): void
    {
        $c = $this->accepter();
        $this->stage($c)->update(['statut' => Stage::EN_COURS]);
        $motif = 'Le poste a été supprimé suite à une réorganisation.';

        $this->actingAs($this->patron, 'api')->postJson("/api/candidature/{$c->id}/annuler-acceptation", ['motif' => $motif])
            ->assertOk()->assertJsonPath('candidature.status', 'annulee')->assertJsonPath('candidature.motif_annulation', $motif);

        $c->refresh();
        $this->assertSame(Candidature::STATUS_ANNULEE, $c->status);
        $this->assertNotNull($c->annulee_le);
        $stage = $this->stage($c);
        $this->assertSame(Stage::ANNULE, $stage->statut);
        $this->assertStringContainsString($motif, $stage->motif_annulation);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('candidat@exemple.com')
            && in_array("Motif : {$motif}", $m->lignes, true));
    }

    public function test_un_stage_termine_ne_peut_plus_etre_annule(): void
    {
        $c = $this->accepter();
        $this->stage($c)->update(['statut' => Stage::EVALUE]);

        $this->actingAs($this->patron, 'api')->postJson("/api/candidature/{$c->id}/annuler-acceptation", ['motif' => 'Changement de projet interne.'])
            ->assertStatus(422);
        $this->assertSame(Candidature::STATUS_ACCEPTEE, $c->fresh()->status);
    }

    public function test_une_acceptation_ne_se_refuse_plus_et_une_annulation_est_definitive(): void
    {
        $c = $this->accepter();

        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'refusee'])
            ->assertStatus(422)->assertJsonPath('message', "Cette candidature est acceptée : utilisez « Annuler l'acceptation » et indiquez le motif.");

        $this->actingAs($this->patron, 'api')->postJson("/api/candidature/{$c->id}/annuler-acceptation", ['motif' => 'Le poste a été supprimé.'])->assertOk();
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'acceptee'])->assertStatus(422);
        $this->actingAs($this->patron, 'api')->postJson("/api/candidature/{$c->id}/annuler-acceptation", ['motif' => 'Le poste a été supprimé.'])->assertStatus(422);
    }

    public function test_le_candidat_ne_peut_pas_annuler_et_l_admin_peut(): void
    {
        $c = $this->accepter();

        $this->actingAs($this->etudiant, 'api')->postJson("/api/candidature/{$c->id}/annuler-acceptation", ['motif' => 'Je ne suis plus disponible.'])
            ->assertStatus(403);
        $this->actingAs($this->admin, 'api')->postJson("/api/candidature/{$c->id}/annuler-acceptation", ['motif' => "Offre retirée par l'équipe."])
            ->assertOk();
    }

    /* ---------------- Bloquer / débloquer ---------------- */

    public function test_bloquer_demande_un_motif_et_une_entreprise_validee(): void
    {
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/entreprises/{$this->patron->id}/bloquer", [])
            ->assertStatus(422)->assertJsonPath('errors.motif.0', "Indiquez le motif du blocage : il sera envoyé à l'entreprise.");

        $this->entreprise->update(['statut' => 'en_cours']);
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/entreprises/{$this->patron->id}/bloquer", ['motif' => 'Offres trompeuses signalées.'])
            ->assertStatus(422);
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/entreprises/{$this->patron->id}/debloquer")->assertStatus(422);
    }

    public function test_seul_l_admin_bloque(): void
    {
        $this->actingAs($this->patron, 'api')->putJson("/api/admin/entreprises/{$this->patron->id}/bloquer", ['motif' => 'Offres trompeuses signalées.'])
            ->assertStatus(403);
        $this->assertSame('valider', $this->entreprise->fresh()->statut);
    }

    public function test_bloquer_coupe_l_acces_cache_les_offres_puis_debloquer_rend_tout(): void
    {
        $motif = 'Offres trompeuses signalées par plusieurs candidats.';
        $this->getJson('/api/offre')->assertJsonFragment(['titre' => 'Stage comptable']);

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/entreprises/{$this->patron->id}/bloquer", ['motif' => $motif])
            ->assertOk()->assertJsonPath('entreprise.statut', 'bloque');
        $this->assertSame('bloquee', $this->entreprise->historique()->reorder()->latest('id')->first()->action);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com') && $m->objet === 'Votre compte entreprise est bloqué');

        // Offres masquées, connexion refusée avec le motif
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/offre')->assertJsonMissing(['titre' => 'Stage comptable']);
        $this->getJson("/api/public/offres/{$this->offre->id}")->assertStatus(404);
        $connexion = $this->postJson('/api/login', ['email' => 'rh@exemple.com', 'password' => $this->mdp, 'espace' => 'pro']);
        $connexion->assertStatus(403)->assertJsonPath('statut_entreprise', 'bloque');
        $this->assertStringContainsString($motif, $connexion->json('error'));

        // Session déjà ouverte : coupée partout, sauf la déconnexion
        $this->actingAs($this->patron->fresh(), 'api')->getJson('/api/candidature')
            ->assertStatus(403)->assertJsonPath('statut_entreprise', 'bloque');
        $this->actingAs($this->patron->fresh(), 'api')->getJson('/api/entreprise/me/offres')->assertStatus(403);

        // Une entreprise bloquée ne se « refuse » pas et ne se « valide » pas : on la débloque
        $this->actingAs($this->admin, 'api')->putJson("/api/refuserentreprise/{$this->patron->id}")->assertStatus(422);

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/entreprises/{$this->patron->id}/debloquer")
            ->assertOk()->assertJsonPath('entreprise.statut', 'valider');
        $this->assertSame('debloquee', $this->entreprise->historique()->reorder()->latest('id')->first()->action);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com') && $m->objet === 'Votre compte entreprise est débloqué');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/offre')->assertJsonFragment(['titre' => 'Stage comptable']);
        $this->actingAs($this->patron->fresh(), 'api')->getJson('/api/entreprise/me/offres')->assertOk();
    }

    public function test_suspendre_depuis_la_moderation_bloque_l_entreprise(): void
    {
        Moderation::decider($this->offre, 'suspendre', 'Demande de frais aux candidats.', $this->admin);

        $this->assertSame('bloque', $this->entreprise->fresh()->statut);
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/entreprises/{$this->patron->id}/debloquer")->assertOk();
    }
}
