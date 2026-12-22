<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\Profile;
use App\Models\User;
use App\Models\VerificationIdentite;
use App\Services\Moderation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Lot A3.2 : publier un petit boulot (particulier vérifié ou entreprise validée),
 * vérification de la première mission, limites, page publique et blocage des comptes candidats.
 */
class PetitsBoulotsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $awa;
    private User $patron;
    private string $mdp;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->mdp = 'Aa1-' . bin2hex(random_bytes(8));
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => 'x', 'role' => 'admin']);
        $this->awa = User::create(['email' => 'awa@exemple.com', 'password' => $this->mdp, 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $this->awa->id, 'prenom' => 'Awa', 'nom' => 'Camara', 'ville' => 'Conakry', 'telephone' => '+224 620 00 00 01']);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => 'x', 'role' => 'entreprise']);
        Entreprise::create(['user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
                            'contact' => '+224 620 00 00 00', 'statut' => 'valider']);
    }

    private function verifier(User $user): void
    {
        VerificationIdentite::create(['user_id' => $user->id, 'type_piece' => 'cni', 'statut' => VerificationIdentite::VERIFIEE,
                                      'soumis_le' => now(), 'decide_le' => now()]);
    }

    private function mission(array $champs = []): array
    {
        return [
            'titre' => 'Aide pour un déménagement',
            'description' => 'Porter des cartons du 2e étage jusqu\'au camion, samedi matin, à Kaloum.',
            'categorie' => 'demenagement', 'pays' => 'Guinée', 'ville' => 'Conakry', 'quartier' => 'Kaloum',
            'debut_le' => now()->addDays(3)->setTime(8, 0)->toIso8601String(),
            'fin_le' => now()->addDays(3)->setTime(12, 0)->toIso8601String(),
            'nombre_personnes' => 2, 'salaire' => 100000, 'devise' => 'GNF', 'salaire_periode' => 'mission',
            ...$champs,
        ];
    }

    private function publier(User $user, array $champs = [])
    {
        return $this->actingAs($user, 'api')->postJson('/api/petits-boulots', $this->mission($champs));
    }

    public function test_un_particulier_doit_d_abord_faire_verifier_son_identite(): void
    {
        $this->actingAs($this->awa, 'api')->getJson('/api/petits-boulots/mes')
            ->assertOk()->assertJsonPath('identite_verifiee', false)->assertJsonPath('limites.max_en_ligne', 3);
        $this->publier($this->awa)->assertStatus(403)->assertJsonPath('identite_requise', true);
        $this->assertSame(0, Offre::count());

        // L'admin ne publie pas de petit boulot
        $this->publier($this->admin)->assertStatus(403);
    }

    public function test_les_champs_sont_controles(): void
    {
        $this->verifier($this->awa);
        $debut = now()->addDays(2)->setTime(9, 0);

        $this->publier($this->awa, ['salaire' => null])->assertStatus(422)->assertJsonValidationErrors('salaire');
        $this->publier($this->awa, ['salaire_periode' => 'mois'])->assertStatus(422)->assertJsonValidationErrors('salaire_periode');
        $this->publier($this->awa, ['nombre_personnes' => 11])->assertStatus(422)->assertJsonValidationErrors('nombre_personnes');
        $this->publier($this->awa, ['categorie' => 'jeux'])->assertStatus(422)->assertJsonValidationErrors('categorie');
        $this->publier($this->awa, ['ville' => null])->assertStatus(422)->assertJsonValidationErrors('ville');
        $this->publier($this->awa, ['debut_le' => now()->subHour()->toIso8601String()])->assertStatus(422)->assertJsonValidationErrors('debut_le');
        $this->publier($this->awa, ['debut_le' => $debut->toIso8601String(), 'fin_le' => $debut->copy()->addMinutes(30)->toIso8601String()])
            ->assertStatus(422)->assertJsonValidationErrors('fin_le');
        $this->publier($this->awa, ['debut_le' => $debut->toIso8601String(), 'fin_le' => $debut->copy()->addDays(31)->toIso8601String()])
            ->assertStatus(422)->assertJsonValidationErrors('fin_le');
        $this->assertSame(0, Offre::count());

        // À distance : la ville n'est pas demandée
        $this->publier($this->awa, ['ville' => null, 'a_distance' => true, 'categorie' => 'informatique'])->assertCreated();
        $this->assertSame('teletravail', Offre::first()->mode_travail);
    }

    public function test_la_premiere_mission_est_verifiee_puis_la_page_publique_montre_un_nom_court(): void
    {
        $this->verifier($this->awa);
        $reponse = $this->publier($this->awa)->assertCreated()->assertJsonPath('en_verification', true)
            ->assertJsonPath('petit_boulot.etat', 'en_verification');
        $offre = Offre::findOrFail($reponse->json('petit_boulot.id'));
        $this->assertSame(Offre::TYPE_PETIT_BOULOT, $offre->type);
        $this->assertSame('4 h', $offre->duree);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('admin@exemple.com') && str_contains($m->objet, 'Petit boulot à vérifier'));

        // Pas en ligne avant la décision de l'admin
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/offre')->assertJsonMissing(['titre' => 'Aide pour un déménagement']);
        $this->getJson("/api/public/offres/{$offre->id}")->assertStatus(404);
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/signalements')->assertOk()
            ->assertJsonPath('offres.0.particulier.premiere_mission', true)->assertJsonPath('offres.0.particulier.email', 'awa@exemple.com');

        Moderation::decider($offre, 'retablir', null, $this->admin);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com') && str_contains($m->objet, 'est en ligne'));

        // Page publique : prénom, initiale et ville ; jamais l'email ni le nom complet
        $this->app['auth']->forgetGuards();
        $page = $this->getJson("/api/public/offres/{$offre->id}")->assertOk()
            ->assertJsonPath('publie_par.nom', 'Awa C.')->assertJsonPath('publie_par.ville', 'Conakry')
            ->assertJsonPath('publie_par.identite_verifiee', true)->assertJsonPath('entreprise_nom', 'Awa C.')
            ->assertJsonPath('nombre_personnes', 2)->assertJsonPath('salaire_periode', 'mission');
        $this->assertStringNotContainsString('awa@exemple.com', $page->getContent());
        $this->assertStringNotContainsString('Camara', $page->getContent());
        $liste = $this->getJson('/api/offre')->assertOk()->assertJsonFragment(['titre' => 'Aide pour un déménagement']);
        $this->assertStringNotContainsString('awa@exemple.com', $liste->getContent());
        $this->assertStringNotContainsString('Camara', $liste->getContent());

        // Mission suivante sans mot suspect : en ligne tout de suite ; avec un mot suspect : vérifiée
        $this->publier($this->awa, ['titre' => 'Cours de maths niveau collège'])->assertCreated()->assertJsonPath('en_verification', false);
        $this->publier($this->awa, ['titre' => 'Ménage', 'description' => 'Ménage complet de la maison, frais de dossier de 50 000 GNF à payer avant.'])
            ->assertCreated()->assertJsonPath('en_verification', true);
    }

    public function test_limites_trois_en_ligne_et_cinq_par_semaine(): void
    {
        $this->verifier($this->awa);
        for ($i = 1; $i <= 3; $i++) {
            $this->publier($this->awa, ['titre' => "Mission numéro {$i}"])->assertCreated();
        }
        $this->publier($this->awa, ['titre' => 'Mission numéro 4'])->assertStatus(422);

        // Une mission retirée par la personne libère une place, mais compte dans la semaine
        $id = Offre::where('titre', 'Mission numéro 1')->value('id');
        $this->actingAs($this->awa, 'api')->deleteJson("/api/petits-boulots/{$id}")->assertOk();
        $this->publier($this->awa, ['titre' => 'Mission numéro 4'])->assertCreated();
        $id = Offre::where('titre', 'Mission numéro 2')->value('id');
        $this->actingAs($this->awa, 'api')->deleteJson("/api/petits-boulots/{$id}")->assertOk();
        $this->publier($this->awa, ['titre' => 'Mission numéro 5'])->assertCreated();
        $id = Offre::where('titre', 'Mission numéro 3')->value('id');
        $this->actingAs($this->awa, 'api')->deleteJson("/api/petits-boulots/{$id}")->assertOk();
        $this->publier($this->awa, ['titre' => 'Mission numéro 6'])->assertStatus(422)->assertJsonFragment(['message' => 'Vous avez publié 5 petits boulots en 7 jours : c\'est le maximum. Réessayez dans quelques jours.']);
    }

    public function test_la_mission_disparait_a_l_heure_de_son_debut(): void
    {
        $this->verifier($this->awa);
        $id = $this->publier($this->awa)->json('petit_boulot.id');
        Moderation::decider(Offre::find($id), 'retablir', null, $this->admin);

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/offres/{$id}")->assertOk()->assertJsonPath('statut', 'en_attente');

        $this->travelTo(now()->addDays(3)->setTime(8, 1));
        $this->getJson("/api/public/offres/{$id}")->assertStatus(404);
        $this->getJson('/api/offre')->assertJsonMissing(['titre' => 'Aide pour un déménagement']);
        $this->actingAs($this->awa, 'api')->getJson('/api/petits-boulots/mes')->assertJsonPath('petits_boulots.0.etat', 'commence');
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/{$id}", $this->mission())->assertStatus(422);
    }

    public function test_une_entreprise_validee_publie_sans_piece_et_garde_ses_pages_a_part(): void
    {
        $this->publier($this->patron)->assertCreated()->assertJsonPath('en_verification', false);
        $offre = Offre::firstOrFail();
        $this->assertNull($offre->user_id);

        // Pas dans « Mes offres », ni modifiable par le formulaire classique
        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/offres')->assertOk()->assertJsonCount(0);
        $this->actingAs($this->patron, 'api')->putJson("/api/offre/{$offre->id}", ['titre' => 'x'])->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/offres/{$offre->id}")->assertOk()->assertJsonPath('entreprise_nom', 'Atelier test')
            ->assertJsonPath('publie_par', null);

        // Les candidatures arrivent avec le lot A3.3
        $this->actingAs($this->awa, 'api')->postJson('/api/postuler', ['offre_id' => $offre->id, 'lettre_motivation' => str_repeat('Motivée ', 5)])
            ->assertStatus(422);
    }

    public function test_modifier_et_retirer_seulement_ses_propres_petits_boulots(): void
    {
        $this->verifier($this->awa);
        $id = $this->publier($this->awa)->json('petit_boulot.id');

        $this->actingAs($this->patron, 'api')->putJson("/api/petits-boulots/{$id}", $this->mission())->assertStatus(404);
        $this->actingAs($this->patron, 'api')->deleteJson("/api/petits-boulots/{$id}")->assertStatus(404);

        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/{$id}", $this->mission(['nombre_personnes' => 3, 'salaire_periode' => 'heure']))
            ->assertOk()->assertJsonPath('petit_boulot.nombre_personnes', 3)->assertJsonPath('petit_boulot.salaire_periode', 'heure')
            // La première mission reste en vérification après une modification
            ->assertJsonPath('petit_boulot.etat', 'en_verification');

        $this->actingAs($this->awa, 'api')->deleteJson("/api/petits-boulots/{$id}")->assertOk();
        $this->assertSame(0, Offre::count());
    }

    public function test_bloquer_un_candidat_coupe_l_acces_et_cache_ses_petits_boulots(): void
    {
        $this->verifier($this->awa);
        $id = $this->publier($this->awa)->json('petit_boulot.id');
        Moderation::decider(Offre::find($id), 'retablir', null, $this->admin);
        $motif = 'Annonces trompeuses signalées par plusieurs personnes.';

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/candidats/{$this->awa->id}/bloquer", ['motif' => 'Court'])
            ->assertStatus(422)->assertJsonValidationErrors('motif');
        $this->actingAs($this->awa, 'api')->putJson("/api/admin/candidats/{$this->awa->id}/bloquer", ['motif' => $motif])->assertStatus(403);
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/candidats/{$this->patron->id}/bloquer", ['motif' => $motif])->assertStatus(404);

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/candidats/{$this->awa->id}/bloquer", ['motif' => $motif])->assertOk();
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com') && $m->objet === 'Votre compte est bloqué');
        $this->actingAs($this->admin, 'api')->getJson('/api/etudiantliste')->assertOk()
            ->assertJsonPath('liste_des_etudiants.0.motif_blocage', $motif);

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/offres/{$id}")->assertStatus(404);
        $connexion = $this->postJson('/api/login', ['email' => 'awa@exemple.com', 'password' => $this->mdp, 'espace' => 'candidat']);
        $connexion->assertStatus(403)->assertJsonPath('compte_bloque', true);
        $this->assertStringContainsString($motif, $connexion->json('error'));
        $this->actingAs($this->awa->fresh(), 'api')->getJson('/api/petits-boulots/mes')->assertStatus(403)->assertJsonPath('compte_bloque', true);

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/candidats/{$this->awa->id}/debloquer")->assertOk();
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com') && $m->objet === 'Votre compte est débloqué');
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/candidats/{$this->awa->id}/debloquer")->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/offres/{$id}")->assertOk();
        $this->actingAs($this->awa->fresh(), 'api')->getJson('/api/petits-boulots/mes')->assertOk();
    }

    public function test_suspendre_un_petit_boulot_bloque_le_particulier(): void
    {
        $this->verifier($this->awa);
        $id = $this->publier($this->awa)->json('petit_boulot.id');

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/signalements/{$id}/decision", ['decision' => 'suspendre', 'motif' => 'Demande de frais.'])
            ->assertOk();
        $this->assertNotNull($this->awa->fresh()->bloque_le);
        $this->assertSame(Offre::MODERATION_RETIREE, Offre::find($id)->moderation);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com') && $m->objet === 'Votre compte est bloqué');
    }
}
