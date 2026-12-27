<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Models\VerificationIdentite;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * Un disque qui refuse l'écriture (volume non inscriptible…) ne doit plus
 * donner un faux « CV enregistré » : l'utilisateur reçoit une erreur claire,
 * rien n'est rangé en base, et /api/sante le signale.
 */
class EnregistrementFichiersTest extends TestCase
{
    use RefreshDatabase;

    private User $candidat;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->candidat = User::create(['email' => 'awa@exemple.com', 'password' => 'x', 'role' => 'etudiant']);
        Profile::create(['user_id' => $this->candidat->id, 'prenom' => 'Awa', 'nom' => 'Camara']);
    }

    /** Disque qui accepte les appels mais n'écrit rien, comme « throw => false » sur un dossier en lecture seule */
    private function disqueEnPanne(): void
    {
        $disque = Mockery::mock(Filesystem::class);
        $disque->shouldReceive('putFileAs', 'put', 'copy')->andReturn(false);
        $disque->shouldReceive('get')->andReturn(null);
        $disque->shouldReceive('delete')->andReturn(false);
        Storage::set('local', $disque);
    }

    private function cv(): UploadedFile
    {
        return UploadedFile::fake()->create('cv.pdf', 200, 'application/pdf');
    }

    public function test_le_cv_du_profil_est_bien_enregistre_quand_le_disque_va_bien(): void
    {
        $this->actingAs($this->candidat, 'api')->post('/api/profile/cv', ['cv' => $this->cv()], ['Accept' => 'application/json'])
            ->assertOk();

        $chemin = $this->candidat->profile()->first()->cv;
        $this->assertStringStartsWith('cvs-profils/', $chemin);
        Storage::disk('local')->assertExists($chemin);
    }

    public function test_un_echec_d_ecriture_du_cv_renvoie_une_erreur_claire_et_rien_en_base(): void
    {
        $this->disqueEnPanne();

        $this->actingAs($this->candidat, 'api')->post('/api/profile/cv', ['cv' => $this->cv()], ['Accept' => 'application/json'])
            ->assertStatus(503)
            ->assertJsonPath('fichier_non_enregistre', true)
            ->assertJsonPath('message', 'Le fichier n\'a pas pu être enregistré. Réessayez dans quelques minutes ; si cela continue, prévenez-nous.');

        $this->assertNull($this->candidat->profile()->first()->cv);
    }

    public function test_un_echec_d_ecriture_de_la_piece_d_identite_ne_cree_pas_de_demande(): void
    {
        $this->disqueEnPanne();

        $this->actingAs($this->candidat, 'api')->post('/api/identite', [
            'type_piece' => 'cni', 'telephone' => '+224 620 00 00 01',
            'recto' => UploadedFile::fake()->create('recto.jpg', 300, 'image/jpeg'),
        ], ['Accept' => 'application/json'])->assertStatus(503)->assertJsonPath('fichier_non_enregistre', true);

        $this->assertSame(0, VerificationIdentite::count());
    }

    public function test_la_sante_controle_le_disque_des_fichiers(): void
    {
        $this->getJson('/api/sante')->assertOk()->assertJsonPath('fichiers', 'ok');
        $this->assertSame([], Storage::disk('local')->allFiles('sante'));

        $this->disqueEnPanne();
        $this->getJson('/api/sante')->assertStatus(503)
            ->assertJsonPath('statut', 'degrade')->assertJsonPath('fichiers', 'en erreur');
    }
}
