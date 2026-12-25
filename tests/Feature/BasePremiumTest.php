<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Abonnement;
use App\Models\DemandePaiement;
use App\Models\Entreprise;
use App\Models\JournalAbonnement;
use App\Models\Offre;
use App\Models\User;
use App\Services\Premium;
use App\Support\ParametresSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 3.1 — Base premium : 3 offres gratuites, crédits, Pass Pro / Entreprise,
 * paiement Mobile Money vérifié par l'admin, rappels et retour en Gratuit.
 */
class BasePremiumTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $admin;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['app.admin_email' => 'admin@exemple.com']);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
        ]);
        ParametresSite::enregistrer([
            'prix_pro_6' => 600000, 'prix_pro_12' => 1000000, 'prix_entreprise_12' => 3000000,
            'packs_credits' => [['credits' => 5, 'prix' => 100000], ['credits' => 15, 'prix' => 250000]],
            'paiement_orange_money' => '+224 620 11 22 33', 'paiement_mtn' => '+224 660 11 22 33',
        ]);
    }

    private function publier(array $champs = [])
    {
        return $this->actingAs($this->patron, 'api')->postJson('/api/offre', [
            'titre' => 'Stage ' . uniqid(), 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage',
            'remuneration' => 'a_negocier', 'date_debut' => now()->addDays(20)->toDateString(),
            'date_fin' => now()->addMonths(3)->toDateString(), ...$champs,
        ]);
    }

    private function demander(array $choix)
    {
        return $this->actingAs($this->patron, 'api')->postJson('/api/entreprise/me/demandes', $choix);
    }

    /* ---------------- Offre Gratuite ---------------- */

    public function test_trois_offres_ouvertes_puis_un_credit_par_offre(): void
    {
        foreach (range(1, 3) as $i) {
            $this->publier()->assertCreated();
        }
        // Une offre déjà terminée ne compte pas
        $this->publier(['date_debut' => '2025-01-01', 'date_fin' => '2025-02-01'])->assertCreated();

        $this->publier()->assertStatus(422)->assertJsonPath('code', 'limite_offres')->assertJsonPath('offres_ouvertes', 3);

        Premium::offrirCredits($this->entreprise, 2, $this->admin, 'Geste de bienvenue');
        $this->publier()->assertStatus(422)->assertJsonPath('code', 'credit_a_confirmer')->assertJsonPath('solde_credits', 2);
        $offre = $this->publier(['utiliser_credit' => true])->assertCreated()->json('offre');

        $this->assertTrue(Offre::find($offre['id'])->credit_utilise);
        $this->assertSame(1, Premium::soldeCredits($this->entreprise));
    }

    public function test_rouvrir_une_offre_terminee_compte_comme_une_offre_ouverte(): void
    {
        foreach (range(1, 3) as $i) {
            $this->publier()->assertCreated();
        }
        $ancienne = $this->publier(['date_debut' => '2025-01-01', 'date_fin' => '2025-02-01'])->json('offre');
        $corps = ['titre' => $ancienne['titre'], 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'remuneration' => 'a_negocier',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString()];
        $this->actingAs($this->patron, 'api')->putJson("/api/offre/{$ancienne['id']}", $corps)
            ->assertStatus(422)->assertJsonPath('code', 'limite_offres');
    }

    public function test_les_credits_expires_ne_comptent_plus(): void
    {
        Premium::offrirCredits($this->entreprise, 3, $this->admin, 'Partenariat école');
        $this->travelTo(now()->addMonths(12)->addDay());
        $this->assertSame(0, Premium::soldeCredits($this->entreprise));
    }

    /* ---------------- Demande, paiement, validation ---------------- */

    public function test_demande_de_pass_paiement_declare_puis_valide_par_l_admin(): void
    {
        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/abonnement')->assertOk()
            ->assertJsonPath('formule', 'gratuit')->assertJsonPath('limite_gratuite', 3)
            ->assertJsonCount(3, 'tarifs.pass')->assertJsonPath('tarifs.paiement.mtn', '+224 660 11 22 33');

        $this->demander(['objet' => 'pass', 'formule' => 'entreprise', 'duree_mois' => 6])->assertStatus(422); // pas de tarif
        $demande = $this->demander(['objet' => 'pass', 'formule' => 'pro', 'duree_mois' => 12])->assertCreated()->json('demande');
        $this->assertSame(1000000, $demande['montant']);
        $this->assertMatchesRegularExpression('/^NJ-[2-9A-HJ-NP-Z]{5}$/', $demande['reference']);

        $this->actingAs($this->patron, 'api')->postJson("/api/entreprise/me/demandes/{$demande['id']}/paiement", [
            'operateur' => 'orange', 'numero_transaction' => 'MP261225.1234.A56789',
        ])->assertOk()->assertJsonPath('demande.statut', 'a_verifier');
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('admin@exemple.com'));

        $this->actingAs($this->admin, 'api')->getJson('/api/admin/abonnements')->assertOk()
            ->assertJsonPath('compteurs.demandes', 1)->assertJsonPath('lignes.0.reference', $demande['reference']);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/demandes/{$demande['id']}/valider")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/demandes/{$demande['id']}/valider")->assertStatus(422);

        $this->assertSame('pro', Premium::formule($this->entreprise));
        $this->assertSame(24, Premium::soldeCredits($this->entreprise), '2 crédits par mois inclus dans le Pass Pro');
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com') && $m->titre === 'Merci, votre paiement est reçu');

        // Pass actif : offres illimitées
        foreach (range(1, 5) as $i) {
            $this->publier()->assertCreated();
        }
        $this->assertSame(24, Premium::soldeCredits($this->entreprise));
    }

    public function test_pack_de_credits_et_refus_avec_motif(): void
    {
        $pack = $this->demander(['objet' => 'credits', 'credits' => 15])->assertCreated()->json('demande');
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/demandes/{$pack['id']}/valider")->assertOk();
        $this->assertSame(15, Premium::soldeCredits($this->entreprise));

        $autre = $this->demander(['objet' => 'credits', 'credits' => 5])->json('demande');
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/demandes/{$autre['id']}/refuser", ['motif' => 'non'])->assertStatus(422);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/demandes/{$autre['id']}/refuser", ['motif' => 'Aucun transfert reçu avec cette référence.'])->assertOk();
        $this->assertSame(15, Premium::soldeCredits($this->entreprise));
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com') && in_array('Motif : Aucun transfert reçu avec cette référence.', $m->lignes, true));
    }

    public function test_une_entreprise_ne_voit_ni_ne_paie_la_demande_d_une_autre(): void
    {
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'Commerce', 'contact' => '+224 620 00 00 01', 'statut' => 'valider']);
        $demande = $this->demander(['objet' => 'credits', 'credits' => 5])->json('demande');

        $this->actingAs($autre, 'api')->postJson("/api/entreprise/me/demandes/{$demande['id']}/paiement", ['operateur' => 'mtn', 'numero_transaction' => 'ABC12345'])->assertNotFound();
        $this->actingAs($this->patron, 'api')->postJson('/api/admin/demandes/' . $demande['id'] . '/valider')->assertForbidden();
    }

    public function test_au_plus_trois_demandes_en_cours(): void
    {
        foreach (range(1, 3) as $i) {
            $this->demander(['objet' => 'credits', 'credits' => 5])->assertCreated();
        }
        $this->demander(['objet' => 'credits', 'credits' => 5])->assertStatus(422);
        $id = DemandePaiement::first()->id;
        $this->actingAs($this->patron, 'api')->postJson("/api/entreprise/me/demandes/{$id}/annuler")->assertOk();
        $this->demander(['objet' => 'credits', 'credits' => 5])->assertCreated();
    }

    /* ---------------- Actions de l'admin ---------------- */

    public function test_renouveler_la_meme_formule_commence_a_la_fin_du_pass(): void
    {
        $premier = Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Lancement partenaire');
        $second = Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Renouvellement offert');
        $this->assertTrue($second->debut_le->equalTo($premier->fin_le));

        // Autre formule : tout de suite, le pass Pro en cours est remplacé
        Premium::offrirPass($this->entreprise, 'entreprise', 1, $this->admin, 'Essai Entreprise');
        $this->assertSame('entreprise', Premium::formule($this->entreprise));
        $this->assertSame(Abonnement::REMPLACE, $premier->fresh()->statut);
    }

    public function test_prolonger_arreter_et_journal(): void
    {
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/entreprises/{$this->patron->id}/pass", ['formule' => 'pro', 'mois' => 1, 'motif' => 'Geste commercial'])->assertOk()
            ->assertJsonPath('formule', 'pro');
        $a = Abonnement::first();
        $fin = $a->fin_le->copy();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/abonnements/{$a->id}/prolonger", ['jours' => 10, 'motif' => 'Panne du site'])->assertOk();
        $this->assertTrue($a->fresh()->fin_le->equalTo($fin->addDays(10)));
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/abonnements/{$a->id}/arreter", ['motif' => 'Paiement contesté par l\'opérateur'])->assertOk();
        $this->assertSame('gratuit', Premium::formule($this->entreprise));

        $journal = $this->actingAs($this->admin, 'api')->getJson("/api/admin/entreprises/{$this->patron->id}/abonnement")->assertOk()->json('journal');
        $this->assertSame(['pass_arrete', 'pass_prolonge', 'pass_offert'], array_column($journal, 'action'));
        $this->assertSame('admin@exemple.com', $journal[0]['auteur']['email']);
        $this->assertSame(3, JournalAbonnement::count());
    }

    /* ---------------- Fin du pass ---------------- */

    public function test_rappels_a_7_jours_et_1_jour_puis_retour_en_gratuit_sans_rien_supprimer(): void
    {
        $a = Premium::offrirPass($this->entreprise, 'pro', 1, $this->admin, 'Essai');
        foreach (range(1, 5) as $i) {
            $this->publier()->assertCreated();
        }
        Mail::fake();

        $this->travelTo($a->fin_le->copy()->subDays(6));
        $this->assertSame(1, Premium::envoyerRappels());
        $this->assertSame(0, Premium::envoyerRappels());
        $this->travelTo($a->fin_le->copy()->subHours(12));
        $this->assertSame(1, Premium::envoyerRappels());
        $this->travelTo($a->fin_le->copy()->addHour());
        $this->assertSame(1, Premium::envoyerRappels());
        $this->assertSame(0, Premium::envoyerRappels());
        Mail::assertQueued(EmailSimple::class, 3);

        $this->assertSame('gratuit', Premium::formule($this->entreprise));
        $this->assertSame(5, Offre::where('entreprise_id', $this->entreprise->id)->count(), 'Rien n\'est supprimé');
        $this->publier()->assertStatus(422)->assertJsonPath('code', 'limite_offres');
    }

    public function test_pas_de_rappel_si_un_pass_prend_le_relais(): void
    {
        $a = Premium::offrirPass($this->entreprise, 'pro', 1, $this->admin, 'Essai');
        Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Renouvellement');
        Mail::fake();
        $this->travelTo($a->fin_le->copy()->subDays(3));
        $this->assertSame(0, Premium::envoyerRappels());
    }
}
