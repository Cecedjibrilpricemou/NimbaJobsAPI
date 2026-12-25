<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Offre;
use App\Models\User;
use App\Services\Premium;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 6.1 — recrutement en équipe : notes internes, modèles de messages,
 * CV anonyme et email à la personne candidate quand sa candidature avance.
 */
class RecrutementEquipeTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $etudiant;
    private Entreprise $entreprise;
    private Offre $offre;
    private string $mdp;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->mdp = Str::random(16);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => $this->mdp, 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => 'Fatou Camara', 'statut' => 'valider',
        ]);
        $this->etudiant = User::create(['email' => 'candidat@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->etudiant->profile()->create(['prenom' => 'Mamadou', 'nom' => 'Bah', 'telephone' => '620000000', 'competences' => ['Excel']]);
        $this->offre = $this->offre();
    }

    private function offre(array $champs = []): Offre
    {
        return Offre::create([
            'titre' => 'Comptable', 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi', 'remuneration' => 'a_negocier',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(),
            'entreprise_id' => $this->entreprise->id, ...$champs,
        ]);
    }

    private function candidature(?Offre $offre = null, array $champs = []): Candidature
    {
        return Candidature::create([
            'user_id' => $this->etudiant->id, 'offre_id' => ($offre ?? $this->offre)->id, 'status' => Candidature::STATUS_VUE,
            'lettre_motivation' => 'Je suis Mamadou Bah, très motivé.', 'cv' => 'cvs/test.pdf', ...$champs,
        ]);
    }

    private function membre(string $email, string $role): User
    {
        $this->actingAs($this->patron, 'api')->postJson('/api/entreprise/me/membres', ['email' => $email, 'prenom' => 'Awa', 'nom' => 'Diallo', 'role' => $role])
            ->assertCreated();
        $jeton = null;
        Mail::assertQueued(EmailSimple::class, function (EmailSimple $m) use ($email, &$jeton) {
            if ($m->hasTo($email) && $m->lien && str_contains($m->lien, '/invitation/')) {
                $jeton = basename($m->lien);
                return true;
            }
            return false;
        });
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/public/invitations/{$jeton}", ['password' => $this->mdp, 'password_confirmation' => $this->mdp, 'cgu' => true])->assertOk();
        $this->app['auth']->forgetGuards();
        return User::where('email', $email)->firstOrFail();
    }

    /* ---------------- Notes internes ---------------- */

    public function test_notes_internes_de_l_equipe(): void
    {
        $c = $this->candidature();
        $lecteur = $this->membre('lecteur@exemple.com', 'lecteur');

        $this->actingAs($this->patron, 'api')->postJson("/api/candidature/{$c->id}/notes", ['texte' => '  Bon profil, à rappeler.  '])
            ->assertCreated()->assertJsonPath('note.texte', 'Bon profil, à rappeler.')
            ->assertJsonPath('note.auteur', 'Fatou Camara')->assertJsonPath('note.modifiable', true);
        $this->app['auth']->forgetGuards();
        // Un membre qui voit les candidatures lit et ajoute des notes, sans modifier celles des autres
        $r = $this->actingAs($lecteur, 'api')->getJson("/api/candidature/{$c->id}/notes")->assertOk()
            ->assertJsonCount(1, 'notes')->assertJsonPath('notes.0.modifiable', false);
        $idPatron = $r->json('notes.0.id');
        $this->putJson("/api/notes-candidature/{$idPatron}", ['texte' => 'Changé'])->assertForbidden();
        $this->postJson("/api/candidature/{$c->id}/notes", ['texte' => 'Entretien à prévoir'])->assertCreated()
            ->assertJsonPath('note.auteur', 'Awa Diallo');
        $this->postJson("/api/candidature/{$c->id}/notes", ['texte' => '   '])->assertStatus(422);

        // Compteur dans la liste des candidatures de l'offre
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->patron, 'api')->getJson("/api/offrescandidature/{$this->offre->id}")->assertOk()
            ->assertJsonPath('candidatures.0.notes_count', 2);

        // Historique : action notée, sans le texte de la note
        $ligne = HistoriqueActivite::where('entreprise_id', $this->entreprise->id)->where('action', 'note_ajoutee')->first();
        $this->assertSame('Mamadou Bah — Comptable', $ligne->objet);
        $this->assertNull($ligne->details);
    }

    public function test_une_note_se_modifie_15_minutes_par_son_auteur(): void
    {
        $c = $this->candidature();
        $id = $this->actingAs($this->patron, 'api')->postJson("/api/candidature/{$c->id}/notes", ['texte' => 'Première idée'])->json('note.id');
        $this->travel(1)->minutes();
        $this->putJson("/api/notes-candidature/{$id}", ['texte' => 'Idée corrigée'])->assertOk()
            ->assertJsonPath('note.texte', 'Idée corrigée')->assertJsonPath('note.modifiee', true);

        $this->travel(15)->minutes();
        $this->putJson("/api/notes-candidature/{$id}", ['texte' => 'Trop tard'])->assertStatus(422);
        $this->deleteJson("/api/notes-candidature/{$id}")->assertStatus(422);
        $this->getJson("/api/candidature/{$c->id}/notes")->assertJsonPath('notes.0.texte', 'Idée corrigée')
            ->assertJsonPath('notes.0.modifiable', false);
    }

    public function test_notes_jamais_visibles_hors_de_l_entreprise(): void
    {
        $c = $this->candidature();
        $this->actingAs($this->patron, 'api')->postJson("/api/candidature/{$c->id}/notes", ['texte' => 'Note privée'])->assertCreated();
        $this->app['auth']->forgetGuards();

        // La personne candidate : ni la route, ni les notes dans ses candidatures
        $this->actingAs($this->etudiant, 'api')->getJson("/api/candidature/{$c->id}/notes")->assertForbidden();
        $this->assertStringNotContainsString('Note privée', $this->getJson('/api/candidature')->getContent());
        $this->app['auth']->forgetGuards();

        // Une autre entreprise
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise']);
        Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'BTP', 'contact' => 'X', 'statut' => 'valider']);
        $this->actingAs($autre, 'api')->getJson("/api/candidature/{$c->id}/notes")->assertNotFound();
    }

    /* ---------------- Modèles de messages ---------------- */

    public function test_modeles_de_messages_et_limite_gratuite(): void
    {
        $this->actingAs($this->patron, 'api');
        $this->postJson('/api/entreprise/me/modeles-messages', ['nom' => 'Refus poli', 'statut' => 'refusee',
            'texte' => 'Bonjour {prenom}, merci pour « {offre} ». {entreprise}'])->assertCreated();
        $this->postJson('/api/entreprise/me/modeles-messages', ['nom' => 'Refus poli', 'statut' => 'refusee', 'texte' => 'Autre'])
            ->assertStatus(422)->assertJsonValidationErrors('nom');
        $this->postJson('/api/entreprise/me/modeles-messages', ['nom' => 'Mauvais', 'statut' => 'refusee', 'texte' => 'Bonjour {nom}'])
            ->assertStatus(422)->assertJsonPath('message', 'Variable inconnue : {nom}. Variables possibles : {prenom}, {offre}, {entreprise}.');
        $this->postJson('/api/entreprise/me/modeles-messages', ['nom' => 'Entretien', 'statut' => 'entretien', 'texte' => 'Venez'])->assertCreated();
        $this->postJson('/api/entreprise/me/modeles-messages', ['nom' => 'Accord', 'statut' => 'acceptee', 'texte' => 'Bienvenue'])->assertCreated();
        $this->postJson('/api/entreprise/me/modeles-messages', ['nom' => 'Quatrième', 'statut' => 'acceptee', 'texte' => 'Non'])
            ->assertStatus(422)->assertJsonPath('code', 'limite_modeles');
        $this->getJson('/api/entreprise/me/modeles-messages')->assertOk()->assertJsonCount(3, 'modeles')->assertJsonPath('limite', 3)
            ->assertJsonPath('entreprise', 'Atelier test');

        // Avec un pass : jusqu'à 20
        $admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin']);
        Premium::offrirPass($this->entreprise, 'pro', 6, $admin, 'Tests');
        $this->postJson('/api/entreprise/me/modeles-messages', ['nom' => 'Quatrième', 'statut' => 'acceptee', 'texte' => 'Oui'])->assertCreated();
        $id = $this->getJson('/api/entreprise/me/modeles-messages')->assertJsonPath('limite', 20)->json('modeles.0.id');
        $this->putJson("/api/entreprise/me/modeles-messages/{$id}", ['nom' => 'Renommé', 'statut' => 'acceptee', 'texte' => 'Oui'])->assertOk();
        $this->deleteJson("/api/entreprise/me/modeles-messages/{$id}")->assertOk();
        $this->assertSame(1, HistoriqueActivite::where('entreprise_id', $this->entreprise->id)->where('action', 'modele_supprime')->count());
    }

    public function test_un_lecteur_ne_gere_pas_les_modeles(): void
    {
        $lecteur = $this->membre('lecteur@exemple.com', 'lecteur');
        $this->actingAs($lecteur, 'api')->getJson('/api/entreprise/me/modeles-messages')->assertForbidden();
    }

    /* ---------------- CV anonyme ---------------- */

    public function test_cv_anonyme_jusqu_a_l_entretien(): void
    {
        $offre = $this->offre(['titre' => 'Caissier', 'cv_anonyme' => true]);
        Storage::disk('local')->put('cvs/test.pdf', '%PDF-1.4 test');
        $c = $this->candidature($offre);

        $r = $this->actingAs($this->patron, 'api')->getJson("/api/offrescandidature/{$offre->id}")->assertOk()
            ->assertJsonPath('cv_anonyme', true)
            ->assertJsonPath('candidatures.0.anonyme', true)
            ->assertJsonPath('candidatures.0.libelle_anonyme', "Candidature n°{$c->id}")
            ->assertJsonPath('candidatures.0.user.profile.competences', ['Excel']);
        $contenu = $r->getContent();
        foreach (['Mamadou', 'Bah', 'candidat@exemple.com', '620000000', 'très motivé'] as $cache) {
            $this->assertStringNotContainsString($cache, $contenu, "« {$cache} » ne doit pas être visible");
        }
        $this->assertStringNotContainsString('Mamadou', $this->getJson('/api/candidature')->getContent());
        $this->assertStringNotContainsString('Mamadou', $this->getJson("/api/show-candidature/{$c->id}")->getContent());
        $this->getJson("/api/candidature/{$c->id}/cv")->assertForbidden();
        $this->getJson("/api/candidature/{$c->id}/lettre")->assertForbidden();

        // L'option ne se retire plus une fois des candidatures reçues
        $this->getJson("/api/offre/{$offre->id}")->assertOk()->assertJsonPath('cv_anonyme', true)->assertJsonPath('candidatures_count', 1);
        $this->putJson("/api/offre/{$offre->id}", [
            'titre' => 'Caissier', 'description' => 'Tenue de la caisse', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi', 'remuneration' => 'a_negocier',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(), 'cv_anonyme' => false,
        ])->assertStatus(422)->assertJsonValidationErrors('cv_anonyme');

        // Entretien programmé : l'historique garde le libellé anonyme, puis l'identité devient visible
        $this->putJson("/api/candidature/{$c->id}/statut", ['status' => 'entretien',
            'date_entretien' => now()->addDays(2)->toDateTimeString(), 'lieu_entretien' => 'Kaloum'])->assertOk();
        $ligne = HistoriqueActivite::where('entreprise_id', $this->entreprise->id)->where('action', 'entretien_programme')->first();
        $this->assertSame("Candidature n°{$c->id} — Caissier", $ligne->objet);
        $this->getJson("/api/offrescandidature/{$offre->id}")->assertJsonPath('candidatures.0.user.profile.prenom', 'Mamadou')
            ->assertJsonMissingPath('candidatures.0.anonyme');
        $this->getJson("/api/candidature/{$c->id}/cv")->assertOk();
    }

    public function test_option_cv_anonyme_a_la_publication(): void
    {
        $id = $this->actingAs($this->patron, 'api')->postJson('/api/offre', [
            'titre' => 'Vendeur', 'description' => 'Vente en boutique', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi',
            'remuneration' => 'a_negocier', 'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addMonths(3)->toDateString(),
            'cv_anonyme' => true,
        ])->assertSuccessful()->json('offre.id') ?? Offre::where('titre', 'Vendeur')->value('id');
        $this->assertTrue(Offre::find($id)->cv_anonyme);
    }

    /* ---------------- Email à la personne candidate ---------------- */

    public function test_email_au_candidat_pour_l_entretien_et_le_refus(): void
    {
        $c = $this->candidature();
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'entretien',
            'date_entretien' => now()->addDays(2)->setTime(10, 0)->toDateTimeString(), 'lieu_entretien' => 'Kaloum, 2e étage',
            'message' => 'Venez avec vos diplômes.'])->assertOk();
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('candidat@exemple.com')
            && $m->objet === 'Entretien programmé : « Comptable »' && $m->salutation === 'Bonjour Mamadou'
            && in_array('Lieu : Kaloum, 2e étage', $m->lignes, true)
            && $m->encadre === 'Message de Atelier test : Venez avec vos diplômes.');

        $this->putJson("/api/candidature/{$c->id}/statut", ['status' => 'refusee', 'message' => 'Merci Mamadou, nous avons retenu un autre profil.'])->assertOk();
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('candidat@exemple.com')
            && $m->objet === 'Réponse à votre candidature « Comptable »'
            && str_contains((string) $m->encadre, 'retenu un autre profil'));
    }

    public function test_pas_d_email_en_double_quand_un_dossier_s_ouvre(): void
    {
        $c = $this->candidature(null, ['status' => Candidature::STATUS_ENTRETIEN, 'date_entretien' => now()->subHour(), 'lieu_entretien' => 'Kaloum']);
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'acceptee'])->assertOk();
        Mail::assertNotQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('candidat@exemple.com'));
    }
}
