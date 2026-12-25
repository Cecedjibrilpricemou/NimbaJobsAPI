<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Offre;
use App\Models\User;
use App\Services\Entretiens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 6.2 — entretien sur place, par téléphone ou en ligne (lien), fichier
 * calendrier, réponse de la personne candidate et rappel de la veille.
 */
class EntretienModesTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $etudiant;
    private Entreprise $entreprise;
    private Offre $offre;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => 'Fatou Camara', 'statut' => 'valider',
        ]);
        $this->etudiant = User::create(['email' => 'candidat@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->etudiant->profile()->create(['prenom' => 'Mamadou', 'nom' => 'Bah']);
        $this->offre = Offre::create([
            'titre' => 'Comptable', 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi', 'remuneration' => 'a_negocier',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(), 'entreprise_id' => $this->entreprise->id,
        ]);
    }

    private function candidature(array $champs = []): Candidature
    {
        return Candidature::create([
            'user_id' => $this->etudiant->id, 'offre_id' => $this->offre->id, 'status' => Candidature::STATUS_VUE,
            'lettre_motivation' => 'Je suis très motivé par ce poste.', 'cv' => 'cvs/test.pdf', ...$champs,
        ]);
    }

    private function programmer(Candidature $c, array $champs)
    {
        return $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", [
            'status' => 'entretien', 'date_entretien' => now()->addDays(3)->setTime(10, 0)->toDateTimeString(), ...$champs,
        ]);
    }

    public function test_les_trois_modes_et_leurs_regles(): void
    {
        $c = $this->candidature();
        // Ancien écran : sans mode, l'entretien est sur place
        $this->programmer($c, ['lieu_entretien' => 'Kaloum'])->assertOk()
            ->assertJsonPath('candidature.mode_entretien', 'sur_place')->assertJsonPath('candidature.duree_entretien', 30);

        $this->programmer($c, ['mode_entretien' => 'telephone', 'lieu_entretien' => 'pas un numéro'])->assertStatus(422)
            ->assertJsonValidationErrors('lieu_entretien');
        $this->programmer($c, ['mode_entretien' => 'telephone', 'lieu_entretien' => '+224 620 00 00 00', 'duree_entretien' => 45])->assertOk()
            ->assertJsonPath('candidature.lieu_entretien', '+224 620 00 00 00')->assertJsonPath('candidature.duree_entretien', 45);

        $this->programmer($c, ['mode_entretien' => 'lien', 'lien_entretien' => 'http://meet.exemple.com/abc'])->assertStatus(422)
            ->assertJsonValidationErrors('lien_entretien');
        $this->programmer($c, ['mode_entretien' => 'lien'])->assertStatus(422)->assertJsonValidationErrors('lien_entretien');
        $this->programmer($c, ['mode_entretien' => 'lien', 'lien_entretien' => 'https://meet.exemple.com/abc', 'lieu_entretien' => 'ignoré'])->assertOk()
            ->assertJsonPath('candidature.lien_entretien', 'https://meet.exemple.com/abc')->assertJsonPath('candidature.lieu_entretien', null);

        $this->programmer($c, ['mode_entretien' => 'sur_place', 'lieu_entretien' => 'Kaloum', 'duree_entretien' => 20])->assertStatus(422);
        $this->programmer($c, ['mode_entretien' => 'visio_magique', 'lieu_entretien' => 'Kaloum'])->assertStatus(422);
    }

    public function test_invitation_avec_fichier_calendrier(): void
    {
        $c = $this->candidature();
        $this->programmer($c, ['mode_entretien' => 'lien', 'lien_entretien' => 'https://meet.exemple.com/abc', 'duree_entretien' => 60])->assertOk();
        Mail::assertQueued(EmailSimple::class, function (EmailSimple $m) {
            return $m->hasTo('candidat@exemple.com') && in_array('En ligne : https://meet.exemple.com/abc', $m->lignes, true)
                && str_contains($m->lignes[1] ?? '', '(60 minutes)')
                && $m->ics !== null && str_contains($m->ics, 'BEGIN:VCALENDAR') && str_contains($m->ics, 'URL:https://meet.exemple.com/abc')
                && count($m->attachments()) === 1;
        });

        // Le fichier se télécharge aussi : la personne candidate et l'entreprise, pas les autres
        $this->app['auth']->forgetGuards();
        $r = $this->actingAs($this->etudiant, 'api')->get("/api/candidature/{$c->id}/entretien.ics")->assertOk();
        $this->assertStringContainsString('text/calendar', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('SUMMARY:Entretien : Comptable (Atelier test)', $r->getContent());
        $this->assertMatchesRegularExpression('/DTSTART:\d{8}T\d{6}Z/', $r->getContent());
        $this->app['auth']->forgetGuards();
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->actingAs($autre, 'api')->get("/api/candidature/{$c->id}/entretien.ics")->assertNotFound();
    }

    public function test_la_personne_candidate_confirme_ou_propose_un_autre_creneau(): void
    {
        $c = $this->candidature();
        $this->programmer($c, ['mode_entretien' => 'sur_place', 'lieu_entretien' => 'Kaloum'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->etudiant, 'api');
        $this->putJson("/api/candidature/{$c->id}/entretien/reponse", ['reponse' => 'autre_creneau'])->assertStatus(422)
            ->assertJsonValidationErrors('message');
        $this->putJson("/api/candidature/{$c->id}/entretien/reponse", ['reponse' => 'confirme'])->assertOk()
            ->assertJsonPath('candidature.entretien_reponse', 'confirme');
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com') && $m->objet === 'Entretien confirmé : Mamadou Bah');
        $ligne = HistoriqueActivite::where('entreprise_id', $this->entreprise->id)->where('action', 'entretien_confirme')->first();
        $this->assertSame('systeme', $ligne->auteur_type);
        $this->assertSame('Mamadou Bah — Comptable', $ligne->objet);

        $this->putJson("/api/candidature/{$c->id}/entretien/reponse", ['reponse' => 'autre_creneau', 'message' => 'Plutôt jeudi après-midi.'])->assertOk();
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com')
            && $m->objet === 'Autre créneau demandé : Mamadou Bah' && $m->encadre === 'Message : Plutôt jeudi après-midi.');

        // L'entreprise déplace l'entretien : la réponse repart de zéro
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'entretien',
            'date_entretien' => now()->addDays(4)->setTime(15, 0)->toDateTimeString(), 'mode_entretien' => 'sur_place', 'lieu_entretien' => 'Kaloum'])
            ->assertOk()->assertJsonPath('candidature.entretien_reponse', null);

        // Une autre personne ne répond pas à la place de la candidate
        $this->app['auth']->forgetGuards();
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->actingAs($autre, 'api')->putJson("/api/candidature/{$c->id}/entretien/reponse", ['reponse' => 'confirme'])->assertNotFound();
    }

    public function test_pas_de_reponse_a_un_entretien_passe(): void
    {
        $c = $this->candidature(['status' => Candidature::STATUS_ENTRETIEN, 'date_entretien' => now()->subHour(), 'lieu_entretien' => 'Kaloum']);
        $this->actingAs($this->etudiant, 'api')->putJson("/api/candidature/{$c->id}/entretien/reponse", ['reponse' => 'confirme'])->assertStatus(422);
    }

    public function test_rappel_la_veille_une_seule_fois(): void
    {
        $demain = $this->candidature(['status' => Candidature::STATUS_ENTRETIEN, 'date_entretien' => now()->addHours(20),
            'mode_entretien' => 'telephone', 'lieu_entretien' => '+224 620 00 00 00']);
        $autre = User::create(['email' => 'b@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $loin = Candidature::create(['user_id' => $autre->id, 'offre_id' => $this->offre->id, 'status' => Candidature::STATUS_ENTRETIEN,
            'date_entretien' => now()->addHours(40), 'lieu_entretien' => 'Kaloum', 'lettre_motivation' => 'Motivation suffisante.', 'cv' => 'cvs/b.pdf']);
        $troisieme = User::create(['email' => 'c@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $deplace = Candidature::create(['user_id' => $troisieme->id, 'offre_id' => $this->offre->id, 'status' => Candidature::STATUS_ENTRETIEN,
            'date_entretien' => now()->addHours(10), 'lieu_entretien' => 'Kaloum', 'entretien_reponse' => Entretiens::AUTRE_CRENEAU,
            'lettre_motivation' => 'Motivation suffisante.', 'cv' => 'cvs/c.pdf']);

        $this->artisan('entretiens:rappeler')->expectsOutput('1 entretien(s) rappelé(s).')->assertSuccessful();
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('candidat@exemple.com')
            && str_starts_with($m->objet, 'Rappel : entretien demain') && in_array('Par téléphone : +224 620 00 00 00', $m->lignes, true) && $m->ics);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('rh@exemple.com') && $m->objet === 'Rappel : entretien avec Mamadou Bah'
            && in_array("La personne candidate n'a pas encore confirmé.", $m->lignes, true));
        $this->assertNotNull($demain->fresh()->entretien_rappel_le);
        $this->assertNull($loin->fresh()->entretien_rappel_le);
        $this->assertNull($deplace->fresh()->entretien_rappel_le);

        $this->artisan('entretiens:rappeler')->expectsOutput('0 entretien(s) rappelé(s).');
    }
}
