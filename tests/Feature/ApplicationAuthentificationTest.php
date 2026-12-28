<?php

namespace Tests\Feature;

use App\Mail\CodeConnexion;
use App\Mail\EmailSimple;
use App\Models\User;
use App\Services\ApplicationAuthentification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Paramètres > Sécurité : application d'authentification exigée pour les
 * admins, emails aux autres admins, connexion avec QR code puis code, codes
 * de secours, remise à zéro.
 */
class ApplicationAuthentificationTest extends TestCase
{
    use RefreshDatabase;

    private User $moi;
    private User $collegue;
    private User $bloque;
    private string $mdp;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->mdp = 'Aa1-' . bin2hex(random_bytes(8));
        $this->moi = User::create(['email' => 'chef@exemple.com', 'password' => $this->mdp, 'role' => 'admin']);
        $this->collegue = User::create(['email' => 'collegue@exemple.com', 'password' => $this->mdp, 'role' => 'admin']);
        $this->bloque = User::create(['email' => 'ancien@exemple.com', 'password' => $this->mdp, 'role' => 'admin']);
        $this->bloque->forceFill(['bloque_le' => now()])->save();
    }

    private function service(): ApplicationAuthentification
    {
        return app(ApplicationAuthentification::class);
    }

    /** Code de l'application pour la clé affichée (décalage en pas de 30 s). */
    private function code(string $cle, int $decalage = 0): string
    {
        $s = $this->service();
        return $s->codePourPas($s->decoderBase32(str_replace(' ', '', $cle)), intdiv(time(), 30) + $decalage);
    }

    private function connexion(User $u)
    {
        return $this->postJson('/api/login', ['email' => $u->email, 'password' => $this->mdp, 'espace' => 'admin']);
    }

    /** J'active l'interrupteur : je configure mon application puis je confirme. */
    private function activer(): array
    {
        $cle = $this->actingAs($this->moi, 'api')
            ->postJson('/api/admin/securite/mon-application', ['mot_de_passe' => $this->mdp])
            ->assertOk()->json('cle');
        $reponse = $this->actingAs($this->moi, 'api')->putJson('/api/admin/securite', [
            'application_exigee' => true, 'mot_de_passe' => $this->mdp, 'code' => $this->code($cle),
        ])->assertOk();
        return [$cle, $reponse];
    }

    public function test_desactive_par_defaut_les_admins_gardent_le_code_email(): void
    {
        $this->actingAs($this->moi, 'api')->getJson('/api/admin/securite')
            ->assertOk()->assertJsonPath('application_exigee', false)
            ->assertJsonPath('moi.application_configuree', false)
            ->assertJsonCount(2, 'admins');

        $this->connexion($this->collegue)->assertStatus(202)->assertJsonMissingPath('mode');
        Mail::assertQueued(CodeConnexion::class, fn ($m) => $m->hasTo('collegue@exemple.com'));
    }

    public function test_activation_avec_mot_de_passe_et_code_puis_email_aux_autres_admins(): void
    {
        $this->actingAs($this->moi, 'api')
            ->postJson('/api/admin/securite/mon-application', ['mot_de_passe' => 'faux'])
            ->assertStatus(422)->assertJsonPath('error', 'Mot de passe incorrect.');

        $prep = $this->actingAs($this->moi, 'api')
            ->postJson('/api/admin/securite/mon-application', ['mot_de_passe' => $this->mdp])->assertOk();
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $prep->json('qr'));

        // Mauvais code : rien ne change, pas de 401 (la session reste ouverte)
        $this->actingAs($this->moi, 'api')->putJson('/api/admin/securite', [
            'application_exigee' => true, 'mot_de_passe' => $this->mdp, 'code' => '000000',
        ])->assertStatus(422);
        $this->assertFalse($this->service()->exigee());

        $ok = $this->actingAs($this->moi, 'api')->putJson('/api/admin/securite', [
            'application_exigee' => true, 'mot_de_passe' => $this->mdp, 'code' => $this->code($prep->json('cle')),
        ])->assertOk()->assertJsonPath('application_exigee', true)->assertJsonPath('emails_envoyes', 1);
        $this->assertCount(10, $ok->json('codes_secours'));
        $this->assertTrue($this->service()->exigee());

        // Un email au collègue, aucun au compte bloqué ni à moi
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('collegue@exemple.com')
            && str_contains($m->titre, 'obligatoire') && str_contains(implode(' ', $m->lignes), 'QR code'));
        Mail::assertNotQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('ancien@exemple.com') || $m->hasTo('chef@exemple.com'));

        // Le secret n'est jamais renvoyé
        $this->assertArrayNotHasKey('totp_secret', $this->moi->fresh()->toArray());
    }

    public function test_connexion_avec_le_code_de_l_application_sans_email(): void
    {
        [$cle] = $this->activer();
        Mail::fake();

        $demande = $this->connexion($this->moi)->assertStatus(202)
            ->assertJsonPath('mode', 'application')->assertJsonPath('configuration_requise', false);
        Mail::assertNotQueued(CodeConnexion::class);

        // Pas de renvoi par email
        $this->postJson('/api/login/otp/renvoyer', ['challenge' => $demande->json('challenge')])->assertStatus(422);

        $this->postJson('/api/login/otp/verifier', ['challenge' => $demande->json('challenge'), 'code' => $this->code($cle, 1)])
            ->assertOk()->assertJsonStructure(['access_token'])->assertJsonPath('codes_secours', null);

        // Le même code ne sert pas deux fois
        $encore = $this->connexion($this->moi)->json('challenge');
        $this->postJson('/api/login/otp/verifier', ['challenge' => $encore, 'code' => $this->code($cle, 1)])
            ->assertStatus(422)->assertJsonPath('essais_restants', 4);
    }

    public function test_code_de_secours_une_seule_fois(): void
    {
        [, $reponse] = $this->activer();
        $secours = $reponse->json('codes_secours.0');

        $challenge = $this->connexion($this->moi)->json('challenge');
        $this->postJson('/api/login/otp/verifier', ['challenge' => $challenge, 'code' => strtolower($secours)])->assertOk();
        $this->assertSame(9, ApplicationAuthentification::codesSecoursRestants($this->moi->fresh()));

        $challenge = $this->connexion($this->moi)->json('challenge');
        $this->postJson('/api/login/otp/verifier', ['challenge' => $challenge, 'code' => $secours])->assertStatus(422);
    }

    public function test_premiere_connexion_d_un_collegue_qr_code_puis_codes_de_secours(): void
    {
        $this->activer();

        $demande = $this->connexion($this->collegue)->assertStatus(202)->assertJsonPath('configuration_requise', true);
        $challenge = $demande->json('challenge');

        $this->postJson('/api/login/otp/verifier', ['challenge' => $challenge, 'code' => '123456'])
            ->assertStatus(422)->assertJsonPath('error', "Scannez d'abord le QR code avec votre application.");

        $cle = $this->postJson('/api/login/application/configurer', ['challenge' => $challenge])
            ->assertOk()->assertJsonStructure(['qr', 'cle'])->json('cle');

        $ok = $this->postJson('/api/login/otp/verifier', ['challenge' => $challenge, 'code' => $this->code($cle)])
            ->assertOk()->assertJsonStructure(['access_token']);
        $this->assertCount(10, $ok->json('codes_secours'));
        $this->assertTrue(ApplicationAuthentification::estConfiguree($this->collegue->fresh()));

        // Déjà configurée : plus de QR code
        $autre = $this->connexion($this->collegue)->json('challenge');
        $this->postJson('/api/login/application/configurer', ['challenge' => $autre])->assertStatus(409);
    }

    public function test_cinq_codes_faux_il_faut_se_reconnecter(): void
    {
        $this->activer();
        $challenge = $this->connexion($this->moi)->json('challenge');
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login/otp/verifier', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(422);
        }
        $this->postJson('/api/login/otp/verifier', ['challenge' => $challenge, 'code' => '000000'])
            ->assertStatus(410)->assertJsonPath('recommencer', true);
    }

    public function test_les_candidats_gardent_le_code_email(): void
    {
        $this->activer();
        $candidat = User::create(['email' => 'candidat@exemple.com', 'password' => $this->mdp, 'role' => 'etudiant']);
        $this->postJson('/api/login', ['email' => $candidat->email, 'password' => $this->mdp, 'espace' => 'candidat'])
            ->assertStatus(202)->assertJsonMissingPath('mode');
        Mail::assertQueued(CodeConnexion::class, fn ($m) => $m->hasTo('candidat@exemple.com'));
    }

    public function test_desactivation_previent_les_autres_admins(): void
    {
        [$cle] = $this->activer();
        Mail::fake();

        $this->actingAs($this->moi, 'api')->putJson('/api/admin/securite', [
            'application_exigee' => false, 'mot_de_passe' => $this->mdp, 'code' => $this->code($cle, 1),
        ])->assertOk()->assertJsonPath('application_exigee', false)->assertJsonPath('emails_envoyes', 1);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('collegue@exemple.com')
            && $m->titre === 'Retour au code reçu par email');

        $this->connexion($this->moi)->assertStatus(202)->assertJsonMissingPath('mode');
    }

    public function test_remise_a_zero_de_l_application_d_un_collegue(): void
    {
        [$cle] = $this->activer();
        $this->service()->preparer($this->collegue);
        $this->collegue->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_active_le' => now()])->save();

        $this->actingAs($this->moi, 'api')
            ->postJson("/api/admin/securite/admins/{$this->moi->id}/reinitialiser", ['mot_de_passe' => $this->mdp, 'code' => $this->code($cle, 1)])
            ->assertStatus(422);

        $this->actingAs($this->moi, 'api')
            ->postJson("/api/admin/securite/admins/{$this->collegue->id}/reinitialiser", ['mot_de_passe' => $this->mdp, 'code' => $this->code($cle, 1)])
            ->assertOk()->assertJsonPath('email_envoye', true);
        $this->assertFalse(ApplicationAuthentification::estConfiguree($this->collegue->fresh()));
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('collegue@exemple.com') && str_contains($m->titre, 'remise à zéro'));
    }

    public function test_nouveaux_codes_de_secours(): void
    {
        [$cle, $reponse] = $this->activer();
        $ancien = $reponse->json('codes_secours.0');

        $nouveaux = $this->actingAs($this->moi, 'api')
            ->postJson('/api/admin/securite/codes-secours', ['mot_de_passe' => $this->mdp, 'code' => $this->code($cle, 1)])
            ->assertOk()->json('codes_secours');
        $this->assertCount(10, $nouveaux);

        $challenge = $this->connexion($this->moi)->json('challenge');
        $this->postJson('/api/login/otp/verifier', ['challenge' => $challenge, 'code' => $ancien])->assertStatus(422);
    }

    public function test_reserve_aux_admins(): void
    {
        $this->getJson('/api/admin/securite')->assertStatus(401);
        $candidat = User::create(['email' => 'candidat@exemple.com', 'password' => $this->mdp, 'role' => 'etudiant']);
        $this->actingAs($candidat, 'api')->getJson('/api/admin/securite')->assertStatus(403);
    }

    public function test_commande_de_secours_sur_le_serveur(): void
    {
        $this->activer();
        $this->artisan('admin:reinitialiser-application', ['email' => 'chef@exemple.com'])->assertExitCode(0);
        $this->assertFalse(ApplicationAuthentification::estConfiguree($this->moi->fresh()));
        $this->artisan('admin:reinitialiser-application', ['email' => 'inconnu@exemple.com'])->assertExitCode(1);
    }

    public function test_codes_totp_conformes_a_la_rfc(): void
    {
        // Vecteur de test RFC 6238 (SHA1, secret « 12345678901234567890 », t = 59 s)
        $this->assertSame('287082', $this->service()->codePourPas('12345678901234567890', 1));
    }
}
