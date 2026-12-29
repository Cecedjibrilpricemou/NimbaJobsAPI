<?php

namespace Tests\Feature;

use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Lettre de motivation type enregistrée dans le profil, reprise à la candidature comme le CV. */
class LettreTypeProfilTest extends TestCase
{
    use RefreshDatabase;

    private User $etudiant;
    private User $patron;
    private Offre $offre;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');

        $this->etudiant = User::create(['email' => 'candidat@exemple.com', 'password' => 'x', 'role' => 'etudiant']);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => 'x', 'role' => 'entreprise']);
        $entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
        ]);
        $this->offre = Offre::create([
            'titre' => 'Comptable', 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi', 'remuneration' => 'a_negocier',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(),
            'entreprise_id' => $entreprise->id,
        ]);
    }

    private function pdf(string $nom): UploadedFile
    {
        return UploadedFile::fake()->create($nom, 50, 'application/pdf');
    }

    private function postuler(array $champs)
    {
        return $this->actingAs($this->etudiant, 'api')->post('/api/postuler', ['offre_id' => $this->offre->id, ...$champs], ['Accept' => 'application/json']);
    }

    public function test_enregistrer_remplacer_telecharger_et_retirer_la_lettre_type(): void
    {
        $moi = $this->actingAs($this->etudiant, 'api');
        $moi->post('/api/profile/lettre', ['lettre' => UploadedFile::fake()->create('lettre.docx', 10)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.lettre.0', 'La lettre doit être un fichier PDF.');
        $moi->post('/api/profile/lettre', ['lettre' => $this->pdf('lettre.pdf')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('profile.a_une_lettre', true)->assertJsonMissingPath('profile.lettre');
        $premiere = Profile::where('user_id', $this->etudiant->id)->value('lettre');

        $moi->post('/api/profile/lettre', ['lettre' => $this->pdf('nouvelle.pdf')], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertMissing($premiere);
        $this->assertCount(1, Storage::disk('local')->files('lettres-profils'));

        $moi->get('/api/profile/lettre')->assertOk()->assertDownload('ma-lettre-de-motivation.pdf');
        $moi->getJson('/api/profile')->assertJsonPath('a_une_lettre', fn ($v) => $v === true || $v === null);

        $moi->deleteJson('/api/profile/lettre')->assertOk();
        $this->assertCount(0, Storage::disk('local')->files('lettres-profils'));
        $moi->getJson('/api/profile/lettre')->assertNotFound();
    }

    public function test_postuler_avec_la_lettre_du_profil(): void
    {
        // Sans lettre enregistrée : refusé, rien ne reste sur le disque
        $this->postuler(['cv' => $this->pdf('cv.pdf'), 'lettre_profil' => '1'])->assertStatus(422);
        $this->assertCount(0, Storage::disk('local')->files('cvs'));
        $this->assertSame(0, Candidature::count());

        $this->actingAs($this->etudiant, 'api')->post('/api/profile/lettre', ['lettre' => $this->pdf('lettre.pdf')], ['Accept' => 'application/json'])->assertOk();
        $reponse = $this->postuler(['cv' => $this->pdf('cv.pdf'), 'lettre_profil' => '1'])->assertCreated()
            ->assertJsonPath('candidature.a_lettre_fichier', true);

        // La candidature garde sa propre copie : retirer la lettre du profil ne la touche pas
        $copie = Candidature::find($reponse->json('candidature.id'))->getAttributes()['lettre_fichier'];
        $this->assertStringStartsWith('lettres/', $copie);
        $this->actingAs($this->etudiant, 'api')->deleteJson('/api/profile/lettre')->assertOk();
        Storage::disk('local')->assertExists($copie);
        $this->actingAs($this->patron, 'api')->get("/api/candidature/{$reponse->json('candidature.id')}/lettre")->assertOk();
    }

    public function test_sans_lettre_ni_choix_du_profil_toujours_refuse(): void
    {
        $this->postuler(['cv' => $this->pdf('cv.pdf'), 'lettre_profil' => '0'])->assertStatus(422)
            ->assertJsonPath('errors.lettre_motivation.0', 'Écrivez votre lettre de motivation ou joignez-la en PDF.');
    }
}
