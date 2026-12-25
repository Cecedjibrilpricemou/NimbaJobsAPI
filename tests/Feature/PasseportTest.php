<?php

namespace Tests\Feature;

use App\Models\ExperienceVerifiee;
use App\Models\Passeport;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 7.2 — passeport de compétences public : désactivé par défaut, blocs choisis,
 * prénom + initiale, jamais âge / genre / email / adresse, téléphone sur choix, QR et PDF A5.
 */
class PasseportTest extends TestCase
{
    use RefreshDatabase;

    private User $candidat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->candidat = User::create(['email' => 'mamadou@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $this->candidat->id, 'prenom' => 'Mamadou', 'nom' => 'Bah', 'ville' => 'Conakry', 'quartier' => 'Matoto',
            'telephone' => '+224 620 00 00 02', 'sexe' => 'Masculin', 'date_naissance' => '1995-04-02', 'metier' => 'Électricien',
            'annees_experience' => 7, 'presentation_courte' => 'Installations et dépannages.', 'competences' => ['Câblage', 'Dépannage'],
            'langues' => [['langue' => 'Soussou', 'niveau' => 'Langue maternelle'], ['langue' => 'Français', 'niveau' => 'Courant']]]);
        $base = ['user_id' => $this->candidat->id, 'type' => 'emploi', 'structure' => 'Batiguinée', 'debut' => '2025-01-01', 'fin' => '2026-06-30',
            'competences' => ['Câblage'], 'recommande' => true, 'confirme_le' => now()];
        ExperienceVerifiee::create($base + ['source' => 'stage', 'source_id' => 1, 'titre' => 'Électricien de chantier', 'attestation_code' => 'ABCD2345EFGH']);
        ExperienceVerifiee::create($base + ['source' => 'stage', 'source_id' => 2, 'titre' => 'Poste masqué', 'masquee' => true]);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    public function test_desactive_par_defaut_avec_un_code_de_10_caracteres(): void
    {
        $r = $this->comme($this->candidat)->getJson('/api/passeport')->assertOk()
            ->assertJsonPath('passeport.actif', false)
            ->assertJsonPath('passeport.blocs', ['metier', 'experiences', 'competences']);
        $code = $r->json('passeport.code');
        $this->assertMatchesRegularExpression('/^[2-9A-HJKMNP-Z]{10}$/', $code);
        $this->assertStringContainsString('<svg', $r->json('qr_svg'));
        $this->assertStringEndsWith("/passeport/{$code}", $r->json('passeport.url'));
        // Pas de second passeport au second appel
        $this->comme($this->candidat)->getJson('/api/passeport')->assertJsonPath('passeport.code', $code);
        $this->assertSame(1, Passeport::count());

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/passeport/{$code}")->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_page_publique_sans_donnees_sensibles(): void
    {
        $code = $this->comme($this->candidat)->putJson('/api/passeport', ['actif' => true])->assertOk()->json('passeport.code');

        $this->app['auth']->forgetGuards();
        $r = $this->getJson('/api/public/passeport/' . strtolower($code))->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertJsonPath('passeport.nom', 'Mamadou B.')
            ->assertJsonPath('passeport.metier', 'Électricien')
            ->assertJsonPath('passeport.annees_experience', 7)
            ->assertJsonPath('passeport.competences', ['Câblage', 'Dépannage'])
            ->assertJsonCount(1, 'passeport.experiences')
            ->assertJsonPath('passeport.experiences.0.titre', 'Électricien de chantier')
            ->assertJsonPath('passeport.experiences.0.code_attestation', 'ABCD-2345-EFGH');
        $texte = $r->getContent();
        foreach (['mamadou@exemple.com', 'Masculin', '1995', 'Matoto', '620 00 00 02', 'Poste masqué', 'Soussou', 'Conakry'] as $interdit) {
            $this->assertStringNotContainsString($interdit, $texte, "« {$interdit} » ne doit pas être public");
        }
    }

    public function test_blocs_nom_complet_et_telephone_sur_choix(): void
    {
        $this->comme($this->candidat)->putJson('/api/passeport', ['blocs' => ['metier', 'inconnu']])
            ->assertStatus(422)->assertJsonValidationErrors('blocs.1');
        $code = $this->comme($this->candidat)->putJson('/api/passeport', [
            'actif' => true, 'blocs' => ['langues', 'ville', 'langues'], 'nom_complet' => true, 'telephone' => true,
        ])->assertOk()->assertJsonPath('passeport.blocs', ['langues', 'ville'])->json('passeport.code');

        $this->app['auth']->forgetGuards();
        $r = $this->getJson("/api/public/passeport/{$code}")->assertOk()
            ->assertJsonPath('passeport.nom', 'Mamadou Bah')
            ->assertJsonPath('passeport.telephone', '+224 620 00 00 02')
            ->assertJsonPath('passeport.ville', 'Conakry')
            ->assertJsonPath('passeport.langues.0.langue', 'Soussou')
            ->assertJsonMissingPath('passeport.experiences')
            ->assertJsonMissingPath('passeport.metier');
        $this->assertStringNotContainsString('Matoto', $r->getContent());
    }

    public function test_nouveau_lien_desactive_l_ancien(): void
    {
        $ancien = $this->comme($this->candidat)->putJson('/api/passeport', ['actif' => true])->json('passeport.code');
        $nouveau = $this->comme($this->candidat)->postJson('/api/passeport/nouveau-lien')->assertOk()->json('passeport.code');
        $this->assertNotSame($ancien, $nouveau);

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/passeport/{$ancien}")->assertNotFound();
        $this->getJson("/api/public/passeport/{$nouveau}")->assertOk();

        // Désactivé : plus rien de public
        $this->comme($this->candidat)->putJson('/api/passeport', ['actif' => false])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/passeport/{$nouveau}")->assertNotFound();
    }

    public function test_pdf_a5_seulement_si_actif(): void
    {
        $this->comme($this->candidat)->get('/api/passeport/pdf')->assertStatus(422);
        $this->comme($this->candidat)->putJson('/api/passeport', ['actif' => true])->assertOk();
        $r = $this->comme($this->candidat)->get('/api/passeport/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $r->getContent());
    }

    public function test_compte_bloque_ou_entreprise(): void
    {
        $code = $this->comme($this->candidat)->putJson('/api/passeport', ['actif' => true])->json('passeport.code');
        $this->candidat->forceFill(['bloque_le' => now()])->save();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/passeport/{$code}")->assertNotFound();

        $rh = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->comme($rh)->getJson('/api/passeport')->assertForbidden();
    }
}
