<?php

namespace Tests\Feature;

use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pas d'acceptation sans entretien, et lettre de motivation écrite OU jointe en PDF.
 */
class EntretienObligatoireTest extends TestCase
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

    private function candidature(array $champs = []): Candidature
    {
        return Candidature::create([
            'user_id' => $this->etudiant->id, 'offre_id' => $this->offre->id, 'status' => Candidature::STATUS_VUE,
            'lettre_motivation' => 'Je suis très motivé par ce poste de comptable.', 'cv' => 'cvs/test.pdf', ...$champs,
        ]);
    }

    /* ---------------- Pas d'acceptation sans entretien ---------------- */

    public function test_accepter_sans_entretien_est_refuse(): void
    {
        $c = $this->candidature();

        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'acceptee'])
            ->assertStatus(422)->assertJsonPath('message', "Programmez d'abord un entretien avec ce candidat : vous pourrez l'accepter après l'entretien.");
        $this->assertSame(Candidature::STATUS_VUE, $c->fresh()->status);
    }

    public function test_accepter_avant_l_heure_de_l_entretien_est_refuse(): void
    {
        $c = $this->candidature(['status' => 'entretien', 'date_entretien' => now()->addDay()->setTime(10, 0), 'lieu_entretien' => 'Kaloum']);

        $reponse = $this->actingAs($this->patron, 'api')->putJson("/api/validercandidatures/{$c->id}");
        $reponse->assertStatus(422);
        $this->assertStringContainsString("après l'entretien du " . now()->addDay()->format('d/m/Y') . ' à 10h00', $reponse->json('message'));
    }

    public function test_accepter_apres_l_entretien_est_possible(): void
    {
        $c = $this->candidature(['status' => 'entretien', 'date_entretien' => now()->subHour(), 'lieu_entretien' => 'Kaloum']);

        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'acceptee'])->assertOk();
        $this->assertSame(Candidature::STATUS_ACCEPTEE, $c->fresh()->status);
    }

    public function test_la_regle_vaut_aussi_pour_l_admin_et_refuser_reste_possible(): void
    {
        $admin = User::create(['email' => 'admin@exemple.com', 'password' => 'x', 'role' => 'admin']);
        $c = $this->candidature();

        $this->actingAs($admin, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'acceptee'])->assertStatus(422);
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'refusee'])->assertOk();
        $this->assertSame(Candidature::STATUS_REFUSEE, $c->fresh()->status);
    }

    public function test_une_candidature_deja_acceptee_n_est_pas_touchee(): void
    {
        $c = $this->candidature(['status' => Candidature::STATUS_ACCEPTEE]);

        // Ancienne acceptation sans entretien : renvoyer « acceptee » ne la remet pas en cause
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'acceptee'])->assertOk();
        $this->assertSame(Candidature::STATUS_ACCEPTEE, $c->fresh()->status);
    }

    /* ---------------- Lettre écrite OU jointe ---------------- */

    public function test_postuler_sans_lettre_est_refuse(): void
    {
        $this->actingAs($this->etudiant, 'api')->post('/api/postuler', [
            'offre_id' => $this->offre->id, 'cv' => $this->pdf('cv.pdf'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.lettre_motivation.0', 'Écrivez votre lettre de motivation ou joignez-la en PDF.');
    }

    public function test_postuler_avec_la_lettre_en_pdf_puis_la_telecharger(): void
    {
        $reponse = $this->actingAs($this->etudiant, 'api')->post('/api/postuler', [
            'offre_id' => $this->offre->id, 'cv' => $this->pdf('cv.pdf'), 'lettre' => $this->pdf('lettre.pdf'),
        ], ['Accept' => 'application/json']);

        $reponse->assertCreated()->assertJsonPath('candidature.a_lettre_fichier', true)
            ->assertJsonMissingPath('candidature.lettre_fichier');
        $id = $reponse->json('candidature.id');
        $this->assertCount(1, Storage::disk('local')->files('lettres'));

        // L'entreprise de l'offre l'ouvre ; un autre candidat non
        $this->actingAs($this->patron, 'api')->get("/api/candidature/{$id}/lettre")->assertOk();
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => 'x', 'role' => 'etudiant']);
        $this->actingAs($autre, 'api')->getJson("/api/candidature/{$id}/lettre")->assertForbidden();

        // Retirer la candidature supprime aussi la lettre
        Candidature::find($id)->update(['status' => Candidature::STATUS_EN_ATTENTE]);
        $this->actingAs($this->etudiant, 'api')->deleteJson("/api/candidature/{$id}")->assertOk();
        $this->assertCount(0, Storage::disk('local')->files('lettres'));
    }

    public function test_lettre_dans_un_autre_format_refusee(): void
    {
        $this->actingAs($this->etudiant, 'api')->post('/api/postuler', [
            'offre_id' => $this->offre->id, 'cv' => $this->pdf('cv.pdf'),
            'lettre' => UploadedFile::fake()->create('lettre.docx', 50, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.lettre.0', 'La lettre de motivation doit être un fichier PDF.');
    }
}
