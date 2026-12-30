<?php

namespace Tests\Feature;

use App\Mail\CodeConnexion;
use App\Models\Entreprise;
use App\Models\User;
use App\Services\ConnexionGoogle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use Tests\TestCase;

/**
 * Connexion et inscription avec un compte Google : candidats et entreprises,
 * jamais les administrateurs. Le jeton n'est jamais placé dans une adresse :
 * le retour de Google donne un code à usage unique, échangé par la page.
 */
class ConnexionGoogleTest extends TestCase
{
    use RefreshDatabase;

    private const FRONT = 'https://front.exemple';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        config([
            'app.front_url' => self::FRONT,
            'services.google.client_id' => 'client-essai',
            'services.google.client_secret' => 'secret-essai',
            'services.google.redirect' => 'https://api.exemple/api/auth/google/retour',
        ]);
    }

    /** Google répond avec ce compte au retour. */
    private function google(string $email, bool $verifie = true, string $id = 'g-123'): void
    {
        $u = (new GoogleUser())->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verifie, 'given_name' => 'Awa', 'family_name' => 'Diallo'])
            ->map(['id' => $id, 'email' => $email, 'name' => 'Awa Diallo', 'avatar' => null]);
        // Vrai fournisseur pour le départ (adresse Google), réponse simulée au retour
        $vrai = (new GoogleProvider(request(), 'client-essai', 'secret-essai', 'https://api.exemple/api/auth/google/retour'))->stateless();
        $provider = Mockery::mock($vrai);
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($u);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    /** Départ vers Google : renvoie l'état signé et le témoin posé sur le navigateur. */
    private function depart(string $espace = 'candidat', ?int $offre = null): array
    {
        $r = $this->get('/api/auth/google/redirection?espace=' . $espace . ($offre ? "&offre={$offre}" : ''));
        $r->assertRedirect();
        $url = $r->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $temoin = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === ConnexionGoogle::TEMOIN);
        $this->assertNotNull($temoin);
        $this->assertTrue($temoin->isHttpOnly());
        return [$q['state'], $temoin->getValue()];
    }

    /** Retour de Google ; renvoie l'adresse de la page où le navigateur est envoyé. */
    private function retour(string $espace = 'candidat', ?int $offre = null): string
    {
        [$etat, $temoin] = $this->depart($espace, $offre);
        $r = $this->withUnencryptedCookie(ConnexionGoogle::TEMOIN, $temoin)->get('/api/auth/google/retour?code=abc&state=' . urlencode($etat));
        $r->assertRedirect();
        return $r->headers->get('Location');
    }

    private function param(string $url, string $nom): ?string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        return $q[$nom] ?? null;
    }

    private function candidat(string $email = 'awa@exemple.com'): User
    {
        $u = User::create(['email' => $email, 'password' => 'Aa1-' . Str::random(12), 'role' => 'etudiant']);
        $u->forceFill(\App\Support\Conditions::acceptation())->save();
        return $u;
    }

    public function test_le_depart_demande_seulement_email_et_profil_et_pose_un_temoin(): void
    {
        $r = $this->get('/api/auth/google/redirection?espace=candidat');
        $url = $r->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('client-essai', $q['client_id']);
        $this->assertEqualsCanonicalizing(['openid', 'profile', 'email'], explode(' ', $q['scope']));
        $this->assertNotEmpty($q['state']);
    }

    public function test_pas_de_google_pour_le_back_office(): void
    {
        $this->get('/api/auth/google/redirection?espace=admin')->assertStatus(422);
    }

    public function test_candidat_existant_relie_et_connecte_sans_code_email(): void
    {
        $awa = $this->candidat();
        $this->google('Awa@Exemple.com');
        $url = $this->retour();

        $this->assertStringStartsWith(self::FRONT . '/connexion', $url);
        $code = $this->param($url, 'google');
        $this->assertNotNull($code);
        $this->assertStringNotContainsString('access_token', $url);
        $this->assertSame('g-123', $awa->fresh()->google_id);

        $this->postJson('/api/auth/google/connexion', ['code' => $code, 'espace' => 'candidat'])
            ->assertOk()->assertJsonStructure(['access_token'])->assertJson(['role' => 'etudiant']);
        Mail::assertNotQueued(CodeConnexion::class);
        $this->assertNotNull($awa->fresh()->email_verified_at);
    }

    public function test_le_code_ne_sert_qu_une_fois(): void
    {
        $this->candidat();
        $this->google('awa@exemple.com');
        $code = $this->param($this->retour(), 'google');
        $this->postJson('/api/auth/google/connexion', ['code' => $code, 'espace' => 'candidat'])->assertOk();
        $this->postJson('/api/auth/google/connexion', ['code' => $code, 'espace' => 'candidat'])->assertStatus(410);
    }

    public function test_le_code_expire_apres_deux_minutes(): void
    {
        $this->candidat();
        $this->google('awa@exemple.com');
        $code = $this->param($this->retour(), 'google');
        $this->travel(3)->minutes();
        $this->postJson('/api/auth/google/connexion', ['code' => $code, 'espace' => 'candidat'])->assertStatus(410);
    }

    public function test_retour_sans_temoin_du_navigateur_refuse(): void
    {
        $this->candidat();
        $this->google('awa@exemple.com');
        [$etat] = $this->depart();
        $url = $this->get('/api/auth/google/retour?code=abc&state=' . urlencode($etat))->headers->get('Location');
        $this->assertSame('echec', $this->param($url, 'google_erreur'));
        $this->assertNull(User::where('email', 'awa@exemple.com')->value('google_id'));
    }

    public function test_email_google_non_verifie_refuse(): void
    {
        $this->candidat();
        $this->google('awa@exemple.com', false);
        $url = $this->retour();
        $this->assertSame('email_non_verifie', $this->param($url, 'google_erreur'));
        $this->assertNull(User::where('email', 'awa@exemple.com')->value('google_id'));
    }

    public function test_annulation_chez_google(): void
    {
        [$etat, $temoin] = $this->depart();
        $url = $this->withUnencryptedCookie(ConnexionGoogle::TEMOIN, $temoin)
            ->get('/api/auth/google/retour?error=access_denied&state=' . urlencode($etat))->headers->get('Location');
        $this->assertSame('annule', $this->param($url, 'google_erreur'));
    }

    public function test_administrateur_jamais_par_google(): void
    {
        User::create(['email' => 'admin@exemple.com', 'password' => 'x', 'role' => 'admin']);
        $this->google('admin@exemple.com');
        $url = $this->retour();
        $this->assertSame('admin', $this->param($url, 'google_erreur'));
        $this->assertNull(User::where('email', 'admin@exemple.com')->value('google_id'));
    }

    public function test_compte_bloque_reste_bloque(): void
    {
        $awa = $this->candidat();
        $awa->forceFill(['bloque_le' => now()])->save();
        $this->google('awa@exemple.com');
        $code = $this->param($this->retour(), 'google');
        $this->postJson('/api/auth/google/connexion', ['code' => $code, 'espace' => 'candidat'])
            ->assertStatus(403)->assertJson(['compte_bloque' => true]);
    }

    public function test_compte_candidat_depuis_l_espace_pro_refuse_comme_le_mot_de_passe(): void
    {
        $this->candidat();
        $this->google('awa@exemple.com');
        $code = $this->param($this->retour('pro'), 'google');
        $this->postJson('/api/auth/google/connexion', ['code' => $code, 'espace' => 'pro'])
            ->assertStatus(403)->assertJson(['espace_attendu' => 'candidat']);
    }

    public function test_nouveau_candidat_termine_son_inscription_puis_est_connecte(): void
    {
        $this->google('nouvelle@exemple.com', true, 'g-999');
        $url = $this->retour();
        $this->assertStringStartsWith(self::FRONT . '/InscriptionEtudiant?google_inscription=', $url);
        $code = $this->param($url, 'google_inscription');
        $this->assertSame(0, User::count());

        $this->getJson("/api/auth/google/inscription/{$code}")
            ->assertOk()->assertJson(['email' => 'nouvelle@exemple.com', 'prenom' => 'Awa', 'nom' => 'Diallo', 'espace' => 'candidat']);

        $r = $this->postJson('/api/register/etudiant', [
            'google_inscription' => $code, 'email' => 'autre@pirate.example', 'type_profil' => 'etudiant', 'cgu' => true,
            'prenom' => 'Awa', 'nom' => 'Diallo', 'sexe' => 'Féminin', 'date_naissance' => '2003-05-10', 'telephone' => '+224 620 11 22 33',
            'pays' => 'Guinée', 'etablissement' => 'UGLC', 'faculte' => 'Sciences', 'filiere' => 'Informatique', 'niveau_etude' => 'Licence 3',
        ]);
        $r->assertCreated()->assertJsonStructure(['access_token']);

        $u = User::where('email', 'nouvelle@exemple.com')->firstOrFail();
        $this->assertSame('g-999', $u->google_id);
        $this->assertFalse((bool) $u->mot_de_passe_choisi);
        $this->assertNotNull($u->email_verified_at);
        $this->assertFalse(User::where('email', 'autre@pirate.example')->exists());
        // Le code d'inscription ne sert qu'une fois
        $this->getJson("/api/auth/google/inscription/{$code}")->assertStatus(410);
    }

    public function test_inscription_garde_l_offre_d_origine(): void
    {
        $this->google('nouvelle@exemple.com');
        $code = $this->param($this->retour('candidat', 42), 'google_inscription');
        $this->getJson("/api/auth/google/inscription/{$code}")->assertJson(['offre' => 42]);
    }

    public function test_code_d_inscription_inconnu(): void
    {
        $this->getJson('/api/auth/google/inscription/' . Str::random(40))->assertStatus(410);
        $this->postJson('/api/register/etudiant', ['google_inscription' => Str::random(40), 'type_profil' => 'etudiant'])->assertStatus(410);
    }

    public function test_nouvelle_entreprise_son_dossier_part_directement_a_l_admin(): void
    {
        User::create(['email' => 'admin@exemple.com', 'password' => 'x', 'role' => 'admin']);
        $this->google('contact@atelier.example', true, 'g-ent');
        $url = $this->retour('pro');
        $this->assertStringStartsWith(self::FRONT . '/pro/inscription', $url);
        $code = $this->param($url, 'google_inscription');

        $piece = fn () => UploadedFile::fake()->create('piece.pdf', 120, 'application/pdf');
        $r = $this->post('/api/register/entreprise', [
            'google_inscription' => $code,
            'nom_entreprise' => 'Atelier Test', 'forme_juridique' => 'sarl', 'secteur_activite' => 'Informatique',
            'localisation' => 'Kaloum', 'pays' => 'Guinée', 'adresse_siege' => 'Rue KA-001, Kaloum', 'contact' => '+224 620000000',
            'rccm' => 'GN.TCC.2026.B.00001', 'nif' => '123456789', 'resp_prenom' => 'Awa', 'resp_nom' => 'Camara',
            'resp_fonction' => 'Gérante', 'resp_email' => 'awa@atelier.example', 'resp_telephone' => '+224 620000001',
            'resp_representant_legal' => '1', 'cgu' => '1',
            'documents' => ['rccm' => $piece(), 'nif' => $piece(), 'identite' => $piece()],
        ], ['Accept' => 'application/json']);

        $r->assertCreated()->assertJson(['verification_entreprise' => true])->assertJsonMissing(['otp_requis' => true]);
        Mail::assertNotQueued(CodeConnexion::class);
        $u = User::where('email', 'contact@atelier.example')->firstOrFail();
        $this->assertSame('g-ent', $u->google_id);
        $this->assertNotNull($u->email_verified_at);
        $this->assertNotSame('brouillon', Entreprise::firstOrFail()->statut);
    }

    public function test_entreprise_non_validee_ne_se_connecte_pas(): void
    {
        $u = User::create(['email' => 'contact@atelier.example', 'password' => 'x', 'role' => 'entreprise']);
        $u->forceFill(['email_verified_at' => now()])->save();
        Entreprise::create([
            'user_id' => $u->id, 'nom_entreprise' => 'Atelier', 'secteur_activite' => 'BTP', 'statut' => 'en_cours', 'contact' => '+224 620000009',
        ]);
        $this->google('contact@atelier.example');
        $code = $this->param($this->retour('pro'), 'google');
        $this->postJson('/api/auth/google/connexion', ['code' => $code, 'espace' => 'pro'])
            ->assertStatus(403)->assertJsonMissing(['access_token']);
    }

    public function test_detacher_google_demande_un_mot_de_passe(): void
    {
        $awa = $this->candidat();
        $awa->forceFill(['google_id' => 'g-123', 'mot_de_passe_choisi' => false])->save();

        $this->actingAs($awa, 'api')->getJson('/api/me')->assertJson(['google_relie' => true, 'mot_de_passe_choisi' => false])
            ->assertJsonMissingPath('google_id');
        $this->actingAs($awa, 'api')->deleteJson('/api/compte/google')->assertStatus(422);

        // Premier mot de passe : pas d'ancien mot de passe à donner
        $this->actingAs($awa, 'api')->postJson('/api/utilisateur/changer-mot-de-passe', ['nouveau_mot_de_passe' => 'Nouveau-Mdp-2026'])->assertOk();
        $this->assertTrue((bool) $awa->fresh()->mot_de_passe_choisi);

        $this->actingAs($awa->fresh(), 'api')->deleteJson('/api/compte/google')->assertOk();
        $this->assertNull($awa->fresh()->google_id);
    }

    public function test_compte_google_sans_mot_de_passe_se_supprime_en_confirmant_son_email(): void
    {
        $awa = $this->candidat();
        $awa->forceFill(['google_id' => 'g-123', 'mot_de_passe_choisi' => false])->save();
        // Vrai jeton : la suppression déconnecte (invalide le jeton)
        $jeton = ['Authorization' => 'Bearer ' . auth('api')->login($awa)];
        $this->deleteJson('/api/compte', ['confirmation' => 'autre@exemple.com'], $jeton)->assertStatus(422);
        $this->deleteJson('/api/compte', ['confirmation' => 'AWA@exemple.com'], $jeton)->assertOk();
        $this->assertNull(User::find($awa->id));
    }
}
