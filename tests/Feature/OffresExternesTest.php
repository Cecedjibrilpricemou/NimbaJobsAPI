<?php

namespace Tests\Feature;

use App\Models\CandidatureExterne;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Offres sur le site de l'organisme : clics, « J'ai postulé », origine de l'inscription, statistiques admin. */
class OffresExternesTest extends TestCase
{
    use RefreshDatabase;

    private Offre $bourse;
    private Offre $interne;
    private const NAVIGATEUR = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/131'];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        $commun = ['description' => 'Description', 'duree' => '6 mois', 'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry',
            'remuneration' => 'a_negocier', 'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addMonths(2)->toDateString()];
        $this->bourse = Offre::create([...$commun, 'titre' => 'Bourse de master', 'type' => 'bourse', 'organisme' => 'Fondation Avenir',
            'lien_candidature' => 'https://fondation.exemple.org/candidater']);
        $patron = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise']);
        $entreprise = Entreprise::create(['user_id' => $patron->id, 'nom_entreprise' => 'Atelier', 'secteur_activite' => 'Informatique',
            'contact' => 'Fatou', 'statut' => 'valider']);
        $this->interne = Offre::create([...$commun, 'titre' => 'Stage comptable', 'type' => 'stage', 'entreprise_id' => $entreprise->id]);
    }

    private function etudiant(string $email = 'awa@exemple.com'): User
    {
        return User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
    }

    public function test_clic_compte_une_fois_par_jour_sans_les_robots(): void
    {
        $this->withHeaders(self::NAVIGATEUR)->postJson("/api/public/offres/{$this->bourse->id}/clic-externe")->assertNoContent();
        $this->withHeaders(self::NAVIGATEUR)->postJson("/api/public/offres/{$this->bourse->id}/clic-externe")->assertNoContent();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone) Safari/604'])->postJson("/api/public/offres/{$this->bourse->id}/clic-externe")->assertNoContent();
        $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->postJson("/api/public/offres/{$this->bourse->id}/clic-externe")->assertNoContent();
        $this->assertSame(2, (int) \DB::table('offre_clics_externes')->where('offre_id', $this->bourse->id)->sum('clics'));

        // Offre qui se postule sur la plateforme : refusé
        $this->withHeaders(self::NAVIGATEUR)->postJson("/api/public/offres/{$this->interne->id}/clic-externe")->assertNotFound();
        $this->postJson('/api/public/offres/999999/clic-externe')->assertNotFound();
    }

    public function test_j_ai_postule_ajoute_retire_et_reste_unique(): void
    {
        $awa = $this->etudiant();
        $this->postJson("/api/offres/{$this->bourse->id}/postule-ailleurs")->assertUnauthorized();

        $moi = $this->actingAs($awa, 'api');
        $moi->postJson("/api/offres/{$this->bourse->id}/postule-ailleurs")->assertCreated()
            ->assertJsonPath('candidature.offre.organisme', 'Fondation Avenir')
            ->assertJsonPath('candidature.offre.lien_candidature', 'https://fondation.exemple.org/candidater');
        $moi->postJson("/api/offres/{$this->bourse->id}/postule-ailleurs")->assertOk();
        $this->assertSame(1, CandidatureExterne::count());
        $moi->postJson("/api/offres/{$this->interne->id}/postule-ailleurs")->assertNotFound();

        $moi->getJson('/api/candidatures-externes')->assertOk()->assertJsonCount(1)->assertJsonPath('0.offre.titre', 'Bourse de master')
            ->assertJsonPath('0.offre.visible', true);
        // Chacun ne voit que les siennes
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->etudiant('autre@exemple.com'), 'api')->getJson('/api/candidatures-externes')->assertJsonCount(0);

        $this->app['auth']->forgetGuards();
        $this->actingAs($awa, 'api')->deleteJson("/api/offres/{$this->bourse->id}/postule-ailleurs")->assertOk();
        $this->assertSame(0, CandidatureExterne::count());
    }

    public function test_inscription_garde_l_offre_d_origine_seulement_si_externe(): void
    {
        $donnees = fn (string $email, $origine) => [
            'email' => $email, 'password' => 'MotDePasse123', 'type_profil' => 'etudiant', 'cgu' => true, 'offre_origine' => $origine,
            'prenom' => 'Awa', 'nom' => 'Diallo', 'sexe' => 'Féminin', 'date_naissance' => '2003-05-10', 'telephone' => '+224 620 11 22 33',
            'pays' => 'Guinée', 'etablissement' => 'UGLC', 'faculte' => 'Sciences', 'filiere' => 'Informatique', 'niveau_etude' => 'Licence 3',
        ];
        $this->postJson('/api/register/etudiant', $donnees('a@exemple.com', $this->bourse->id))->assertCreated();
        $this->assertSame($this->bourse->id, User::where('email', 'a@exemple.com')->value('origine_offre_id'));

        $this->postJson('/api/register/etudiant', $donnees('b@exemple.com', $this->interne->id))->assertCreated();
        $this->assertNull(User::where('email', 'b@exemple.com')->value('origine_offre_id'));
        $this->postJson('/api/register/etudiant', $donnees('c@exemple.com', 999999))->assertCreated();
        $this->assertNull(User::where('email', 'c@exemple.com')->value('origine_offre_id'));
    }

    public function test_statistiques_admin_en_nombres_seulement(): void
    {
        $admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin']);
        $this->withHeaders(self::NAVIGATEUR)->postJson("/api/public/offres/{$this->bourse->id}/clic-externe");
        $awa = $this->etudiant();
        $awa->forceFill(['origine_offre_id' => $this->bourse->id])->save();
        CandidatureExterne::create(['user_id' => $awa->id, 'offre_id' => $this->bourse->id]);

        $this->actingAs($this->etudiant('x@exemple.com'), 'api')->getJson('/api/admin/offres-externes')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $r = $this->actingAs($admin, 'api')->getJson('/api/admin/offres-externes?periode=30')->assertOk()
            ->assertJsonPath('clics', 1)->assertJsonPath('comptes_crees', 1)->assertJsonPath('candidatures_declarees', 1)
            ->assertJsonPath('offres.0.titre', 'Bourse de master')->assertJsonPath('offres.0.organisme', 'Fondation Avenir');
        $this->assertStringNotContainsString('awa@exemple.com', $r->getContent());
        $this->getJson('/api/admin/offres-externes?periode=7')->assertStatus(422);
    }
}
