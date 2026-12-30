<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Photos;
use Tests\TestCase;

/**
 * Photo du profil candidat : stockée en privé, mise sur le CV seulement si
 * le candidat est « Professionnel » et l'a choisi (case décochée par défaut).
 */
class PhotoProfilTest extends TestCase
{
    use RefreshDatabase;

    private const CV = ['experiences' => [], 'formations' => [], 'langues' => [], 'liens' => [], 'cv_modele' => 'classique'];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function candidat(string $type = 'professionnel', string $email = 'awa@exemple.com'): User
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $u->id, 'prenom' => 'Awa', 'nom' => 'Diallo', 'type_profil' => $type, 'ville' => 'Conakry', 'poste' => 'Comptable']);
        return $u;
    }

    private function photo(string $b64 = Photos::CARREE, string $nom = 'photo.jpg', string $type = 'image/jpeg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nom, Photos::octets($b64))->mimeType($type);
    }

    public function test_envoyer_lire_et_remplacer_sa_photo_privee(): void
    {
        $awa = $this->candidat();
        $this->comme($awa)->post('/api/profile/photo', ['photo' => $this->photo()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('profile.a_une_photo', true)->assertJsonMissingPath('profile.photo');
        $chemin = $awa->profile->fresh()->photo;
        Storage::disk('local')->assertExists($chemin);
        $this->assertStringStartsWith('photos-profils/', $chemin);

        $r = $this->comme($awa)->get('/api/profile/photo');
        $r->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(Photos::octets(Photos::CARREE), $r->streamedContent());

        // Remplacer : l'ancien fichier disparaît
        $this->comme($awa)->post('/api/profile/photo', ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertMissing($chemin);
    }

    public function test_photos_refusees(): void
    {
        $awa = $this->candidat();
        $envoi = fn (UploadedFile $f) => $this->comme($awa)->post('/api/profile/photo', ['photo' => $f], ['Accept' => 'application/json']);

        $envoi(UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf'))->assertStatus(422)->assertJsonValidationErrors('photo');
        $envoi($this->photo(Photos::PETITE))->assertStatus(422)->assertJsonValidationErrors('photo');
        $envoi($this->photo(Photos::LARGE))->assertStatus(422)->assertJsonValidationErrors('photo');
        // Faux JPEG : un texte renommé
        $envoi(UploadedFile::fake()->createWithContent('photo.jpg', str_repeat('pas une image ', 50)))->assertStatus(422);
        $this->assertNull($awa->profile->fresh()->photo);
    }

    public function test_retirer_sa_photo_decoche_aussi_le_cv(): void
    {
        $awa = $this->candidat();
        $this->comme($awa)->post('/api/profile/photo', ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $this->comme($awa)->putJson('/api/cv', self::CV + ['photo_cv' => true])->assertOk();
        $chemin = $awa->profile->fresh()->photo;

        $this->comme($awa)->deleteJson('/api/profile/photo')->assertOk();
        Storage::disk('local')->assertMissing($chemin);
        $p = $awa->profile->fresh();
        $this->assertNull($p->photo);
        $this->assertFalse($p->photo_cv);
        $this->comme($awa)->get('/api/profile/photo')->assertNotFound();
    }

    public function test_photo_sur_le_cv_seulement_pour_un_professionnel_qui_l_a_choisie(): void
    {
        $awa = $this->candidat('professionnel');
        $this->comme($awa)->post('/api/profile/photo', ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();

        // Décochée par défaut
        $this->comme($awa)->getJson('/api/cv')->assertJson(['photo_cv' => false, 'a_une_photo' => true, 'photo_possible' => true, 'type_profil' => 'professionnel']);
        $sans = $this->comme($awa)->postJson('/api/cv/apercu', self::CV)->assertOk()->getContent();
        $this->assertStringNotContainsString('data:image/jpeg;base64', $sans);

        // Cochée : dans l'aperçu et dans le PDF
        $avec = $this->comme($awa)->postJson('/api/cv/apercu', self::CV + ['photo_cv' => true])->assertOk()->getContent();
        $this->assertStringContainsString('data:image/jpeg;base64,' . base64_encode(Photos::octets(Photos::CARREE)), $avec);
        $this->comme($awa)->putJson('/api/cv', self::CV + ['photo_cv' => true])->assertOk();
        $this->assertTrue($awa->profile->fresh()->photo_cv);
        // Enregistrer le CV sans envoyer la case ne la décoche pas
        $this->comme($awa)->putJson('/api/cv', self::CV)->assertOk();
        $this->assertTrue($awa->profile->fresh()->photo_cv);
        $this->assertNotNull(\App\Support\ContenuCv::pourModele($awa->profile->fresh(), $awa)['photo']);

        // Devenu « Jeune diplômé » : plus de photo sur le CV, elle reste dans le profil
        $awa->profile->update(['type_profil' => 'diplome']);
        $this->comme($awa)->getJson('/api/cv')->assertJson(['photo_possible' => false, 'a_une_photo' => true]);
        $this->assertNull(\App\Support\ContenuCv::pourModele($awa->profile->fresh(), $awa)['photo']);
        $html = $this->comme($awa)->postJson('/api/cv/apercu', self::CV + ['photo_cv' => true])->assertOk()->getContent();
        $this->assertStringNotContainsString('data:image/jpeg;base64', $html);
    }

    public function test_les_trois_modeles_affichent_la_photo(): void
    {
        $awa = $this->candidat('professionnel');
        \App\Services\Plus::offrir($awa, 1, User::create(['email' => 'admin@exemple.com', 'password' => 'x', 'role' => 'admin']), 'Test');
        $this->comme($awa)->post('/api/profile/photo', ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        foreach (['classique', 'moderne', 'elegant'] as $modele) {
            $html = $this->comme($awa)->postJson('/api/cv/apercu', ['cv_modele' => $modele, 'photo_cv' => true] + self::CV)->assertOk()->getContent();
            $this->assertStringContainsString('class="photo', $html, $modele);
        }
        $this->comme($awa)->putJson('/api/cv', self::CV + ['photo_cv' => true])->assertOk();
        $this->comme($awa)->get('/api/cv/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_entreprise_ne_peut_pas_envoyer_de_photo_candidat(): void
    {
        $rh = User::create(['email' => 'rh@exemple.com', 'password' => 'x', 'role' => 'entreprise']);
        $this->comme($rh)->post('/api/profile/photo', ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_export_et_suppression_du_compte(): void
    {
        $awa = $this->candidat();
        $this->comme($awa)->post('/api/profile/photo', ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $chemin = $awa->profile->fresh()->photo;

        $export = $this->comme($awa)->getJson('/api/compte/export')->assertOk()->json();
        $this->assertStringStartsWith('data:image/jpeg;base64,', $export['profil']['photo']);

        \App\Services\SuppressionCompte::supprimer($awa);
        Storage::disk('local')->assertMissing($chemin);
    }
}
