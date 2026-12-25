<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Abonnement;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Membre;
use App\Models\Offre;
use App\Models\OffreVue;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 11.1 — vues et statistiques des offres, CVthèque (accord du candidat, pass, quota). */
class CvthequeStatistiquesTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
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

    private function offre(): Offre
    {
        $id = $this->comme($this->patron)->postJson('/api/offre', [
            'titre' => 'Stage ' . uniqid(), 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage',
            'remuneration' => 'a_negocier', 'date_debut' => now()->addDays(20)->toDateString(),
            'date_fin' => now()->addMonths(3)->toDateString(), 'utiliser_credit' => true,
        ])->assertCreated()->json('offre.id');
        return Offre::find($id);
    }

    private function candidat(string $email, array $profil = []): User
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $u->id, 'prenom' => 'Awa', 'nom' => 'Diallo', 'type_profil' => 'diplome', 'ville' => 'Conakry',
            'telephone' => '+224 620 11 22 33', 'sexe' => 'F', 'metier' => 'Comptable', 'competences' => ['Sage', 'Excel'], ...$profil]);
        return $u;
    }

    public function test_vues_comptees_une_fois_par_jour_et_statistiques(): void
    {
        $offre = $this->offre();
        $navigateur = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/131'];
        $this->withHeaders($navigateur)->postJson("/api/public/offres/{$offre->id}/vue")->assertNoContent();
        $this->withHeaders($navigateur)->postJson("/api/public/offres/{$offre->id}/vue")->assertNoContent();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone) Safari/604'])->postJson("/api/public/offres/{$offre->id}/vue")->assertNoContent();
        $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->postJson("/api/public/offres/{$offre->id}/vue")->assertNoContent();
        $this->assertSame(2, (int) OffreVue::where('offre_id', $offre->id)->sum('vues'));
        $this->postJson('/api/public/offres/999999/vue')->assertNotFound();

        $c = $this->candidat('c1@exemple.com');
        Candidature::create(['user_id' => $c->id, 'offre_id' => $offre->id, 'status' => 'en_attente', 'lettre_motivation' => 'Motivée.', 'cv' => 'cv.pdf']);

        // Gratuit : totaux seulement
        $this->comme($this->patron)->getJson("/api/entreprise/me/offres/{$offre->id}/statistiques")->assertOk()
            ->assertJsonPath('vues', 2)->assertJsonPath('candidatures', 1)->assertJsonPath('taux', null)
            ->assertJsonPath('detail', false)->assertJsonPath('jours', null);
        $this->comme($this->patron)->getJson('/api/entreprise/me/offres')->assertJsonPath('0.vues_total', 2);

        // Pass : 30 jours
        $this->pass();
        OffreVue::where('offre_id', $offre->id)->update(['vues' => 40]);
        $r = $this->comme($this->patron)->getJson("/api/entreprise/me/offres/{$offre->id}/statistiques")->assertOk()
            ->assertJsonPath('detail', true)->assertJsonPath('taux', 2.5)->assertJsonCount(30, 'jours');
        $this->assertSame(['jour' => today()->toDateString(), 'vues' => 40, 'candidatures' => 1], $r->json('jours.29'));

        // Une autre entreprise ne voit rien
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'Informatique', 'contact' => 'X', 'statut' => 'valider']);
        $this->comme($autre)->getJson("/api/entreprise/me/offres/{$offre->id}/statistiques")->assertNotFound();
    }

    public function test_cvtheque_accord_du_candidat_et_fiche_sans_contact(): void
    {
        $awa = $this->candidat('awa@exemple.com');
        $this->candidat('moussa@exemple.com', ['prenom' => 'Moussa', 'metier' => 'Électricien', 'competences' => ['Câblage']]);

        $this->comme($awa)->getJson('/api/cvtheque')->assertOk()->assertJsonPath('visible', false)->assertJsonPath('apercu.nom', 'Awa D.');
        $this->comme($awa)->putJson('/api/cvtheque', ['visible' => true])->assertOk()->assertJsonPath('visible', true);

        // Gratuit : nombre de profils seulement
        $this->comme($this->patron)->getJson('/api/entreprise/me/cvtheque')->assertOk()
            ->assertJsonPath('pass_requis', true)->assertJsonPath('total', 1)->assertJsonCount(0, 'profils');
        $this->comme($this->patron)->postJson("/api/entreprise/me/cvtheque/{$awa->id}/contacter", ['message' => str_repeat('Bonjour ', 5)])
            ->assertForbidden()->assertJsonPath('code', 'pass_requis');

        $this->pass();
        $r = $this->comme($this->patron)->getJson('/api/entreprise/me/cvtheque?q=sage')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('profils.0.nom', 'Awa D.')->assertJsonPath('profils.0.metier', 'Comptable')
            ->assertJsonPath('quota', 30);
        $fiche = $r->json('profils.0');
        foreach (['email', 'telephone', 'sexe', 'date_naissance', 'quartier', 'cv'] as $cache) {
            $this->assertArrayNotHasKey($cache, $fiche);
        }
        $this->assertStringNotContainsString('620 11 22 33', $r->getContent());
        $this->comme($this->patron)->getJson('/api/entreprise/me/cvtheque?q=electricien')->assertJsonPath('total', 0);

        // Retrait : plus visible
        $this->comme($awa)->putJson('/api/cvtheque', ['visible' => false])->assertOk();
        $this->comme($this->patron)->getJson('/api/entreprise/me/cvtheque')->assertJsonPath('total', 0);
        $this->comme($this->patron)->postJson("/api/entreprise/me/cvtheque/{$awa->id}/contacter", ['message' => str_repeat('Bonjour ', 5)])->assertNotFound();
    }

    public function test_contacter_email_historique_et_limites(): void
    {
        $this->pass();
        $awa = $this->candidat('awa@exemple.com', ['cvtheque' => true, 'cvtheque_depuis' => now()]);
        $offre = $this->offre();
        $message = 'Bonjour, votre profil correspond à notre poste de comptable.';

        $this->comme($this->patron)->postJson("/api/entreprise/me/cvtheque/{$awa->id}/contacter", ['message' => 'Court'])->assertStatus(422);
        $this->comme($this->patron)->postJson("/api/entreprise/me/cvtheque/{$awa->id}/contacter", ['message' => $message, 'offre_id' => $offre->id])
            ->assertCreated()->assertJsonPath('contacts_utilises', 1);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com')
            && str_contains(implode(' ', $m->lignes), 'rh@exemple.com') && str_contains(implode(' ', $m->lignes), $offre->titre));
        $this->assertTrue(HistoriqueActivite::where('action', 'cvtheque_contact')->where('objet', 'Awa D.')->exists());

        // Pas deux fois en 30 jours
        $this->comme($this->patron)->postJson("/api/entreprise/me/cvtheque/{$awa->id}/contacter", ['message' => $message])
            ->assertStatus(422)->assertJsonPath('code', 'deja_contacte');
        $this->comme($this->patron)->getJson('/api/entreprise/me/cvtheque')->assertJsonPath('profils.0.deja_contacte_le', fn ($v) => $v !== null);

        // Le candidat voit qui l'a contacté
        $this->comme($awa)->getJson('/api/cvtheque')->assertJsonPath('contacts.0.entreprise.nom', 'Atelier test')
            ->assertJsonPath('contacts.0.offre.id', $offre->id);

        // Quota atteint
        for ($i = 0; $i < 29; $i++) {
            $c = $this->candidat("c{$i}@exemple.com", ['cvtheque' => true]);
            \App\Models\CvthequeContact::forceCreate(['entreprise_id' => $this->entreprise->id, 'user_id' => $c->id, 'message' => 'x']);
        }
        $dernier = $this->candidat('dernier@exemple.com', ['cvtheque' => true]);
        $this->comme($this->patron)->postJson("/api/entreprise/me/cvtheque/{$dernier->id}/contacter", ['message' => $message])
            ->assertStatus(422)->assertJsonPath('code', 'quota_atteint');

        // Lecteur : chercher oui, contacter non
        $lecteur = User::create(['email' => 'lecteur@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Membre::create(['entreprise_id' => $this->entreprise->id, 'user_id' => $lecteur->id, 'email' => 'lecteur@exemple.com', 'prenom' => 'Ib', 'nom' => 'Bah',
            'role' => 'lecteur', 'statut' => Membre::ACTIF, 'accepte_le' => now()]);
        $this->comme($lecteur)->getJson('/api/entreprise/me/cvtheque')->assertOk();
        $this->comme($lecteur)->postJson("/api/entreprise/me/cvtheque/{$dernier->id}/contacter", ['message' => $message])->assertForbidden();
    }
}
