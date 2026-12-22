<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Profile;
use App\Models\User;
use App\Models\VerificationIdentite;
use App\Services\SuppressionCompte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Lot A3.1 : un particulier fait vérifier une fois sa pièce d'identité par l'admin
 * avant de publier des petits boulots.
 */
class IdentiteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $candidat;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => 'x', 'role' => 'admin']);
        $this->candidat = User::create(['email' => 'awa@exemple.com', 'password' => 'x', 'role' => 'etudiant']);
        Profile::create(['user_id' => $this->candidat->id, 'prenom' => 'Awa', 'nom' => 'Camara']);
    }

    private function photo(string $nom = 'recto.jpg'): UploadedFile
    {
        return UploadedFile::fake()->create($nom, 300, str_ends_with($nom, '.png') ? 'image/png' : 'image/jpeg');
    }

    private function envoyer(array $champs = [])
    {
        return $this->actingAs($this->candidat, 'api')->post('/api/identite', [
            'type_piece' => 'cni', 'recto' => $this->photo(), 'telephone' => '+224 620 00 00 01', ...$champs,
        ], ['Accept' => 'application/json']);
    }

    private function verification(): VerificationIdentite
    {
        return VerificationIdentite::where('user_id', $this->candidat->id)->firstOrFail();
    }

    public function test_le_telephone_et_le_recto_sont_obligatoires(): void
    {
        $this->actingAs($this->candidat, 'api')->getJson('/api/identite')
            ->assertOk()->assertJsonPath('verification', null)->assertJsonPath('telephone_requis', true);

        $this->envoyer(['telephone' => null])->assertStatus(422)->assertJsonValidationErrors('telephone');
        $this->envoyer(['recto' => null])->assertStatus(422)->assertJsonValidationErrors('recto');
        $this->envoyer(['recto' => UploadedFile::fake()->create('piece.docx', 20)])->assertStatus(422)->assertJsonValidationErrors('recto');
        $this->envoyer(['type_piece' => 'carte_de_membre'])->assertStatus(422)->assertJsonValidationErrors('type_piece');
    }

    public function test_envoyer_sa_piece_previent_l_admin_et_garde_le_fichier_prive(): void
    {
        $this->envoyer(['verso' => $this->photo('verso.png')])->assertCreated()->assertJsonPath('verification.statut', 'en_attente');

        $v = $this->verification();
        Storage::disk('local')->assertExists([$v->recto, $v->verso]);
        $this->assertSame('+224 620 00 00 01', Profile::where('user_id', $this->candidat->id)->value('telephone'));
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('admin@exemple.com'));

        // Les chemins ne sont jamais renvoyés ; un seul envoi à la fois
        $etat = $this->actingAs($this->candidat, 'api')->getJson('/api/identite')->assertOk();
        $this->assertStringNotContainsString('identites/', $etat->getContent());
        $this->envoyer()->assertStatus(409);
    }

    public function test_seul_l_admin_ouvre_la_piece(): void
    {
        $this->envoyer()->assertCreated();
        $id = $this->verification()->id;

        $this->actingAs($this->candidat, 'api')->get("/api/admin/identites/{$id}/recto")->assertStatus(403);
        $this->actingAs($this->admin, 'api')->get("/api/admin/identites/{$id}/recto")->assertOk();
        $this->actingAs($this->admin, 'api')->getJson("/api/admin/identites/{$id}/verso")->assertStatus(404);
        $this->actingAs($this->admin, 'api')->getJson("/api/admin/identites/{$id}/motif")->assertStatus(404);

        $liste = $this->actingAs($this->admin, 'api')->getJson('/api/admin/identites?statut=en_attente')->assertOk();
        $liste->assertJsonPath('identites.0.personne.prenom', 'Awa')->assertJsonPath('identites.0.type_libelle', "Carte d'identité");
        $this->assertStringNotContainsString('identites/', $liste->getContent());
    }

    public function test_refus_avec_motif_puis_nouvel_envoi(): void
    {
        $this->envoyer()->assertCreated();
        $v = $this->verification();
        $ancien = $v->recto;

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/identites/{$v->id}/refuser", [])
            ->assertStatus(422)->assertJsonValidationErrors('motif');
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/identites/{$v->id}/refuser", ['motif' => 'Photo floue, le nom est illisible.'])
            ->assertOk();
        $this->assertSame('refusee', $v->fresh()->statut);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com')
            && in_array('Motif : Photo floue, le nom est illisible.', $m->lignes, true));

        // Nouvel envoi : l'ancien fichier est supprimé, la pièce repart en vérification
        $this->envoyer(['type_piece' => 'passeport'])->assertCreated();
        Storage::disk('local')->assertMissing($ancien);
        $this->assertSame('en_attente', $v->fresh()->statut);
        $this->assertNull($v->fresh()->motif);
    }

    public function test_validation_puis_plus_d_envoi(): void
    {
        $this->envoyer()->assertCreated();
        $v = $this->verification();

        $this->actingAs($this->candidat, 'api')->putJson("/api/admin/identites/{$v->id}/valider")->assertStatus(403);
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/identites/{$v->id}/valider")->assertOk();
        $this->assertTrue(VerificationIdentite::estVerifiee($this->candidat));
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com') && $m->objet === 'Votre identité est vérifiée');

        $this->envoyer()->assertStatus(409);
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/identites/{$v->id}/valider")->assertStatus(422);
    }

    public function test_une_entreprise_n_a_pas_acces(): void
    {
        $patron = User::create(['email' => 'rh@exemple.com', 'password' => 'x', 'role' => 'entreprise']);
        $this->actingAs($patron, 'api')->getJson('/api/identite')->assertStatus(403);
    }

    public function test_pieces_refusees_purgees_apres_90_jours_et_avec_le_compte(): void
    {
        $this->envoyer()->assertCreated();
        $v = $this->verification();
        $chemin = $v->recto;
        $v->update(['statut' => 'refusee', 'motif' => 'Pièce expirée depuis 2024.', 'decide_le' => now()->subDays(91)]);

        $this->artisan('identites:purger')->assertSuccessful();
        Storage::disk('local')->assertMissing($chemin);
        $this->assertSame('refusee', $v->fresh()->statut);
        $this->assertNull($v->fresh()->recto);

        // Suppression du compte : le dossier des pièces disparaît aussi
        $v->update(['statut' => 'en_attente']);
        $this->envoyer()->assertStatus(409);
        $v->update(['statut' => 'refusee']);
        $this->envoyer()->assertCreated();
        $nouveau = $v->fresh()->recto;
        SuppressionCompte::supprimer($this->candidat->fresh());
        Storage::disk('local')->assertMissing($nouveau);
    }
}
