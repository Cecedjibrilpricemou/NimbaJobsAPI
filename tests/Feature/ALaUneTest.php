<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Entreprise;
use App\Models\JournalAbonnement;
use App\Models\MiseEnAvant;
use App\Models\Offre;
use App\Models\User;
use App\Services\ALaUne;
use App\Services\Premium;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 3.2 — mise en avant « À la une » : 2 crédits, 7 jours, 3 places sur
 * tout le site, fin automatique, retrait par l'admin avec crédits rendus.
 */
class ALaUneTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $admin;
    private Entreprise $entreprise;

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
    }

    private function offre(array $champs = []): Offre
    {
        $id = $this->actingAs($this->patron, 'api')->postJson('/api/offre', [
            'titre' => 'Stage ' . uniqid(), 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage',
            'remuneration' => 'a_negocier', 'date_debut' => now()->addDays(20)->toDateString(),
            'date_fin' => now()->addMonths(3)->toDateString(), 'utiliser_credit' => true, ...$champs,
        ])->assertCreated()->json('offre.id');
        return Offre::find($id);
    }

    private function mettre(Offre $offre)
    {
        return $this->actingAs($this->patron, 'api')->postJson("/api/entreprise/me/offres/{$offre->id}/a-la-une");
    }

    public function test_mise_a_la_une_deux_credits_et_offre_en_tete(): void
    {
        $offre = $this->offre();
        $this->offre(); // plus récente, mais pas à la une
        Premium::offrirCredits($this->entreprise, 3, $this->admin, 'Bienvenue');

        $this->mettre($offre)->assertCreated()->assertJsonPath('offre.a_la_une', true)->assertJsonPath('solde_credits', 1)
            ->assertJsonPath('places_prises', 1);

        $liste = $this->getJson('/api/offre')->assertOk()->json();
        $this->assertSame($offre->id, $liste[0]['id']);
        $this->assertTrue($liste[0]['a_la_une']);
        $this->assertFalse($liste[1]['a_la_une']);
        $this->assertSame($offre->id, $this->getJson('/api/offresafficher')->json('data.0.id'));
        $this->getJson("/api/public/offres/{$offre->id}")->assertJsonPath('a_la_une', true);

        $this->assertTrue(JournalAbonnement::where('action', 'mise_en_avant')->exists());
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com') && $m->titre === 'Votre offre est à la une');
    }

    public function test_credits_insuffisants_rien_n_est_pris(): void
    {
        $offre = $this->offre();
        Premium::offrirCredits($this->entreprise, 1, $this->admin, 'Bienvenue');
        $this->mettre($offre)->assertStatus(422)->assertJsonPath('code', 'credits_insuffisants')->assertJsonPath('solde_credits', 1);
        $this->assertSame(1, Premium::soldeCredits($this->entreprise));
        $this->assertSame(0, MiseEnAvant::count());
    }

    public function test_trois_places_au_plus_sur_le_site(): void
    {
        Premium::offrirCredits($this->entreprise, 11, $this->admin, 'Partenaire');
        $offres = collect(range(1, 4))->map(fn () => $this->offre()); // la 4e utilise 1 crédit
        foreach ($offres->take(3) as $o) {
            $this->mettre($o)->assertCreated();
        }
        $this->mettre($offres[3])->assertStatus(422)->assertJsonPath('code', 'places_pleines');
        $this->assertSame(4, Premium::soldeCredits($this->entreprise));
        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/a-la-une')
            ->assertJsonPath('places_prises', 3)->assertJsonPath('solde_credits', 4)->assertJsonPath('credits', 2)
            ->assertJsonPath('prochaine_place_le', fn ($d) => $d !== null);
    }

    public function test_offre_non_eligible_ou_deja_a_la_une(): void
    {
        $offre = $this->offre();
        Premium::offrirCredits($this->entreprise, 10, $this->admin, 'Partenaire');
        $this->mettre($offre)->assertCreated();
        $this->mettre($offre)->assertStatus(422)->assertJsonPath('code', 'deja_a_la_une');

        $close = $this->offre();
        $this->actingAs($this->patron, 'api')->postJson("/api/offre/{$close->id}/cloturer")->assertOk();
        $this->mettre($close)->assertStatus(422)->assertJsonPath('code', 'non_eligible');

        // L'offre d'une autre entreprise
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'BTP', 'contact' => '+224 620 00 00 01', 'statut' => 'valider']);
        $this->actingAs($autre, 'api')->postJson("/api/entreprise/me/offres/{$offre->id}/a-la-une")->assertNotFound();
        $this->assertSame(8, Premium::soldeCredits($this->entreprise));
    }

    public function test_fin_apres_sept_jours_puis_remise_possible(): void
    {
        $offre = $this->offre();
        Premium::offrirCredits($this->entreprise, 4, $this->admin, 'Partenaire');
        $this->mettre($offre)->assertCreated();

        $this->travel(ALaUne::JOURS)->days();
        $this->travel(1)->hours();
        $this->assertFalse($offre->fresh()->a_la_une);
        $this->assertSame(1, ALaUne::terminer());
        $this->assertSame(MiseEnAvant::TERMINEE, MiseEnAvant::first()->statut);
        $this->assertNull($offre->fresh()->a_la_une_jusqu_au);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->objet === 'Fin de la mise à la une');
        $this->assertSame(0, ALaUne::terminer());

        $this->mettre($offre)->assertCreated();
        $this->assertSame(0, Premium::soldeCredits($this->entreprise));
    }

    public function test_offre_cloturee_quitte_la_une_sans_remboursement(): void
    {
        $offre = $this->offre();
        Premium::offrirCredits($this->entreprise, 2, $this->admin, 'Partenaire');
        $this->mettre($offre)->assertCreated();
        $this->actingAs($this->patron, 'api')->postJson("/api/offre/{$offre->id}/cloturer")->assertOk();

        // La place est libérée tout de suite, la tâche planifiée range ensuite
        $this->assertFalse($offre->fresh()->a_la_une);
        $this->assertSame(0, ALaUne::places()['places_prises']);
        $this->assertSame(1, ALaUne::terminer());
        $this->assertTrue(JournalAbonnement::where('action', 'mise_en_avant_terminee')->where('details->avant_terme', true)->exists());
        $this->assertSame(0, Premium::soldeCredits($this->entreprise));
    }

    public function test_admin_retire_de_la_une_et_rend_les_credits(): void
    {
        $offre = $this->offre();
        Premium::offrirCredits($this->entreprise, 2, $this->admin, 'Partenaire');
        $this->mettre($offre)->assertCreated();

        $this->actingAs($this->patron, 'api')->postJson("/api/admin/offres/{$offre->id}/retirer-une", ['motif' => 'Titre trompeur'])->assertForbidden();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres/{$offre->id}/retirer-une", ['motif' => 'non'])->assertStatus(422);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres/{$offre->id}/retirer-une", ['motif' => 'Titre trompeur'])->assertOk();

        $mise = MiseEnAvant::first();
        $this->assertSame(MiseEnAvant::RETIREE, $mise->statut);
        $this->assertSame('Titre trompeur', $mise->motif_retrait);
        $this->assertFalse($offre->fresh()->a_la_une);
        $this->assertSame(2, Premium::soldeCredits($this->entreprise));
        $this->assertTrue(JournalAbonnement::where('action', 'mise_en_avant_retiree')->where('auteur_id', $this->admin->id)->exists());
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => in_array('Motif : Titre trompeur', $m->lignes, true));

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres/{$offre->id}/retirer-une", ['motif' => 'Titre trompeur'])->assertNotFound();
    }
}
