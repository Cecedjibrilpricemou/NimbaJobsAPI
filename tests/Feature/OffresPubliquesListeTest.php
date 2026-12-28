<?php

namespace Tests\Feature;

use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Page publique /offres : liste filtrée et paginée par l'API (offresafficher).
 */
class OffresPubliquesListeTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        $patron = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $patron->id, 'nom_entreprise' => 'Banque du Fleuve', 'secteur_activite' => 'Finance',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
        ]);
    }

    private function offre(array $champs = []): Offre
    {
        return Offre::forceCreate([
            'entreprise_id' => $this->entreprise->id, 'titre' => 'Stage comptable', 'description' => 'Tenue des comptes',
            'location' => 'Conakry', 'pays' => 'Guinée', 'duree' => '6 mois', 'type' => 'stage', 'mode_travail' => 'sur_site',
            'statut' => 'en_attente', 'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addMonths(4)->toDateString(),
            ...$champs,
        ]);
    }

    private function titres(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck('titre')->all();
    }

    public function test_liste_paginee_sans_offres_expirees_ni_champs_internes(): void
    {
        foreach (range(1, 5) as $i) {
            $this->offre(['titre' => "Offre {$i}", 'created_at' => now()->subDays(10 - $i)]);
        }
        $this->offre(['titre' => 'Ancienne', 'date_debut' => now()->subMonths(6)->toDateString(), 'date_fin' => now()->subMonth()->toDateString()]);

        $reponse = $this->getJson('/api/offresafficher?par_page=2&page=2')->assertOk()
            ->assertJsonPath('total', 5)->assertJsonPath('per_page', 2)->assertJsonPath('current_page', 2)->assertJsonPath('last_page', 3)
            ->assertJsonPath('data.0.titre', 'Offre 3')->assertJsonPath('data.0.entreprise_nom', 'Banque du Fleuve')
            ->assertJsonPath('filtres_disponibles.pays', ['Guinée'])
            ->assertJsonPath('filtres_disponibles.villes', ['Conakry']);
        foreach (Offre::CHAMPS_INTERNES as $champ) {
            $this->assertArrayNotHasKey($champ, $reponse->json('data.0'));
        }
        // 4 par défaut (ancien comportement)
        $this->assertCount(4, $this->getJson('/api/offresafficher')->json('data'));
        // Les expirées seulement sur demande, après les ouvertes
        $this->assertSame('Ancienne', collect($this->getJson('/api/offresafficher?expirees=1&par_page=24')->json('data'))->last()['titre']);
    }

    public function test_filtres_et_offres_a_la_une_en_tete(): void
    {
        $this->offre(['titre' => 'Développeur Angular', 'type' => 'emploi', 'location' => 'Kankan, centre', 'experience' => 'confirme', 'created_at' => now()->subDays(3)]);
        $this->offre(['titre' => 'Assistant RH', 'pays' => 'Sénégal', 'location' => 'Dakar', 'mode_travail' => 'teletravail', 'domaine' => 'Ressources humaines', 'created_at' => now()->subDays(2)]);
        $this->offre(['titre' => 'Stage marketing', 'a_la_une_jusqu_au' => now()->addDays(3)]);
        $this->offre(['titre' => 'Petit boulot interdit', 'moderation' => 'retiree']);

        $this->assertSame(['Stage marketing', 'Assistant RH', 'Développeur Angular'], $this->titres('/api/offresafficher?par_page=10'));
        $this->assertSame(['Développeur Angular'], $this->titres('/api/offresafficher?type=emploi'));
        $this->assertSame(['Stage marketing', 'Assistant RH'], $this->titres('/api/offresafficher?type=stage'));
        $this->assertSame(['Assistant RH'], $this->titres('/api/offresafficher?pays=S%C3%A9n%C3%A9gal'));
        $this->assertSame(['Développeur Angular'], $this->titres('/api/offresafficher?ville=kankan'));
        $this->assertSame(['Assistant RH'], $this->titres('/api/offresafficher?mode=teletravail'));
        $this->assertSame(['Développeur Angular'], $this->titres('/api/offresafficher?experience=confirme'));
        $this->assertSame(['Assistant RH'], $this->titres('/api/offresafficher?q=ressources'));
        $this->assertCount(3, $this->titres('/api/offresafficher?q=FLEUVE'));
        // Un « % » saisi n'est pas un joker
        $this->assertSame([], $this->titres('/api/offresafficher?q=%25'));
        $this->assertSame(['Conakry', 'Dakar', 'Kankan'], $this->getJson('/api/offresafficher')->json('filtres_disponibles.villes'));
    }

    public function test_villes_du_filtre_sans_lieux_de_bourses(): void
    {
        $this->offre(['location' => 'Trondheim (NTNU), puis Finlande']);
        $this->offre(['location' => 'trondheim']);
        $this->offre(['type' => 'bourse', 'location' => 'Universités publiques roumaines (Bucarest, Cluj-Napoca)']);

        $this->assertSame(['Trondheim'], $this->getJson('/api/offresafficher')->json('filtres_disponibles.villes'));
        // La bourse reste dans la liste des offres
        $this->assertSame(1, $this->getJson('/api/offresafficher?type=bourse')->json('total'));
    }

    public function test_parametres_invalides_refuses(): void
    {
        $this->getJson('/api/offresafficher?type=inconnu')->assertStatus(422);
        $this->getJson('/api/offresafficher?par_page=100')->assertStatus(422);
        $this->getJson('/api/offresafficher?mode=lune')->assertStatus(422);
    }

    public function test_la_page_offres_est_dans_le_plan_du_site(): void
    {
        $this->get('/api/sitemap.xml')->assertOk()->assertSee(config('app.front_url') . '/offres</loc>', false);
    }
}
