<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\Parametre;
use App\Models\User;
use App\Services\Reactivite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 2.2 — Réactivité : « Répond à 80 % des candidatures, en 2 jours en moyenne »,
 * badge « Répond à ses candidats » et rappel groupé des candidatures sans réponse.
 */
class ReactiviteTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $admin;
    private Entreprise $entreprise;
    private Offre $offre;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
        ]);
        $this->offre = $this->offre();
    }

    private function offre(array $champs = []): Offre
    {
        return Offre::create([
            'titre' => 'Stage comptable ' . uniqid(), 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage',
            'remuneration' => 'a_negocier', 'entreprise_id' => $this->entreprise->id,
            'date_debut' => now()->addMonths(2)->toDateString(), 'date_fin' => now()->addMonths(8)->toDateString(),
            ...$champs,
        ]);
    }

    private function candidature(?Offre $offre = null, string $status = Candidature::STATUS_EN_ATTENTE): Candidature
    {
        $user = User::create(['email' => uniqid('c') . '@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        return Candidature::create([
            'user_id' => $user->id, 'offre_id' => ($offre ?? $this->offre)->id, 'status' => $status,
            'lettre_motivation' => 'Je suis très motivé par ce poste.', 'cv' => 'cvs/test.pdf',
        ]);
    }

    /** 4 réponses en 2 jours, 1 candidature sans réponse depuis plus de 10 jours */
    private function historique(int $delaiReponse = 2): void
    {
        $candidatures = collect(range(1, 5))->map(fn () => $this->candidature());
        $this->travelTo(now()->addDays($delaiReponse));
        $candidatures->take(4)->each(fn ($c) => $c->update(['status' => Candidature::STATUS_REFUSEE]));
        $this->travelTo(now()->addDays(11));
    }

    public function test_pas_de_score_sous_5_candidatures(): void
    {
        collect(range(1, 4))->each(fn () => $this->candidature()->update(['status' => Candidature::STATUS_REFUSEE]));

        $this->assertNull(Reactivite::pour($this->entreprise));
        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/reactivite')->assertOk()
            ->assertJsonPath('score', null)->assertJsonPath('candidatures_comptees', 4)->assertJsonPath('minimum', 5);
    }

    public function test_taux_delai_et_badge(): void
    {
        $this->historique();
        // Ne comptent pas : candidature récente sans réponse, petit boulot
        $this->candidature();
        $pb = $this->offre(['type' => Offre::TYPE_PETIT_BOULOT, 'remuneration' => null, 'categorie' => 'menage', 'quartier' => 'Kaloum',
            'debut_le' => now()->addDays(3), 'fin_le' => now()->addDays(3)->addHours(4), 'nombre_personnes' => 1]);
        $this->candidature($pb);

        $score = Reactivite::pour($this->entreprise);
        $this->assertSame(80, $score['taux']);
        $this->assertSame(2.0, $score['delai_jours']);
        $this->assertSame(5, $score['candidatures']);
        $this->assertTrue($score['badge']);
        $this->assertFalse($score['ne_repond_pas']);
    }

    public function test_pas_de_badge_au_dela_de_10_jours(): void
    {
        $this->historique(12);
        $score = Reactivite::pour($this->entreprise);
        $this->assertSame(80, $score['taux']);
        $this->assertFalse($score['badge']);
    }

    public function test_une_reponse_automatique_compte_comme_pas_de_reponse(): void
    {
        $candidatures = collect(range(1, 5))->map(fn () => $this->candidature());
        $candidatures->take(2)->each(fn ($c) => $c->update(['status' => Candidature::STATUS_ACCEPTEE]));
        $candidatures->slice(2)->each(fn ($c) => $c->update(['status' => Candidature::STATUS_CLOTUREE, 'reponse_auto' => true]));

        $score = Reactivite::pour($this->entreprise);
        $this->assertSame(40, $score['taux']);
        $this->assertTrue($score['ne_repond_pas']);
    }

    public function test_les_candidatures_d_avant_la_mise_en_ligne_ne_comptent_pas(): void
    {
        $this->historique();
        Parametre::where('cle', Reactivite::CLE_DEPUIS)->update(['valeur' => now()->addDay()->toIso8601String()]);
        Cache::forget('reactivite_depuis');

        $this->assertNull(Reactivite::pour($this->entreprise));
    }

    public function test_le_score_est_public_et_visible_par_l_admin(): void
    {
        $this->historique();

        $this->getJson("/api/public/entreprises/{$this->entreprise->id}")->assertOk()
            ->assertJsonPath('reactivite.taux', 80)->assertJsonPath('reactivite.badge', true);
        $this->getJson("/api/public/offres/{$this->offre->id}")->assertOk()->assertJsonPath('reactivite.taux', 80);

        $liste = $this->actingAs($this->admin, 'api')->getJson('/api/entrepriseliste')->assertOk()->json('liste_des_entreprises');
        $this->assertSame(80, collect($liste)->firstWhere('email', 'rh@exemple.com')['reactivite']['taux']);
    }

    public function test_rappel_groupe_au_plus_tous_les_3_jours(): void
    {
        $this->candidature();
        $this->candidature($this->offre(), Candidature::STATUS_VUE);
        $this->candidature()->update(['status' => Candidature::STATUS_REFUSEE]);

        // Moins de 7 jours : pas de rappel
        $this->travelTo(now()->addDays(5));
        $this->assertSame(0, Reactivite::envoyerRappels());

        $this->travelTo(now()->addDays(3));
        $this->assertSame(1, Reactivite::envoyerRappels());
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com')
            && str_contains($m->lignes[0], '2 candidats attendent'));

        $this->travelTo(now()->addDays(2));
        $this->assertSame(0, Reactivite::envoyerRappels(), 'Au plus un rappel tous les 3 jours');
        $this->travelTo(now()->addDay());
        $this->assertSame(1, Reactivite::envoyerRappels());
    }

    public function test_pas_de_rappel_a_une_entreprise_bloquee_ou_sans_attente(): void
    {
        $this->candidature()->update(['status' => Candidature::STATUS_ENTRETIEN, 'date_entretien' => now()->addDays(2), 'lieu_entretien' => 'Kaloum']);
        $this->travelTo(now()->addDays(8));
        $this->assertSame(0, Reactivite::envoyerRappels(), 'Un entretien est une réponse');

        $this->candidature();
        $this->entreprise->update(['statut' => 'bloque']);
        $this->travelTo(now()->addDays(8));
        $this->assertSame(0, Reactivite::envoyerRappels());
    }
}
