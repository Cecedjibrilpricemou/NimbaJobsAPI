<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\CvthequeTelechargement;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Profile;
use App\Models\User;
use App\Services\Cvtheque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** CVthèque : téléchargement des CV autorisé par le candidat, un par un ou en ZIP pour une recherche. */
class CvthequeTelechargementTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => 'Fatou Camara', 'statut' => 'valider',
        ]);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function pass(string $formule = 'pro'): void
    {
        Abonnement::create(['entreprise_id' => $this->entreprise->id, 'formule' => $formule, 'debut_le' => now()->subDay(), 'fin_le' => now()->addMonths(6),
            'statut' => Abonnement::ACTIF, 'origine' => 'offert']);
    }

    /** Candidat visible dans la CVthèque, avec un CV enregistré ; $autorise = téléchargement accepté */
    private function candidat(string $email, string $metier, bool $autorise = true, array $profil = []): User
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        $chemin = 'cvs-profils/' . Str::random(20) . '.pdf';
        Storage::disk('local')->put($chemin, "%PDF-1.4 cv de {$email}");
        Profile::create(['user_id' => $u->id, 'prenom' => 'Awa', 'nom' => 'Diallo', 'type_profil' => 'diplome', 'ville' => 'Conakry',
            'metier' => $metier, 'competences' => ['Angular'], 'cv' => $chemin, 'cvtheque' => true, 'cvtheque_depuis' => now(),
            'cvtheque_cv' => $autorise, ...$profil]);
        return $u;
    }

    public function test_le_candidat_autorise_le_telechargement_avec_un_cv(): void
    {
        $u = User::create(['email' => 'sans-cv@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $u->id, 'prenom' => 'Ibrahima', 'nom' => 'Sow', 'metier' => 'Comptable']);

        $this->comme($u)->getJson('/api/cvtheque')->assertOk()->assertJsonPath('cv_telechargeable', false)->assertJsonPath('a_un_cv', false);
        $this->comme($u)->putJson('/api/cvtheque', ['cv' => true])->assertStatus(422)->assertJsonPath('cv_requis', true);
        $this->comme($u)->putJson('/api/cvtheque', [])->assertStatus(422);

        Profile::where('user_id', $u->id)->update(['cv' => 'cvs-profils/x.pdf']);
        $this->comme($u)->putJson('/api/cvtheque', ['cv' => true])->assertOk()->assertJsonPath('cv_telechargeable', true)
            ->assertJsonPath('visible', false);
        // Le réglage « visible » ne touche pas à l'accord pour le CV
        $this->comme($u)->putJson('/api/cvtheque', ['visible' => true])->assertOk()->assertJsonPath('cv_telechargeable', true);
        $this->comme($u)->putJson('/api/cvtheque', ['cv' => false])->assertOk()->assertJsonPath('cv_telechargeable', false)
            ->assertJsonPath('visible', true);
    }

    public function test_telechargement_un_par_un_seulement_si_autorise(): void
    {
        $oui = $this->candidat('oui@exemple.com', 'Développeur frontend');
        $non = $this->candidat('non@exemple.com', 'Développeur frontend', false);

        // Sans pass
        $this->comme($this->patron)->get("/api/entreprise/me/cvtheque/{$oui->id}/cv")->assertForbidden()->assertJsonPath('code', 'pass_requis');

        $this->pass();
        $r = $this->comme($this->patron)->getJson('/api/entreprise/me/cvtheque')->assertOk();
        $fiches = collect($r->json('profils'))->keyBy('id');
        $this->assertTrue($fiches[$oui->id]['cv_telechargeable']);
        $this->assertFalse($fiches[$non->id]['cv_telechargeable']);
        $this->assertArrayNotHasKey('cv', $fiches[$oui->id]);

        $reponse = $this->comme($this->patron)->get("/api/entreprise/me/cvtheque/{$oui->id}/cv")->assertOk();
        $this->assertStringContainsString("filename*=utf-8''D%C3%A9veloppeur%20frontend%20-%20Awa%20D.pdf", $reponse->headers->get('content-disposition'));
        $this->comme($this->patron)->get("/api/entreprise/me/cvtheque/{$non->id}/cv")->assertNotFound();

        $this->assertSame(1, CvthequeTelechargement::where('entreprise_id', $this->entreprise->id)->count());
        $this->assertTrue(HistoriqueActivite::where('action', 'cvtheque_telechargement')->where('objet', 'Awa D.')->exists());

        // Le candidat voit qui a téléchargé son CV
        $this->comme($oui)->getJson('/api/cvtheque')->assertJsonPath('telechargements.0.entreprise.nom', 'Atelier test');

        // Profil retiré de la CVthèque : plus téléchargeable, tout de suite
        $this->comme($oui)->putJson('/api/cvtheque', ['visible' => false])->assertOk();
        $this->comme($this->patron)->get("/api/entreprise/me/cvtheque/{$oui->id}/cv")->assertNotFound();
    }

    public function test_zip_limite_a_la_recherche_et_aux_fiches_cochees(): void
    {
        $this->pass('entreprise');
        $a = $this->candidat('a@exemple.com', 'Développeur frontend');
        $b = $this->candidat('b@exemple.com', 'Développeur frontend', true, ['prenom' => 'Binta', 'ville' => 'Kindia']);
        $c = $this->candidat('c@exemple.com', 'Développeur frontend', true, ['prenom' => 'Cheick']);
        $this->candidat('d@exemple.com', 'Développeur frontend', false);
        $this->candidat('e@exemple.com', 'Comptable', true, ['competences' => ['Sage']]);

        // Sans mot-clé : refusé (jamais toute la base)
        $this->comme($this->patron)->postJson('/api/entreprise/me/cvtheque/cv-zip', [])->assertStatus(422)->assertJsonValidationErrors('q');

        $this->comme($this->patron)->getJson('/api/entreprise/me/cvtheque?q=frontend')->assertJsonPath('total', 4)->assertJsonPath('cv_disponibles', 3);
        $this->comme($this->patron)->getJson('/api/entreprise/me/cvtheque')->assertJsonPath('cv_disponibles', null);

        $reponse = $this->comme($this->patron)->post('/api/entreprise/me/cvtheque/cv-zip', ['q' => 'frontend', 'exclus' => [$c->id]])->assertOk();
        $this->assertSame('2', $reponse->headers->get('X-Nombre-Cv'));
        $this->assertStringContainsString('CV - frontend.zip', $reponse->headers->get('content-disposition'));
        $noms = $this->nomsDansLeZip($reponse);
        sort($noms);
        $this->assertSame(['Développeur frontend - Awa D.pdf', 'Développeur frontend - Binta D.pdf'], $noms);

        // Les filtres de la recherche s'appliquent aussi
        $reponse = $this->comme($this->patron)->post('/api/entreprise/me/cvtheque/cv-zip', ['q' => 'frontend', 'ville' => 'Kindia'])->assertOk();
        $this->assertSame(['Développeur frontend - Binta D.pdf'], $this->nomsDansLeZip($reponse));

        $this->comme($this->patron)->postJson('/api/entreprise/me/cvtheque/cv-zip', ['q' => 'electricien'])->assertNotFound();
        $this->assertSame(3, CvthequeTelechargement::where('entreprise_id', $this->entreprise->id)->count());
        $this->assertSame([$a->id, $b->id, $b->id], CvthequeTelechargement::orderBy('id')->pluck('user_id')->sort()->values()->all());
    }

    public function test_plafond_par_jour(): void
    {
        $this->pass();
        $a = $this->candidat('a@exemple.com', 'Développeur frontend');
        $this->candidat('b@exemple.com', 'Développeur frontend');
        for ($i = 0; $i < Cvtheque::TELECHARGEMENTS_PAR_JOUR - 1; $i++) {
            $ligne = new CvthequeTelechargement(['user_id' => $a->id]);
            $ligne->entreprise_id = $this->entreprise->id;
            $ligne->save();
        }
        // Il reste un seul téléchargement : le ZIP n'en contient qu'un
        $reponse = $this->comme($this->patron)->post('/api/entreprise/me/cvtheque/cv-zip', ['q' => 'frontend'])->assertOk();
        $this->assertSame('1', $reponse->headers->get('X-Nombre-Cv'));
        $this->comme($this->patron)->postJson('/api/entreprise/me/cvtheque/cv-zip', ['q' => 'frontend'])->assertStatus(422)
            ->assertJsonPath('code', 'plafond_atteint');
        $this->comme($this->patron)->getJson("/api/entreprise/me/cvtheque/{$a->id}/cv")->assertStatus(422);

        // Le lendemain, le compteur repart
        $this->travel(1)->days();
        $this->comme($this->patron)->get("/api/entreprise/me/cvtheque/{$a->id}/cv")->assertOk();
    }

    public function test_nom_de_fichier_sans_caracteres_dangereux(): void
    {
        $p = new Profile(['metier' => '../Dév/<script> "front"', 'prenom' => 'Awa', 'nom' => 'Diallo']);
        $this->assertSame('Dév script front - Awa D', Cvtheque::nomFichier($p));
        $this->assertSame('Profil', Cvtheque::nettoyerNom('///', 'Profil'));
    }

    private function nomsDansLeZip($reponse): array
    {
        $chemin = $reponse->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($chemin) === true);
        $noms = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $noms[] = $zip->getNameIndex($i);
            $this->assertStringStartsWith('%PDF', $zip->getFromIndex($i));
        }
        $zip->close();
        return $noms;
    }
}
