<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Mail\NotificationStage;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\ExperienceVerifiee;
use App\Models\HistoriqueActivite;
use App\Models\Offre;
use App\Models\Profile;
use App\Models\Stage;
use App\Models\User;
use App\Models\VerificationIdentite;
use App\Services\ExperiencesVerifiees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 7.1 — compétences confirmées en fin de dossier ou de petit boulot,
 * expériences vérifiées (masquables, jamais modifiables), profil métier.
 */
class ExperiencesVerifieesTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $etudiant;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => 'Fatou Camara', 'statut' => 'valider',
        ]);
        $this->etudiant = User::create(['email' => 'candidat@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $this->etudiant->id, 'prenom' => 'Mamadou', 'nom' => 'Bah', 'ville' => 'Conakry',
            'telephone' => '+224 620 00 00 02', 'competences' => ['Excel', 'Comptabilité', 'Sage']]);
    }

    private function offre(string $type = 'emploi', ?Entreprise $entreprise = null): Offre
    {
        return Offre::create([
            'titre' => 'Comptable', 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => $type, 'remuneration' => 'a_negocier',
            'date_debut' => now()->subMonths(6)->toDateString(), 'date_fin' => now()->addMonth()->toDateString(),
            'entreprise_id' => ($entreprise ?? $this->entreprise)->id,
        ]);
    }

    private function dossier(array $champs = [], ?Entreprise $entreprise = null): Stage
    {
        $offre = $this->offre('emploi', $entreprise);
        $c = Candidature::create(['user_id' => $this->etudiant->id, 'offre_id' => $offre->id, 'status' => Candidature::STATUS_ACCEPTEE,
            'lettre_motivation' => 'Je suis très motivé par ce poste.', 'cv' => 'cvs/test.pdf']);
        return Stage::create(['candidature_id' => $c->id, 'offre_id' => $offre->id, 'entreprise_id' => $offre->entreprise_id,
            'etudiant_id' => $this->etudiant->id, 'statut' => Stage::EN_COURS, 'nature' => 'emploi', 'type_contrat' => 'CDI',
            'date_debut' => now()->subMonths(5)->toDateString(), ...$champs]);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    public function test_competences_confirmees_a_la_fin_du_contrat(): void
    {
        $s = $this->dossier();
        $this->comme($this->patron)->getJson("/api/stages/{$s->id}")->assertOk()
            ->assertJsonPath('competences_proposees', ['Excel', 'Comptabilité', 'Sage']);

        $fin = ['date_fin_effective' => now()->toDateString()];
        $this->comme($this->patron)->postJson("/api/stages/{$s->id}/evaluation", $fin + ['competences' => ['a', 'b', 'c', 'd', 'e', 'f']])
            ->assertStatus(422)->assertJsonValidationErrors('competences');
        $this->comme($this->patron)->postJson("/api/stages/{$s->id}/evaluation", $fin + ['competences' => ['Excel', ' excel ', 'Sage', '', 'Gestion de la paie']])
            ->assertOk()->assertJsonPath('stage.competences_confirmees', ['Excel', 'Sage', 'Gestion de la paie']);

        $e = ExperienceVerifiee::sole();
        $this->assertSame(['emploi', 'Comptable', 'Atelier test', false], [$e->type, $e->titre, $e->structure, $e->masquee]);
        $this->assertNotNull($e->attestation_code);
        Mail::assertQueued(NotificationStage::class, fn (NotificationStage $m) => $m->hasTo('candidat@exemple.com')
            && str_contains(implode(' ', $m->lignes), 'Compétences confirmées par l\'entreprise : Excel, Sage, Gestion de la paie'));
        $ligne = HistoriqueActivite::where('action', 'competences_confirmees')->sole();
        $this->assertSame('Excel, Sage, Gestion de la paie', $ligne->details['competences']);

        // La personne voit son expérience, peut la masquer mais pas la modifier
        $this->comme($this->etudiant)->getJson('/api/experiences-verifiees')->assertOk()
            ->assertJsonPath('experiences.0.structure', 'Atelier test')->assertJsonMissingPath('experiences.0.user_id');
        $this->comme($this->etudiant)->putJson("/api/experiences-verifiees/{$e->id}", ['masquee' => true, 'titre' => 'Directeur'])->assertOk();
        $this->assertSame(['Comptable', true], [$e->fresh()->titre, $e->fresh()->masquee]);
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->comme($autre)->putJson("/api/experiences-verifiees/{$e->id}", ['masquee' => false])->assertNotFound();
    }

    public function test_le_recruteur_voit_les_experiences_non_masquees(): void
    {
        $s = $this->dossier();
        $this->comme($this->patron)->postJson("/api/stages/{$s->id}/evaluation", ['date_fin_effective' => now()->toDateString(), 'competences' => ['Excel']])->assertOk();

        // Nouvelle candidature chez une autre entreprise
        $rh2 = User::create(['email' => 'rh2@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $ent2 = Entreprise::create(['user_id' => $rh2->id, 'nom_entreprise' => 'Banque test', 'secteur_activite' => 'Finance', 'contact' => 'X', 'statut' => 'valider']);
        Candidature::create(['user_id' => $this->etudiant->id, 'offre_id' => $this->offre('emploi', $ent2)->id, 'status' => Candidature::STATUS_VUE,
            'lettre_motivation' => 'Je suis très motivé par ce poste.', 'cv' => 'cvs/test.pdf']);

        $this->comme($rh2)->getJson('/api/candidature')->assertOk()
            ->assertJsonPath('0.user.experiences_verifiees.0.competences', ['Excel'])
            ->assertJsonPath('0.user.experiences_verifiees.0.structure', 'Atelier test');

        ExperienceVerifiee::query()->update(['masquee' => true]);
        $this->comme($rh2)->getJson('/api/candidature')->assertOk()->assertJsonCount(0, '0.user.experiences_verifiees');
    }

    public function test_entreprise_non_verifiee_ne_confirme_pas(): void
    {
        $this->entreprise->update(['statut' => 'en_cours']);
        $s = $this->dossier();
        $s->update(['statut' => Stage::EVALUE, 'date_fin_effective' => now()->toDateString()]);
        $this->assertNull(ExperiencesVerifiees::depuisStage($s->fresh(), ['Excel']));
        $this->assertSame(0, ExperienceVerifiee::count());
    }

    public function test_petit_boulot_termine_avec_competences_et_recommandation(): void
    {
        $awa = User::create(['email' => 'awa@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $awa->id, 'prenom' => 'Awa', 'nom' => 'Camara', 'ville' => 'Conakry']);
        VerificationIdentite::create(['user_id' => $awa->id, 'type_piece' => 'cni', 'statut' => VerificationIdentite::VERIFIEE, 'soumis_le' => now(), 'decide_le' => now()]);
        $offre = Offre::forceCreate([
            'titre' => 'Aide pour un déménagement', 'description' => 'Porter des cartons.', 'duree' => '1 jour', 'pays' => 'Guinée', 'location' => 'Conakry',
            'type' => Offre::TYPE_PETIT_BOULOT, 'user_id' => $awa->id, 'debut_le' => now()->subHour(), 'fin_le' => now()->addHours(3),
            'mode_travail' => 'sur_site', 'remuneration' => 'a_negocier', 'moderation' => Offre::MODERATION_PUBLIEE,
        ]);
        $c = Candidature::create(['user_id' => $this->etudiant->id, 'offre_id' => $offre->id, 'status' => Candidature::STATUS_RETENUE,
            'lettre_motivation' => 'Disponible samedi.', 'cv' => null, 'retenue_le' => now()->subDay()]);

        $this->comme($awa)->getJson("/api/petits-boulots/{$offre->id}/reponses")->assertOk()
            ->assertJsonPath('reponses.0.competences_proposees', ['Excel', 'Comptabilité', 'Sage']);
        $this->comme($awa)->putJson("/api/petits-boulots/reponses/{$c->id}/terminer", ['competences' => ['a', 'b', 'c', 'd']])
            ->assertStatus(422)->assertJsonValidationErrors('competences');
        $this->comme($awa)->putJson("/api/petits-boulots/reponses/{$c->id}/terminer", ['competences' => ['Porter des charges', 'Ponctualité'], 'recommande' => true])
            ->assertOk();

        $e = ExperienceVerifiee::sole();
        $this->assertSame(['petit_boulot', 'Awa C.', ['Porter des charges', 'Ponctualité'], true],
            [$e->type, $e->structure, $e->competences, $e->recommande]);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('candidat@exemple.com')
            && str_contains(implode(' ', $m->lignes), 'Compétences confirmées : Porter des charges, Ponctualité'));
    }

    public function test_les_dossiers_deja_termines_sont_rattrapes_une_seule_fois(): void
    {
        $s = $this->dossier();
        $s->update(['statut' => Stage::EVALUE, 'date_fin_effective' => now()->toDateString(), 'attestation_code' => Stage::nouveauCode()]);
        $this->assertSame(1, ExperiencesVerifiees::rattraper());
        $this->assertSame(0, ExperiencesVerifiees::rattraper());
        $e = ExperienceVerifiee::sole();
        $this->assertNull($e->competences);
        $this->assertNull($e->confirme_le);
    }

    public function test_profil_metier_sans_cv(): void
    {
        $this->comme($this->etudiant)->putJson('/api/profile', [
            'metier' => 'Électricien', 'annees_experience' => 7, 'quartier' => 'Matoto', 'presentation_courte' => 'Installations et dépannages.',
        ])->assertOk();
        $p = $this->etudiant->profile()->first();
        $this->assertSame(['Électricien', 7, 'Matoto'], [$p->metier, $p->annees_experience, $p->quartier]);
        $this->comme($this->etudiant)->putJson('/api/profile', ['presentation_courte' => str_repeat('a', 301)])
            ->assertStatus(422)->assertJsonValidationErrors('presentation_courte', 'erreurs');
        $this->comme($this->etudiant)->putJson('/api/profile', ['annees_experience' => 99])
            ->assertStatus(422)->assertJsonValidationErrors('annees_experience', 'erreurs');
    }
}
