<?php

namespace Tests\Feature;

use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Les réponses publiques ne montrent pas les champs de gestion interne des
 * offres, et seule l'adresse du front peut appeler l'API depuis un navigateur.
 */
class SecuriteApiPubliqueTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Offre $offre;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
        ]);
        $id = $this->actingAs($this->patron, 'api')->postJson('/api/offre', [
            'titre' => 'Stage comptable', 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage',
            'remuneration' => 'a_negocier', 'date_debut' => now()->addDays(20)->toDateString(),
            'date_fin' => now()->addMonths(3)->toDateString(),
        ])->assertCreated()->json('offre.id');
        $this->offre = Offre::findOrFail($id);
        $this->assertSame($entreprise->id, $this->offre->entreprise_id);
        app('auth')->forgetGuards();
    }

    private function sansChampsInternes(array $offre): void
    {
        $this->assertSame($this->offre->id, $offre['id']);
        $this->assertArrayHasKey('entreprise_id', $offre); // utilisé par le lien « Postuler »
        foreach (Offre::CHAMPS_INTERNES as $champ) {
            $this->assertArrayNotHasKey($champ, $offre, "champ interne « {$champ} » renvoyé");
        }
    }

    public function test_les_listes_et_pages_publiques_n_exposent_pas_les_champs_internes(): void
    {
        $this->sansChampsInternes($this->getJson('/api/offre')->assertOk()->json('0'));
        $this->sansChampsInternes($this->getJson('/api/offresafficher')->assertOk()->json('data.0'));
        $this->sansChampsInternes($this->getJson("/api/public/offres/{$this->offre->id}")->assertOk()->json());
        $this->sansChampsInternes($this->getJson("/api/public/entreprises/{$this->offre->entreprise_id}")->assertOk()->json('offres.0'));
    }

    public function test_l_entreprise_garde_ses_champs_dans_son_espace(): void
    {
        $offres = $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/offres')->assertOk()->json();
        $offre = collect($offres['offres'] ?? $offres['data'] ?? $offres)->firstWhere('id', $this->offre->id);
        $this->assertNotNull($offre);
        $this->assertArrayHasKey('moderation', $offre);
    }

    public function test_seul_le_front_peut_appeler_l_api_depuis_un_navigateur(): void
    {
        $front = config('app.front_url');

        $this->getJson('/api/sante', ['Origin' => $front])->assertHeader('Access-Control-Allow-Origin', $front);
        // Un autre site ne reçoit jamais son origine en retour (avant : « * ») : le navigateur bloque la lecture
        $reponse = $this->getJson('/api/sante', ['Origin' => 'https://site-inconnu.example']);
        $this->assertNotContains($reponse->headers->get('Access-Control-Allow-Origin'), ['*', 'https://site-inconnu.example']);
    }
}
