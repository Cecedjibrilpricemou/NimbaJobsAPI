<?php

namespace Tests\Feature;

use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\Etablissement;
use App\Models\Offre;
use App\Models\Profile;
use App\Models\Stage;
use App\Models\User;
use App\Support\ParametresSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 12 — rapport d'impact public et espace Établissements (chiffres seulement, seuils). */
class ImpactEtablissementsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin', 'email_verified_at' => now()]);
        $rh = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create(['user_id' => $rh->id, 'nom_entreprise' => 'Atelier', 'secteur_activite' => 'Informatique',
            'contact' => 'Fatou', 'statut' => 'valider']);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function candidat(string $email, array $profil = []): User
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $u->id, 'prenom' => 'Awa', 'nom' => 'Diallo', 'type_profil' => 'etudiant', 'ville' => 'Conakry',
            'filiere' => 'Informatique', 'sexe' => 'Féminin', ...$profil]);
        return $u;
    }

    private function placer(User $u, string $pays = 'Guinée'): void
    {
        $offre = Offre::create(['titre' => 'Stage', 'description' => 'Développement', 'duree' => '6 mois', 'pays' => $pays,
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage', 'remuneration' => 'a_negocier',
            'date_debut' => now()->subMonth()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(), 'entreprise_id' => $this->entreprise->id]);
        $c = Candidature::create(['user_id' => $u->id, 'offre_id' => $offre->id, 'status' => Candidature::STATUS_ACCEPTEE,
            'lettre_motivation' => 'Motivation sincère.', 'cv' => 'cvs/test.pdf', 'date_entretien' => now()->subDays(3)]);
        Stage::create(['candidature_id' => $c->id, 'offre_id' => $offre->id, 'entreprise_id' => $offre->entreprise_id,
            'etudiant_id' => $u->id, 'statut' => Stage::EN_COURS, 'nature' => 'stage', 'date_debut' => now()->toDateString()]);
    }

    public function test_rapport_public_publie_par_l_admin_avec_groupes_regroupes(): void
    {
        $this->getJson('/api/public/impact')->assertNotFound();
        $this->assertFalse(ParametresSite::tous()['impact_public']);

        foreach (range(1, 6) as $i) {
            $this->placer($this->candidat("g{$i}@exemple.com"));
        }
        $this->placer($this->candidat('s1@exemple.com'), 'Sénégal');

        $this->comme($this->admin)->putJson('/api/parametres', ['impact_public' => true])->assertOk();
        $this->assertTrue(ParametresSite::tous()['impact_public']);
        $this->app['auth']->forgetGuards();
        $r = $this->getJson('/api/public/impact')->assertOk()
            ->assertJsonPath('chiffres.personnes_placees', 7)
            ->assertJsonPath('chiffres.candidats_inscrits', 7)
            ->assertJsonPath('chiffres.femmes_placees_pct', null) // moins de 20 personnes placées
            ->assertJsonPath('par_pays.0', ['libelle' => 'Guinée', 'total' => 6])
            ->assertJsonPath('par_pays.1', ['libelle' => 'Autres pays', 'total' => 1]);
        $this->assertCount(12, $r->json('evolution'));
        $this->assertStringNotContainsString('Diallo', $r->getContent());
        $this->assertStringNotContainsString('Sénégal', $r->getContent());

        $this->comme($this->admin)->putJson('/api/parametres', ['impact_public' => false])->assertOk();
        Cache::flush();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/impact')->assertNotFound();
    }

    public function test_etablissement_code_espace_et_seuil(): void
    {
        $r = $this->comme($this->admin)->postJson('/api/admin/etablissements', ['nom' => 'Université de Conakry', 'type' => 'universite', 'ville' => 'Conakry'])
            ->assertCreated();
        $code = $r->json('etablissement.code');
        $jeton = $r->json('etablissement.jeton_espace');
        $id = $r->json('etablissement.id');
        $this->comme($this->candidat('x@exemple.com'))->getJson('/api/admin/etablissements')->assertForbidden();

        $awa = $this->candidat('awa@exemple.com');
        $this->comme($awa)->getJson('/api/etablissement')->assertOk()->assertJsonPath('etablissement', null);
        $this->comme($awa)->putJson('/api/etablissement', ['code' => 'ZZZZZZZZ'])->assertStatus(422);
        $this->comme($awa)->putJson('/api/etablissement', ['code' => strtolower($code)])->assertOk()
            ->assertJsonPath('etablissement.nom', 'Université de Conakry');
        $this->comme($awa)->getJson('/api/etablissement')->assertJsonPath('etablissement.nom', 'Université de Conakry');

        // Moins de 3 étudiants : aucun résultat
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/etablissements/{$jeton}")->assertOk()->assertJsonPath('etudiants', 1)->assertJsonPath('resultats', null);
        $this->getJson('/api/public/etablissements/' . str_repeat('b', 40))->assertNotFound();

        foreach (['b', 'c', 'd'] as $n) {
            $u = $this->candidat("{$n}@exemple.com", $n === 'd' ? ['filiere' => 'Droit'] : []);
            $this->comme($u)->putJson('/api/etablissement', ['code' => $code])->assertOk();
            if ($n === 'b') $this->placer($u);
        }
        $this->app['auth']->forgetGuards();
        $espace = $this->getJson("/api/public/etablissements/{$jeton}")->assertOk()
            ->assertJsonPath('etudiants', 4)
            ->assertJsonPath('resultats.personnes_placees', 1)
            ->assertJsonPath('resultats.candidatures', 1)
            ->assertJsonPath('resultats.entretiens', 1)
            ->assertJsonPath('filieres.0', ['libelle' => 'Informatique', 'total' => 3])
            ->assertJsonPath('filieres.1', ['libelle' => 'Autres filières', 'total' => 1]);
        $this->assertStringNotContainsString('Diallo', $espace->getContent());
        $this->assertStringNotContainsString('awa@exemple.com', $espace->getContent());

        // Nouveau lien : l'ancien ne marche plus ; désactivé : le code est refusé
        $nouveau = $this->comme($this->admin)->postJson("/api/admin/etablissements/{$id}/nouveau-lien")->assertOk()->json('etablissement.jeton_espace');
        $this->assertNotSame($jeton, $nouveau);
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/etablissements/{$jeton}")->assertNotFound();
        $this->comme($this->admin)->putJson("/api/admin/etablissements/{$id}", ['actif' => false])->assertOk();
        $this->comme($this->candidat('e@exemple.com'))->putJson('/api/etablissement', ['code' => $code])->assertStatus(422);
        $this->comme($this->admin)->getJson('/api/admin/etablissements')->assertOk()->assertJsonPath('lignes.0.etudiants', 4);

        // Se détacher
        $this->comme($awa)->deleteJson('/api/etablissement')->assertOk();
        $this->assertNull($awa->profile->fresh()->etablissement_id);
    }
}
