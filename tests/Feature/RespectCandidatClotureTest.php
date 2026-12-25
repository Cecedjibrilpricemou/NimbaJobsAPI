<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\User;
use App\Services\RespectCandidat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Lot 2.1 — Respect du candidat : date limite, clôture manuelle,
 * 7 jours laissés à l'entreprise puis réponse automatique au candidat.
 */
class RespectCandidatClotureTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $autrePatron;
    private User $candidat;
    private Entreprise $entreprise;
    private Offre $offre;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->candidat = User::create(['email' => 'candidat@exemple.com', 'password' => 'x', 'role' => 'etudiant']);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => 'x', 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->autrePatron = User::create(['email' => 'autre@exemple.com', 'password' => 'x', 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
        ]);
        Entreprise::create([
            'user_id' => $this->autrePatron->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'Commerce',
            'contact' => '+224 620 00 00 01', 'statut' => 'valider',
        ]);
        $this->offre = $this->offre();
    }

    private function offre(array $champs = []): Offre
    {
        return Offre::create([
            'titre' => 'Stage comptable ' . uniqid(), 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage',
            'remuneration' => 'a_negocier', 'entreprise_id' => $this->entreprise->id,
            'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addMonths(6)->toDateString(),
            ...$champs,
        ]);
    }

    private function candidature(Offre $offre, string $status = Candidature::STATUS_EN_ATTENTE, array $champs = []): Candidature
    {
        $user = User::create(['email' => uniqid('c') . '@exemple.com', 'password' => 'x', 'role' => 'etudiant']);
        return Candidature::create([
            'user_id' => $user->id, 'offre_id' => $offre->id, 'status' => $status,
            'lettre_motivation' => 'Je suis très motivé par ce poste.', 'cv' => 'cvs/test.pdf', ...$champs,
        ]);
    }

    /* ---------------- Date limite ---------------- */

    public function test_la_date_limite_par_defaut_est_la_date_de_debut(): void
    {
        $this->assertSame($this->offre->date_debut->toDateString(), $this->offre->limiteCandidature()->toDateString());
        $this->assertFalse($this->offre->candidaturesCloses());

        $this->travelTo(now()->addDays(21));
        $this->assertTrue($this->offre->fresh()->candidaturesCloses());
        $this->getJson("/api/public/offres/{$this->offre->id}")->assertJsonPath('candidatures_closes', true);
    }

    public function test_une_bourse_reste_ouverte_jusqu_a_sa_date_de_fin(): void
    {
        $bourse = $this->offre(['type' => 'bourse', 'remuneration' => null,
            'date_debut' => now()->subDays(5)->toDateString(), 'date_fin' => now()->addDays(10)->toDateString()]);
        $this->assertFalse($bourse->candidaturesCloses());
        $this->assertSame(substr((string) $bourse->date_fin, 0, 10), $bourse->limiteCandidature()->toDateString());

        $this->travelTo(now()->addDays(11));
        $this->assertTrue($bourse->fresh()->candidaturesCloses());
    }

    public function test_on_ne_peut_plus_postuler_apres_la_date_limite(): void
    {
        $offre = $this->offre(['date_limite_candidature' => now()->addDays(2)->toDateString()]);
        $this->travelTo(now()->addDays(3));

        $this->actingAs($this->candidat, 'api')->post('/api/postuler', [
            'offre_id' => $offre->id, 'lettre_motivation' => 'Je suis très motivé par ce stage de comptabilité.',
            'cv' => UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('message', 'Les candidatures sont closes pour cette offre.');
    }

    public function test_la_date_limite_se_choisit_a_la_publication(): void
    {
        $donnees = [
            'titre' => 'Développeur web', 'description' => 'Création de sites', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi', 'remuneration' => 'a_negocier',
            'date_debut' => now()->addMonth()->toDateString(), 'date_fin' => now()->addMonths(7)->toDateString(),
        ];
        $this->actingAs($this->patron, 'api')->postJson('/api/offre', [...$donnees, 'date_limite_candidature' => now()->subDay()->toDateString()])
            ->assertStatus(422)->assertJsonPath('errors.date_limite_candidature.0', 'La date limite de candidature ne peut pas être dans le passé.');

        $limite = now()->addDays(10)->toDateString();
        $this->actingAs($this->patron, 'api')->postJson('/api/offre', [...$donnees, 'date_limite_candidature' => $limite])
            ->assertCreated()->assertJsonPath('offre.limite_candidature', $limite);
    }

    /* ---------------- Clôture manuelle ---------------- */

    public function test_l_entreprise_cloture_ses_candidatures(): void
    {
        $this->candidature($this->offre);
        $this->candidature($this->offre, Candidature::STATUS_REFUSEE);

        $this->actingAs($this->autrePatron, 'api')->postJson("/api/offre/{$this->offre->id}/cloturer")->assertNotFound();

        $this->actingAs($this->patron, 'api')->postJson("/api/offre/{$this->offre->id}/cloturer")->assertOk()
            ->assertJsonPath('en_attente', 1)
            ->assertJsonPath('message', '1 candidat attend une réponse : vous avez 7 jours pour leur répondre. Ensuite, ils recevront une réponse automatique.')
            ->assertJsonPath('offre.candidatures_closes', true);

        $this->actingAs($this->patron, 'api')->postJson("/api/offre/{$this->offre->id}/cloturer")->assertStatus(422);
        $this->actingAs($this->candidat, 'api')->post('/api/postuler', [
            'offre_id' => $this->offre->id, 'lettre_motivation' => 'Je suis très motivé par ce stage de comptabilité.',
            'cv' => UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('message', 'Les candidatures sont closes pour cette offre.');
    }

    /* ---------------- 7 jours, puis réponse automatique ---------------- */

    public function test_l_entreprise_est_prevenue_puis_les_candidats_recoivent_une_reponse_automatique(): void
    {
        $offre = $this->offre(['date_limite_candidature' => now()->addDay()->toDateString()]);
        $attente = $this->candidature($offre);
        $vue = $this->candidature($offre, Candidature::STATUS_VUE);
        $refusee = $this->candidature($offre, Candidature::STATUS_REFUSEE);

        // Date limite passée : l'entreprise est prévenue une seule fois
        $this->travelTo(now()->addDays(2));
        $this->assertSame(1, RespectCandidat::prevenirEntreprises());
        $this->assertSame(0, RespectCandidat::prevenirEntreprises());
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com')
            && str_contains(implode(' ', $m->lignes), '2 candidats attendent'));

        // Avant 7 jours : rien
        $this->assertSame(0, RespectCandidat::repondreAutomatiquement());
        $this->assertSame(Candidature::STATUS_EN_ATTENTE, $attente->fresh()->status);

        // Après 7 jours : réponse automatique, sans toucher aux candidatures déjà répondues
        $this->travelTo(now()->addDays(7));
        $this->assertSame(2, RespectCandidat::repondreAutomatiquement());
        foreach ([$attente, $vue] as $c) {
            $c->refresh();
            $this->assertSame(Candidature::STATUS_CLOTUREE, $c->status);
            $this->assertTrue($c->reponse_auto);
            $this->assertNull($c->repondue_le, 'Une réponse automatique ne compte pas comme une réponse');
            Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo($c->user->email)
                && $m->titre === 'Votre candidature est close');
        }
        $this->assertSame(Candidature::STATUS_REFUSEE, $refusee->fresh()->status);
        $this->assertSame(0, RespectCandidat::repondreAutomatiquement());

        // Le candidat a déjà reçu la réponse automatique : la candidature est close
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$attente->id}/statut", ['status' => 'refusee'])
            ->assertStatus(422);
        $this->assertSame(Candidature::STATUS_CLOTUREE, $attente->fresh()->status);
    }

    public function test_un_entretien_recent_laisse_7_jours_apres_l_entretien(): void
    {
        $this->offre->forceFill(['cloturee_le' => now()])->save();
        $entretien = $this->candidature($this->offre, Candidature::STATUS_ENTRETIEN, ['date_entretien' => now()->addDays(5)]);

        $this->travelTo(now()->addDays(8));
        $this->assertSame(0, RespectCandidat::repondreAutomatiquement());
        $this->assertSame(Candidature::STATUS_ENTRETIEN, $entretien->fresh()->status);

        $this->travelTo(now()->addDays(5));
        $this->assertSame(1, RespectCandidat::repondreAutomatiquement());
        $this->assertSame(Candidature::STATUS_CLOTUREE, $entretien->fresh()->status);
    }

    public function test_repousser_la_date_limite_rouvre_les_candidatures(): void
    {
        $offre = $this->offre(['date_limite_candidature' => now()->addDay()->toDateString()]);
        $this->travelTo(now()->addDays(2));
        RespectCandidat::prevenirEntreprises();
        $this->assertNotNull($offre->fresh()->cloture_notifiee_le);

        $this->actingAs($this->patron, 'api')->putJson("/api/offre/{$offre->id}", [
            'titre' => $offre->titre, 'description' => $offre->description, 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'remuneration' => 'a_negocier',
            'date_debut' => $offre->date_debut->toDateString(), 'date_fin' => $offre->date_fin->toDateString(),
            'date_limite_candidature' => now()->addDays(5)->toDateString(),
        ])->assertOk();

        $offre->refresh();
        $this->assertFalse($offre->candidaturesCloses());
        $this->assertNull($offre->cloture_notifiee_le);
    }

    /* ---------------- Petits boulots et suppression ---------------- */

    public function test_petit_boulot_commence_les_personnes_non_retenues_sont_prevenues(): void
    {
        $mission = $this->offre(['type' => Offre::TYPE_PETIT_BOULOT, 'debut_le' => now()->addDay(), 'fin_le' => now()->addDays(2)]);
        $attente = $this->candidature($mission);
        $retenue = $this->candidature($mission, Candidature::STATUS_RETENUE);

        $this->assertSame(0, RespectCandidat::cloturerPetitsBoulots());
        $this->travelTo(now()->addDays(1)->addHour());
        $this->assertSame(1, RespectCandidat::cloturerPetitsBoulots());
        $this->assertSame(Candidature::STATUS_CLOTUREE, $attente->fresh()->status);
        $this->assertSame(Candidature::STATUS_RETENUE, $retenue->fresh()->status);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo($attente->user->email)
            && str_contains($m->lignes[0], "vous n'avez pas été retenu(e)"));
    }

    public function test_supprimer_une_offre_previent_les_candidats_sans_reponse(): void
    {
        $attente = $this->candidature($this->offre);
        $acceptee = $this->candidature($this->offre, Candidature::STATUS_ACCEPTEE);

        $this->actingAs($this->patron, 'api')->deleteJson("/api/offre/{$this->offre->id}")->assertOk();

        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo($attente->user->email)
            && str_contains($m->lignes[0], 'a retiré l\'offre'));
        Mail::assertNotQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo($acceptee->user->email));
    }

    /* ---------------- Date de réponse et alerte ---------------- */

    public function test_la_premiere_vraie_reponse_est_datee(): void
    {
        $c = $this->candidature($this->offre);
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'vue'])->assertOk();
        $this->assertNull($c->fresh()->repondue_le);

        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", [
            'status' => 'entretien', 'date_entretien' => now()->addDays(2)->toIso8601String(), 'lieu_entretien' => 'Kaloum',
        ])->assertOk();
        $this->assertNotNull($premiere = $c->fresh()->repondue_le);

        $this->travelTo(now()->addDays(3));
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'refusee'])->assertOk();
        $this->assertTrue($premiere->equalTo($c->fresh()->repondue_le), 'Seule la première réponse compte');
    }

    public function test_alerte_des_candidatures_sans_reponse_depuis_plus_de_10_jours(): void
    {
        $ancienne = $this->candidature($this->offre);
        $this->candidature($this->offre, Candidature::STATUS_ENTRETIEN, ['date_entretien' => now()->addDays(20)]);
        $this->travelTo(now()->addDays(11));
        $this->candidature($this->offre); // récente

        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/candidatures/en-retard')
            ->assertOk()->assertJson(['total' => 1, 'jours' => 10]);
        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/offres')
            ->assertOk()->assertJsonPath('0.candidatures_en_retard_count', 1);
        $this->assertSame(11, $ancienne->fresh()->en_attente_depuis);
    }
}
