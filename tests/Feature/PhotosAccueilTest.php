<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Photos de l'accueil modifiables par l'admin (Admin > Paramètres).
 */
class PhotosAccueilTest extends TestCase
{
    use RefreshDatabase;

    /** PNG valide de 1 × 1 pixel (pas besoin de l'extension GD). */
    private function photo(string $nom = 'photo.png'): UploadedFile
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        return UploadedFile::fake()->createWithContent($nom, $png);
    }

    /** La fabrique User d'origine ne correspond plus à la table : on crée le compte directement. */
    private function compte(string $role): User
    {
        return User::forceCreate(['email' => $role . '@exemple.test', 'password' => bcrypt('secret-de-test'), 'role' => $role]);
    }

    private function admin(): User
    {
        return $this->compte('admin');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_par_defaut_aucune_photo_envoyee(): void
    {
        $this->getJson('/api/parametres')
            ->assertOk()
            ->assertJsonPath('photo_accueil_1', null)
            ->assertJsonPath('photo_entreprises', null);

        $this->get('/api/parametres/photos/accueil_1')->assertNotFound();
    }

    public function test_l_admin_envoie_puis_retire_une_photo(): void
    {
        $admin = $this->admin();

        $reponse = $this->actingAs($admin, 'api')
            ->post('/api/parametres/photos/accueil_2', ['photo' => $this->photo()], ['Accept' => 'application/json'])
            ->assertOk();

        $url = $reponse->json('parametres.photo_accueil_2');
        $this->assertStringStartsWith('/parametres/photos/accueil_2?v=', $url);
        Storage::disk('local')->assertExists('branding/photos/accueil_2.png');

        // Lecture publique de la photo
        $this->get('/api/parametres/photos/accueil_2')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        // Un nouvel envoi remplace l'ancien fichier (même si l'extension change)
        $this->actingAs($admin, 'api')
            ->post('/api/parametres/photos/accueil_2', ['photo' => $this->photo('photo.jpg')], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertCount(1, Storage::disk('local')->files('branding/photos'));

        // Retour à la photo d'origine
        $this->actingAs($admin, 'api')->deleteJson('/api/parametres/photos/accueil_2')
            ->assertOk()
            ->assertJsonPath('parametres.photo_accueil_2', null);
        $this->assertCount(0, Storage::disk('local')->files('branding/photos'));
    }

    public function test_les_photos_des_autres_emplacements_ne_sont_pas_touchees(): void
    {
        $admin = $this->admin();
        foreach (['accueil_1', 'entreprises'] as $emplacement) {
            $this->actingAs($admin, 'api')
                ->post("/api/parametres/photos/$emplacement", ['photo' => $this->photo()], ['Accept' => 'application/json'])
                ->assertOk();
        }

        $this->actingAs($admin, 'api')->deleteJson('/api/parametres/photos/accueil_1')->assertOk();

        Storage::disk('local')->assertMissing('branding/photos/accueil_1.png');
        Storage::disk('local')->assertExists('branding/photos/entreprises.png');
    }

    public function test_photos_des_pages_de_connexion(): void
    {
        $admin = $this->admin();
        foreach (['connexion', 'connexion_pro'] as $emplacement) {
            $this->actingAs($admin, 'api')
                ->post("/api/parametres/photos/$emplacement", ['photo' => $this->photo()], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath("parametres.photo_$emplacement", fn ($url) => str_starts_with($url, "/parametres/photos/$emplacement?v="));
            $this->get("/api/parametres/photos/$emplacement")->assertOk();
        }
        // Ces clés ne se modifient pas par le formulaire des paramètres
        $this->actingAs($admin, 'api')
            ->putJson('/api/parametres', ['photo_connexion' => 'https://exemple.test/photo.png'])
            ->assertStatus(422);
    }

    public function test_emplacement_inconnu_refuse(): void
    {
        $this->actingAs($this->admin(), 'api')
            ->post('/api/parametres/photos/pirate', ['photo' => $this->photo()], ['Accept' => 'application/json'])
            ->assertNotFound();

        $this->get('/api/parametres/photos/..%2F.env')->assertNotFound();
    }

    public function test_fichier_qui_n_est_pas_une_image_refuse(): void
    {
        $this->actingAs($this->admin(), 'api')
            ->post('/api/parametres/photos/accueil_1', [
                'photo' => UploadedFile::fake()->createWithContent('photo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('photo');
    }

    public function test_reserve_a_l_admin(): void
    {
        $this->post('/api/parametres/photos/accueil_1', ['photo' => $this->photo()], ['Accept' => 'application/json'])
            ->assertUnauthorized();

        $etudiant = $this->compte('etudiant');
        $this->actingAs($etudiant, 'api')
            ->post('/api/parametres/photos/accueil_1', ['photo' => $this->photo()], ['Accept' => 'application/json'])
            ->assertForbidden();

        Storage::disk('local')->assertMissing('branding/photos/accueil_1.png');
    }

    public function test_les_photos_ne_se_modifient_pas_par_le_formulaire_texte(): void
    {
        $this->actingAs($this->admin(), 'api')
            ->putJson('/api/parametres', ['photo_accueil_1' => 'https://exemple.com/x.png'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('photo_accueil_1');
    }
}
