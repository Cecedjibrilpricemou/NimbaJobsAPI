<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Offre;
use App\Models\User;
use App\Services\Visio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 6.3 — entretien en visio « Sur NimbaJobs » : salle ouverte de 15 min
 * avant à 1 h après, jetons LiveKit signés, webhook signé, historique sans enregistrement.
 */
class VisioTest extends TestCase
{
    use RefreshDatabase;

    private string $mdp;
    private string $secret;
    private User $patron;
    private User $etudiant;
    private Entreprise $entreprise;
    private Offre $offre;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->mdp = Str::random(16);
        $this->secret = Str::random(40);
        config(['services.livekit' => ['url' => 'wss://visio.exemple.test', 'key' => 'cle-test', 'secret' => $this->secret]]);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => $this->mdp, 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => 'Fatou Camara', 'statut' => 'valider',
        ]);
        $this->etudiant = User::create(['email' => 'candidat@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->etudiant->profile()->create(['prenom' => 'Mamadou', 'nom' => 'Bah', 'telephone' => '+224 620 00 00 00']);
        $this->offre = Offre::create([
            'titre' => 'Comptable', 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi', 'remuneration' => 'a_negocier',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(), 'entreprise_id' => $this->entreprise->id,
        ]);
    }

    private function entretien(array $champs = []): Candidature
    {
        // Une candidature par offre : une nouvelle offre pour chaque entretien supplémentaire
        $offre = Candidature::where('offre_id', $this->offre->id)->exists() ? tap($this->offre->replicate())->save() : $this->offre;
        return Candidature::create([
            'user_id' => $this->etudiant->id, 'offre_id' => $offre->id, 'status' => Candidature::STATUS_ENTRETIEN,
            'lettre_motivation' => 'Je suis très motivé par ce poste.', 'cv' => 'cvs/test.pdf',
            'date_entretien' => now()->addMinutes(10), 'mode_entretien' => 'visio', 'duree_entretien' => 30, ...$champs,
        ]);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** Jeton d'un webhook tel que LiveKit l'envoie */
    private function signature(string $corps, ?string $secret = null): string
    {
        $h = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p = self::b64(json_encode(['iss' => 'cle-test', 'exp' => now()->addMinutes(5)->timestamp, 'sha256' => base64_encode(hash('sha256', $corps, true))]));
        return "{$h}.{$p}." . self::b64(hash_hmac('sha256', "{$h}.{$p}", $secret ?? $this->secret, true));
    }

    private function webhook(array $evenement, ?string $secret = null)
    {
        $corps = json_encode($evenement);
        $this->app['auth']->forgetGuards();
        return $this->call('POST', '/api/livekit/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/webhook+json', 'HTTP_AUTHORIZATION' => $this->signature($corps, $secret),
        ], $corps);
    }

    public function test_programmer_en_visio_sans_lieu_ni_lien(): void
    {
        $c = Candidature::create([
            'user_id' => $this->etudiant->id, 'offre_id' => $this->offre->id, 'status' => Candidature::STATUS_VUE,
            'lettre_motivation' => 'Je suis très motivé par ce poste.', 'cv' => 'cvs/test.pdf',
        ]);
        $donnees = ['status' => 'entretien', 'date_entretien' => now()->addDays(2)->setTime(10, 0)->toDateTimeString(), 'mode_entretien' => 'visio'];
        $this->comme($this->patron)->putJson("/api/candidature/{$c->id}/statut", $donnees)->assertOk()
            ->assertJsonPath('candidature.mode_entretien', 'visio')->assertJsonPath('candidature.lieu_entretien', null);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('candidat@exemple.com')
            && str_contains(implode(' ', $m->lignes), "/visio/{$c->id}") && str_contains((string) $m->ics, "/visio/{$c->id}"));

        // Serveur pas encore configuré : la visio est refusée avec une raison claire
        config(['services.livekit.secret' => null]);
        $this->comme($this->patron)->putJson("/api/candidature/{$c->id}/statut", $donnees)->assertStatus(422)
            ->assertJsonValidationErrors('mode_entretien');
    }

    public function test_salle_ouverte_seulement_aux_bonnes_personnes_et_aux_bonnes_heures(): void
    {
        $c = $this->entretien();
        $r = $this->comme($this->etudiant)->postJson("/api/candidature/{$c->id}/visio/jeton")->assertOk()
            ->assertJsonPath('url', 'wss://visio.exemple.test')->assertJsonPath('salle', "entretien-{$c->id}");
        [$h, $p, $s] = explode('.', $r->json('jeton'));
        $this->assertSame(self::b64(hash_hmac('sha256', "{$h}.{$p}", $this->secret, true)), $s);
        $charge = json_decode(base64_decode(strtr($p, '-_', '+/')), true);
        $this->assertSame(['cle-test', "c-{$this->etudiant->id}", 'Mamadou Bah', "entretien-{$c->id}", true],
            [$charge['iss'], $charge['sub'], $charge['name'], $charge['video']['room'], $charge['video']['canPublishData']]);
        $this->assertSame($c->date_entretien->copy()->addMinutes(90)->timestamp, $charge['exp']);

        // Le recruteur voit le téléphone (pour « Passer au téléphone »), la personne candidate non
        $this->comme($this->patron)->getJson("/api/candidature/{$c->id}/visio")->assertOk()
            ->assertJsonPath('role', 'recruteur')->assertJsonPath('telephone', '+224 620 00 00 00')->assertJsonPath('etat', 'ouverte');
        $this->comme($this->etudiant)->getJson("/api/candidature/{$c->id}/visio")->assertOk()
            ->assertJsonPath('role', 'candidat')->assertJsonPath('telephone', null);
        $jeton = $this->comme($this->patron)->postJson("/api/candidature/{$c->id}/visio/jeton")->assertOk()->json('jeton');
        $this->assertStringContainsString("\"e-{$this->patron->id}\"", base64_decode(strtr(explode('.', $jeton)[1], '-_', '+/')));

        // Ni une autre personne candidate, ni l'admin
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $this->comme($autre)->postJson("/api/candidature/{$c->id}/visio/jeton")->assertNotFound();
        $admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin']);
        $this->comme($admin)->getJson("/api/candidature/{$c->id}/visio")->assertNotFound();

        // Trop tôt, puis terminé
        $tot = $this->entretien(['date_entretien' => now()->addHour()]);
        $this->comme($this->etudiant)->postJson("/api/candidature/{$tot->id}/visio/jeton")->assertStatus(422)->assertJsonPath('etat', 'trop_tot');
        $fini = $this->entretien(['date_entretien' => now()->subMinutes(91)]);
        $this->comme($this->etudiant)->postJson("/api/candidature/{$fini->id}/visio/jeton")->assertStatus(422)->assertJsonPath('etat', 'terminee');

        // Entretien sur place : pas de salle
        $place = $this->entretien(['mode_entretien' => 'sur_place', 'lieu_entretien' => 'Kaloum']);
        $this->comme($this->etudiant)->getJson("/api/candidature/{$place->id}/visio")->assertNotFound();
    }

    public function test_un_membre_recruteur_rejoint_la_salle(): void
    {
        $this->comme($this->patron)->postJson('/api/entreprise/me/membres', ['email' => 'awa@exemple.com', 'prenom' => 'Awa', 'nom' => 'Diallo', 'role' => 'recruteur'])
            ->assertCreated();
        $jeton = null;
        Mail::assertQueued(EmailSimple::class, function (EmailSimple $m) use (&$jeton) {
            if ($m->hasTo('awa@exemple.com') && $m->lien && str_contains($m->lien, '/invitation/')) { $jeton = basename($m->lien); return true; }
            return false;
        });
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/public/invitations/{$jeton}", ['password' => $this->mdp, 'password_confirmation' => $this->mdp, 'cgu' => true])->assertOk();
        $awa = User::where('email', 'awa@exemple.com')->firstOrFail();

        $c = $this->entretien();
        $r = $this->comme($awa)->postJson("/api/candidature/{$c->id}/visio/jeton")->assertOk();
        $charge = json_decode(base64_decode(strtr(explode('.', $r->json('jeton'))[1], '-_', '+/')), true);
        $this->assertSame('Awa Diallo (Atelier test)', $charge['name']);
        $this->assertSame('{"role":"recruteur"}', $charge['metadata']);
    }

    public function test_webhook_signe_et_historique_sans_enregistrement(): void
    {
        $c = $this->entretien(['date_entretien' => now()->subMinutes(5)]);
        $salle = ['name' => "entretien-{$c->id}"];

        $this->webhook(['event' => 'participant_joined', 'room' => $salle, 'participant' => ['identity' => "c-{$this->etudiant->id}"]], Str::random(40))
            ->assertStatus(401);
        $this->assertNull($c->fresh()->visio_candidat_le);

        $this->webhook(['event' => 'participant_joined', 'room' => $salle, 'participant' => ['identity' => "c-{$this->etudiant->id}"]])->assertOk();
        $this->travel(2)->minutes();
        $this->webhook(['event' => 'participant_joined', 'room' => $salle, 'participant' => ['identity' => "e-{$this->patron->id}"]])->assertOk();
        $this->travel(25)->minutes();
        $this->webhook(['event' => 'room_finished', 'room' => $salle])->assertOk();
        $c->refresh();
        $this->assertNotNull($c->visio_candidat_le);
        $this->assertNotNull($c->visio_fin_le);

        // Salle encore ouverte : rien dans l'historique ; après la fermeture : une seule ligne
        $this->assertSame(0, Visio::historiser());
        $this->travel(2)->hours();
        $this->assertSame(1, Visio::historiser());
        $this->assertSame(0, Visio::historiser());
        $ligne = HistoriqueActivite::where('action', 'visio_terminee')->sole();
        $this->assertSame('systeme', $ligne->auteur_type);
        $this->assertSame(25, $ligne->details['duree_minutes']);
        $this->assertSame(['debut', 'fin', 'duree_minutes'], array_keys($ligne->details));
    }
}
