<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\Signalement;
use App\Models\User;
use App\Support\DetectionArnaque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Lot Confiance : signalements, détection des arnaques, décisions de l'admin
 * et rémunération obligatoire.
 */
class ConfianceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function utilisateur(string $role): User
    {
        return User::create(['email' => uniqid($role) . '@exemple.com', 'password' => 'x', 'role' => $role]);
    }

    private function entreprise(string $statut = 'valider'): Entreprise
    {
        return Entreprise::create([
            'user_id' => $this->utilisateur('entreprise')->id, 'nom_entreprise' => 'Entreprise test',
            'secteur_activite' => 'Informatique', 'contact' => '+224 620 00 00 00', 'statut' => $statut,
        ]);
    }

    private function offre(array $champs = []): Offre
    {
        // Les champs de vérification ne sont pas « fillable » : on les force
        $moderation = array_intersect_key($champs, array_flip(['moderation', 'signaux_acceptes']));

        $offre = Offre::create([
            'titre' => 'Comptable', 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(),
            'entreprise_id' => $this->entreprise()->id,
            ...array_diff_key($champs, $moderation),
        ]);
        $offre->forceFill($moderation)->save();

        return $offre;
    }

    private function donneesOffre(array $champs = []): array
    {
        return [
            'titre' => 'Assistant commercial', 'description' => 'Accueil et suivi des clients.', 'duree' => '12 mois',
            'type' => 'emploi', 'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry',
            'remuneration' => 'montant', 'salaire' => 2500000, 'salaire_max' => 3500000, 'salaire_periode' => 'mois', 'devise' => 'GNF',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonths(2)->toDateString(),
            ...$champs,
        ];
    }

    /* ---------------- Détection ---------------- */

    public function test_la_detection_trouve_les_signaux_sans_tenir_compte_des_accents(): void
    {
        $this->assertSame(['frais de dossier'], DetectionArnaque::trouver('Des FRAIS  DE DOSSIER sont à prévoir'));
        $this->assertSame(['dépôt de garantie'], DetectionArnaque::trouver('Un depot de garantie est demandé'));
        $this->assertSame([], DetectionArnaque::trouver('Poste de comptable à Conakry, salaire motivant.'));
    }

    public function test_un_numero_pres_d_une_demande_d_argent_est_detecte_mais_pas_un_salaire(): void
    {
        $this->assertContains(DetectionArnaque::SIGNAL_NUMERO,
            DetectionArnaque::trouver('Envoyez 50 000 par Orange Money au 622 11 22 33 pour réserver votre place.'));
        $this->assertSame([], DetectionArnaque::trouver('Contact RH : 622 11 22 33. Entretien à Kaloum.'));
        $this->assertSame([], DetectionArnaque::trouver('Salaire : 15 000 000 GNF, versement le 30 de chaque mois.'));
    }

    public function test_l_admin_peut_modifier_la_liste_des_signaux(): void
    {
        $admin = $this->utilisateur('admin');

        $this->actingAs($admin, 'api')->putJson('/api/admin/signaux-arnaque', ['signaux' => ['achat du kit', 'achat du kit', '  ']])
            ->assertStatus(422); // signal vide refusé

        $this->actingAs($admin, 'api')->putJson('/api/admin/signaux-arnaque', ['signaux' => ['achat du kit', 'achat du kit']])
            ->assertOk()->assertJsonPath('signaux', ['achat du kit']);
        $this->assertSame(['achat du kit'], DetectionArnaque::trouver("L'achat du kit est obligatoire"));
        $this->assertSame([], DetectionArnaque::trouver('Frais de dossier'));
    }

    public function test_la_liste_des_signaux_n_est_jamais_publique(): void
    {
        $this->getJson('/api/parametres')->assertOk()->assertJsonMissingPath('signaux_arnaque');
        $this->getJson('/api/admin/signaux-arnaque')->assertUnauthorized();
        $this->actingAs($this->utilisateur('etudiant'), 'api')->getJson('/api/admin/signaux-arnaque')->assertForbidden();
    }

    /* ---------------- Publication ---------------- */

    public function test_une_offre_suspecte_est_mise_en_verification_a_la_publication(): void
    {
        $entreprise = $this->entreprise();
        $admin = $this->utilisateur('admin');

        $reponse = $this->actingAs($entreprise->user, 'api')->postJson('/api/offre', $this->donneesOffre([
            'description' => 'Poste ouvert. Frais de dossier : 100 000 GNF à verser avant l\'entretien.',
        ]))->assertCreated()->assertJsonPath('en_verification', true);

        $offre = Offre::find($reponse->json('offre.id'));
        $this->assertSame(Offre::MODERATION_EN_VERIFICATION, $offre->moderation);
        $this->assertStringContainsString('frais de dossier', $offre->moderation_motif);
        // Le motif reste interne : ni l'entreprise ni le public ne le voient
        $this->assertArrayNotHasKey('moderation_motif', $reponse->json('offre'));
        $this->getJson("/api/public/offres/{$offre->id}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/offre')->json());
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo($admin->email));
    }

    public function test_une_offre_normale_est_publiee_tout_de_suite(): void
    {
        $entreprise = $this->entreprise();

        $this->actingAs($entreprise->user, 'api')->postJson('/api/offre', $this->donneesOffre())
            ->assertCreated()->assertJsonPath('en_verification', false)
            ->assertJsonPath('offre.remuneration', 'montant')->assertJsonPath('offre.salaire_periode', 'mois');

        $this->assertCount(1, $this->getJson('/api/offre')->json());
    }

    public function test_l_admin_n_est_pas_soumis_a_la_detection(): void
    {
        $this->actingAs($this->utilisateur('admin'), 'api')->postJson('/api/offre', $this->donneesOffre([
            'type' => 'bourse', 'organisme' => 'Fondation', 'lien_candidature' => 'https://exemple.org',
            'description' => 'Aucun frais de dossier.', 'pays' => 'France',
        ]))->assertCreated()->assertJsonPath('en_verification', false);
    }

    /* ---------------- Rémunération ---------------- */

    public function test_la_remuneration_est_obligatoire_sauf_pour_une_bourse(): void
    {
        $regles = Offre::reglesRemuneration('emploi');

        $this->assertTrue(validator([], $regles)->fails());
        $this->assertFalse(validator(['remuneration' => 'a_negocier'], $regles)->fails());
        $this->assertTrue(validator(['remuneration' => 'non_remunere'], $regles)->fails()); // réservé aux stages
        $this->assertFalse(validator(['remuneration' => 'non_remunere'], Offre::reglesRemuneration('stage'))->fails());
        $this->assertTrue(validator(['remuneration' => 'montant', 'salaire' => 1000], $regles)->fails()); // devise et période manquantes
        $this->assertFalse(validator(['remuneration' => 'montant', 'salaire' => 1000, 'devise' => 'GNF', 'salaire_periode' => 'mois'], $regles)->fails());
        $this->assertTrue(validator(['remuneration' => 'montant', 'salaire' => 1000, 'salaire_max' => 500, 'devise' => 'GNF', 'salaire_periode' => 'mois'], $regles)->fails());
        $this->assertSame([], Offre::reglesRemuneration('bourse'));
    }

    public function test_a_negocier_efface_le_montant(): void
    {
        $donnees = Offre::preparerSelonType(['remuneration' => 'a_negocier', 'salaire' => 1000, 'devise' => 'GNF', 'salaire_periode' => 'mois'], 'emploi');

        $this->assertNull($donnees['salaire']);
        $this->assertNull($donnees['devise']);
        $this->assertNull($donnees['salaire_periode']);
        $this->assertNull(Offre::preparerSelonType(['remuneration' => 'montant', 'salaire' => 1000], 'emploi')['salaire_max']);
    }

    public function test_une_ancienne_offre_sans_remuneration_reste_visible(): void
    {
        $this->offre(['remuneration' => null]);

        $this->assertCount(1, $this->getJson('/api/offre')->json());
    }

    /* ---------------- Signalements ---------------- */

    public function test_trois_signalements_cachent_l_offre(): void
    {
        $offre = $this->offre();

        foreach (range(1, 2) as $i) {
            $this->actingAs($this->utilisateur('etudiant'), 'api')
                ->postJson("/api/offres/{$offre->id}/signaler", ['motif' => 'demande_argent'])->assertCreated();
        }
        $this->assertSame(Offre::MODERATION_PUBLIEE, $offre->fresh()->moderation);

        $this->actingAs($this->utilisateur('entreprise'), 'api')
            ->postJson("/api/offres/{$offre->id}/signaler", ['motif' => 'autre', 'precision' => 'Numéro douteux'])->assertCreated();

        $this->assertSame(Offre::MODERATION_EN_VERIFICATION, $offre->fresh()->moderation);
        $this->getJson("/api/public/offres/{$offre->id}")->assertNotFound();
    }

    public function test_on_ne_signale_qu_une_fois_et_pas_sa_propre_offre(): void
    {
        $offre = $this->offre();
        $etudiant = $this->utilisateur('etudiant');

        $this->actingAs($etudiant, 'api')->postJson("/api/offres/{$offre->id}/signaler", ['motif' => 'offre_trompeuse'])->assertCreated();
        $this->actingAs($etudiant, 'api')->postJson("/api/offres/{$offre->id}/signaler", ['motif' => 'offre_trompeuse'])->assertStatus(409);
        $this->actingAs($offre->entreprise->user, 'api')->postJson("/api/offres/{$offre->id}/signaler", ['motif' => 'autre', 'precision' => 'x'])->assertForbidden();
        $this->actingAs($this->utilisateur('etudiant'), 'api')->postJson("/api/offres/{$offre->id}/signaler", ['motif' => 'autre'])->assertStatus(422);
        $this->assertSame(1, Signalement::count());
    }

    public function test_il_faut_etre_connecte_pour_signaler(): void
    {
        $offre = $this->offre();

        $this->postJson("/api/offres/{$offre->id}/signaler", ['motif' => 'demande_argent'])->assertUnauthorized();
        $this->assertSame(0, Signalement::count());
    }

    public function test_on_ne_postule_pas_a_une_offre_en_verification(): void
    {
        $offre = $this->offre(['moderation' => Offre::MODERATION_EN_VERIFICATION]);

        $this->actingAs($this->utilisateur('etudiant'), 'api')->postJson('/api/postuler', [
            'offre_id' => $offre->id, 'lettre_motivation' => str_repeat('Motivation ', 5),
        ])->assertNotFound();
    }

    /* ---------------- Décisions de l'admin ---------------- */

    public function test_retablir_remet_l_offre_en_ligne_et_accepte_les_mots_detectes(): void
    {
        $offre = $this->offre(['description' => 'Aucun frais de dossier ne sera demandé.', 'moderation' => Offre::MODERATION_EN_VERIFICATION]);
        $etudiant = $this->utilisateur('etudiant');
        Signalement::create(['offre_id' => $offre->id, 'user_id' => $etudiant->id, 'motif' => 'demande_argent']);
        $admin = $this->utilisateur('admin');

        $this->actingAs($admin, 'api')->getJson('/api/admin/signalements')->assertOk()
            ->assertJsonPath('offres.0.id', $offre->id)->assertJsonPath('offres.0.signalements.0.libelle', "Demande d'argent");

        $this->actingAs($admin, 'api')->postJson("/api/admin/signalements/{$offre->id}/decision", ['decision' => 'retablir'])->assertOk();

        $offre->refresh();
        $this->assertSame(Offre::MODERATION_PUBLIEE, $offre->moderation);
        $this->assertSame(['frais de dossier'], $offre->signaux_acceptes);
        $this->assertSame(Signalement::STATUT_TRAITE, Signalement::first()->statut);
        $this->assertCount(0, $this->actingAs($admin, 'api')->getJson('/api/admin/signalements')->json('offres'));
        $this->assertCount(1, $this->actingAs($admin, 'api')->getJson('/api/admin/signalements?vue=traitees')->json('offres'));

        // Une modification par l'entreprise ne la remet pas en vérification pour le même mot
        $this->actingAs($offre->entreprise->user, 'api')->putJson("/api/offre/{$offre->id}", $this->donneesOffre([
            'titre' => 'Comptable confirmé', 'description' => 'Aucun frais de dossier ne sera demandé.',
        ]))->assertOk()->assertJsonPath('en_verification', false);
    }

    public function test_suspendre_retire_l_offre_et_cache_toute_l_entreprise(): void
    {
        $offre = $this->offre();
        $autre = $this->offre(['titre' => 'Autre', 'entreprise_id' => $offre->entreprise_id]);
        $admin = $this->utilisateur('admin');

        $this->actingAs($admin, 'api')->postJson("/api/admin/signalements/{$offre->id}/decision", ['decision' => 'suspendre'])
            ->assertStatus(422); // motif obligatoire

        $this->actingAs($admin, 'api')->postJson("/api/admin/signalements/{$offre->id}/decision", [
            'decision' => 'suspendre', 'motif' => "Demande d'argent aux candidats",
        ])->assertOk();

        $this->assertSame(Offre::MODERATION_RETIREE, $offre->fresh()->moderation);
        $this->assertSame('annuler', $offre->entreprise->fresh()->statut);
        $this->getJson("/api/public/offres/{$autre->id}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/offre')->json());
    }

    public function test_seul_l_admin_decide(): void
    {
        $offre = $this->offre();

        $this->actingAs($this->utilisateur('etudiant'), 'api')
            ->postJson("/api/admin/signalements/{$offre->id}/decision", ['decision' => 'retirer'])->assertForbidden();
        $this->actingAs($offre->entreprise->user, 'api')->getJson('/api/admin/signalements')->assertForbidden();
    }
}
