<?php

namespace Tests\Feature;

use App\Mail\CodeConnexion;
use App\Mail\EntrepriseAVerifier;
use App\Mail\StatutCompteEntreprise;
use App\Models\Entreprise;
use App\Models\User;
use App\Services\LienDossier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Inscription entreprise vérifiée : pièces obligatoires à l'inscription,
 * aucune connexion avant la validation de l'admin, lien personnel pour
 * compléter un dossier.
 */
class InscriptionEntrepriseTest extends TestCase
{
    use RefreshDatabase;

    /** Mot de passe du compte de test, tiré au hasard à chaque test. */
    private string $mdp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mdp = 'Aa1-' . bin2hex(random_bytes(8));
        Mail::fake();
        Storage::fake('local');
        User::create(['email' => 'admin@exemple.com', 'password' => 'x', 'role' => 'admin']);
    }

    private function champs(array $autres = []): array
    {
        return [
            'nom_entreprise' => 'Atelier Test', 'forme_juridique' => 'sarl', 'secteur_activite' => 'Informatique',
            'localisation' => 'Kaloum', 'pays' => 'Guinée', 'adresse_siege' => 'Rue KA-001, Kaloum', 'contact' => '+224 620000000',
            'rccm' => 'GN.TCC.2026.B.00001', 'nif' => '123456789', 'resp_prenom' => 'Awa', 'resp_nom' => 'Camara',
            'resp_fonction' => 'Gérante', 'resp_email' => 'awa@atelier.example', 'resp_telephone' => '+224 620000001',
            'resp_representant_legal' => '1', 'email' => 'contact@atelier.example', 'password' => $this->mdp, 'cgu' => '1',
            ...$autres,
        ];
    }

    private function piece(string $nom = 'piece.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($nom, 120, 'application/pdf');
    }

    private function inscrire(array $autres = [], ?array $documents = null)
    {
        $documents ??= ['rccm' => $this->piece(), 'nif' => $this->piece(), 'identite' => $this->piece()];
        return $this->post('/api/register/entreprise', [...$this->champs($autres), 'documents' => $documents], ['Accept' => 'application/json']);
    }

    private function codeEnvoye(): string
    {
        return Mail::queued(CodeConnexion::class)->last()->code;
    }

    public function test_les_pieces_sont_obligatoires_a_l_inscription(): void
    {
        $this->inscrire([], [])->assertStatus(422);
        $this->inscrire([], ['rccm' => $this->piece(), 'nif' => $this->piece()])
            ->assertStatus(422)->assertJsonValidationErrors(['documents.identite']);
        $this->assertSame(0, Entreprise::count());
    }

    public function test_inscription_puis_code_le_dossier_part_a_l_admin_sans_connexion(): void
    {
        $reponse = $this->inscrire()->assertCreated()->assertJsonMissingPath('access_token');
        $entreprise = Entreprise::first();
        $this->assertSame('brouillon', $entreprise->statut);
        $this->assertSame(3, $entreprise->documents()->count());
        Mail::assertNotQueued(EntrepriseAVerifier::class); // pas avant la vérification de l'email

        $this->postJson('/api/login/otp/verifier', ['challenge' => $reponse->json('challenge'), 'code' => $this->codeEnvoye()])
            ->assertOk()
            ->assertJsonMissingPath('access_token')
            ->assertJson(['verification_entreprise' => true, 'statut_entreprise' => 'en_cours']);

        $this->assertSame('en_cours', $entreprise->fresh()->statut);
        Mail::assertQueued(EntrepriseAVerifier::class, fn ($m) => $m->hasTo('admin@exemple.com'));
        Mail::assertQueued(StatutCompteEntreprise::class, fn ($m) => $m->statut === 'en_cours' && $m->hasTo('contact@atelier.example'));
    }

    public function test_pas_de_connexion_avant_la_validation(): void
    {
        $this->inscrire()->assertCreated();
        Entreprise::first()->update(['statut' => 'en_cours']);

        $this->postJson('/api/login', ['email' => 'contact@atelier.example', 'password' => $this->mdp, 'espace' => 'pro'])
            ->assertForbidden()->assertJsonMissingPath('challenge')
            ->assertJson(['statut_entreprise' => 'en_cours']);

        Entreprise::first()->update(['statut' => 'annuler', 'motif_decision' => 'Documents falsifiés.']);
        $this->postJson('/api/login', ['email' => 'contact@atelier.example', 'password' => $this->mdp, 'espace' => 'pro'])
            ->assertForbidden()->assertJsonFragment(['statut_entreprise' => 'annuler']);
        $this->assertStringContainsString('Documents falsifiés.', $this->postJson('/api/login', [
            'email' => 'contact@atelier.example', 'password' => $this->mdp, 'espace' => 'pro'])->json('error'));
    }

    public function test_une_entreprise_validee_se_connecte_normalement(): void
    {
        $this->inscrire()->assertCreated();
        Entreprise::first()->update(['statut' => 'valider']);

        $this->postJson('/api/login', ['email' => 'contact@atelier.example', 'password' => $this->mdp, 'espace' => 'pro'])
            ->assertStatus(202)->assertJsonStructure(['challenge']);
    }

    public function test_activite_informelle_identite_et_photo_de_l_atelier(): void
    {
        $sans = ['forme_juridique' => 'informel', 'rccm' => '', 'nif' => ''];
        $this->inscrire($sans, ['identite' => $this->piece()])->assertStatus(422)->assertJsonValidationErrors(['documents.atelier']);
        $this->inscrire($sans, ['identite' => $this->piece(), 'atelier' => UploadedFile::fake()->create('atelier.jpg', 200, 'image/jpeg')])->assertCreated();
        $this->assertSame('informel', Entreprise::first()->forme_juridique);
    }

    public function test_lien_personnel_pour_completer_le_dossier(): void
    {
        $this->inscrire()->assertCreated();
        $entreprise = Entreprise::first();
        $entreprise->update(['statut' => 'a_completer']);
        $adresse = LienDossier::creer($entreprise);
        $jeton = basename($adresse);
        $this->assertStringContainsString('/pro/completer/', $adresse);

        $this->getJson("/api/public/dossier/{$jeton}")->assertOk()
            ->assertJsonPath('entreprise.statut', 'a_completer')
            ->assertJsonMissingPath('entreprise.lien_dossier_hash');
        $this->post("/api/public/dossier/{$jeton}/documents/nif", ['fichier' => $this->piece('nif.pdf')], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson("/api/public/dossier/{$jeton}/soumettre")->assertOk()->assertJsonPath('dossier.entreprise.statut', 'en_cours');
        Mail::assertQueued(EntrepriseAVerifier::class, fn ($m) => $m->complete === true);

        // Lien à usage unique : plus valable une fois le dossier renvoyé
        $this->getJson("/api/public/dossier/{$jeton}")->assertStatus(410);
    }

    public function test_lien_expire_ou_inconnu(): void
    {
        $this->inscrire()->assertCreated();
        $entreprise = Entreprise::first();
        $entreprise->update(['statut' => 'a_completer']);
        $jeton = basename(LienDossier::creer($entreprise));
        $entreprise->forceFill(['lien_dossier_expire_le' => now()->subMinute()])->save();

        $this->getJson("/api/public/dossier/{$jeton}")->assertStatus(410)->assertJson(['lien_expire' => true]);
        $this->getJson('/api/public/dossier/' . str_repeat('a', 48))->assertStatus(410);

        // Connexion avec le bon mot de passe : un nouveau lien est renvoyé par email
        $this->postJson('/api/login', ['email' => 'contact@atelier.example', 'password' => $this->mdp, 'espace' => 'pro'])
            ->assertForbidden()->assertJson(['statut_entreprise' => 'a_completer']);
        Mail::assertQueued(StatutCompteEntreprise::class, fn ($m) => $m->statut === 'a_completer' && str_contains($m->lienConnexion, '/pro/completer/'));
        $this->assertTrue(LienDossier::valable($entreprise->fresh()));
    }

    public function test_demande_de_complements_envoie_le_lien(): void
    {
        $this->inscrire()->assertCreated();
        $entreprise = Entreprise::first();
        $entreprise->update(['statut' => 'en_cours']);
        $admin = User::where('role', 'admin')->first();

        $this->actingAs($admin, 'api')
            ->postJson("/api/admin/entreprises/{$entreprise->user_id}/completer", ['message' => 'Merci de renvoyer un NIF lisible.'])
            ->assertOk();
        $this->assertSame('a_completer', $entreprise->fresh()->statut);
        Mail::assertQueued(StatutCompteEntreprise::class, fn ($m) => $m->statut === 'a_completer' && str_contains($m->lienConnexion, '/pro/completer/'));
    }
}
