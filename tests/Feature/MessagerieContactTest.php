<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Messagerie de contact : formulaire de l'accueil, boîte de l'équipe avec
 * statuts et réponses par email, conversation du visiteur par lien sécurisé.
 */
class MessagerieContactTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin', 'email_verified_at' => now()]);
    }

    private function envoyer(array $champs = [])
    {
        return $this->postJson('/api/envoyer-message', [
            'nom' => 'Awa Camara', 'email' => 'awa@exemple.com', 'profil' => 'candidat',
            'sujet' => 'Mon CV ne passe pas', 'message' => "Bonjour,\nje n'arrive pas à envoyer mon CV.", ...$champs,
        ]);
    }

    private function jetonDuDernierEmail(): string
    {
        $lien = null;
        Mail::assertQueued(EmailSimple::class, function (EmailSimple $m) use (&$lien) {
            if ($m->lien && str_contains($m->lien, '/contact/')) $lien = $m->lien;
            return true;
        });
        $this->assertNotNull($lien);
        return substr($lien, strrpos($lien, '/') + 1);
    }

    public function test_un_visiteur_ecrit_recoit_un_accuse_et_l_equipe_est_prevenue(): void
    {
        $this->envoyer()->assertCreated()->assertJsonMissingPath('data');

        $message = Message::sole();
        $this->assertSame(Message::NOUVEAU, $message->statut);
        $this->assertSame('candidat', $message->profil);
        Mail::assertQueued(EmailSimple::class, fn ($m) => $m->hasTo('awa@exemple.com') && $m->objet === 'Nous avons bien reçu votre message');
        Mail::assertQueued(EmailSimple::class, fn ($m) => $m->hasTo('admin@exemple.com') && str_contains($m->lien, '/admin/message'));

        // Deuxième message : pas de nouvel accusé dans l'heure ni de nouvelle alerte dans les 10 minutes
        $this->envoyer(['sujet' => 'Encore moi'])->assertCreated();
        Mail::assertQueuedCount(2);
    }

    public function test_le_piege_anti_robots_n_enregistre_rien(): void
    {
        $this->envoyer(['site_web' => 'http://spam.example'])->assertCreated();
        $this->assertSame(0, Message::count());
        Mail::assertNothingQueued();
    }

    public function test_le_profil_doit_etre_connu(): void
    {
        $this->envoyer(['profil' => 'pirate'])->assertStatus(422)->assertJsonValidationErrors('profil');
        $this->envoyer(['profil' => 'cabinet', 'email' => 'cabinet@exemple.com'])->assertCreated();
        $this->assertSame('cabinet', Message::where('email', 'cabinet@exemple.com')->sole()->profil);
    }

    public function test_une_route_protegee_sans_session_repond_401_en_json_meme_sans_entete(): void
    {
        $this->get('/api/messages')->assertUnauthorized()->assertJsonStructure(['message']);
    }

    public function test_un_compte_connecte_est_rattache_au_message(): void
    {
        $candidat = User::create(['email' => 'moussa@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        $this->actingAs($candidat, 'api')->withHeader('Authorization', 'Bearer x')->postJson('/api/envoyer-message', [
            'nom' => 'Moussa', 'email' => 'moussa@exemple.com', 'sujet' => 'Question', 'message' => 'Bonjour',
        ])->assertCreated();
        $this->assertSame($candidat->id, Message::sole()->user_id);
    }

    public function test_l_equipe_lit_repond_et_le_visiteur_continue_la_conversation(): void
    {
        $this->envoyer()->assertCreated();
        $message = Message::sole();

        $this->actingAs($this->admin, 'api')->getJson('/api/messages/non-lus')->assertOk()->assertJsonPath('non_lus', 1);
        $this->getJson('/api/messages')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('compteurs.nouveau', 1);
        $this->getJson("/api/messages/{$message->id}")->assertOk()->assertJsonPath('data.statut', 'lu')->assertJsonMissingPath('data.jeton_hash');
        $this->getJson('/api/messages/non-lus')->assertJsonPath('non_lus', 0);

        $this->postJson("/api/messages/{$message->id}/reponses", ['contenu' => "Bonjour Awa,\nvotre CV doit faire moins de 2 Mo."])
            ->assertCreated()->assertJsonPath('email_envoye', true)->assertJsonPath('data.statut', 'repondu')
            ->assertJsonPath('data.reponses.0.par', 'admin@exemple.com')->assertJsonPath('data.lien_actif', true);
        Mail::assertQueued(EmailSimple::class, fn ($m) => $m->hasTo('awa@exemple.com') && str_contains($m->encadre, 'moins de 2 Mo'));
        $jeton = $this->jetonDuDernierEmail();

        // Le visiteur ouvre le lien sans compte : il voit la conversation, jamais l'adresse de l'admin
        app('auth')->forgetGuards();
        $vue = $this->getJson("/api/public/messages/{$jeton}")->assertOk()->assertJsonPath('sujet', 'Mon CV ne passe pas')
            ->assertJsonPath('reponses.0.auteur', 'equipe');
        $this->assertStringNotContainsString('admin@exemple.com', $vue->getContent());

        Cache::flush(); // l'alerte de 10 minutes est passée
        $this->postJson("/api/public/messages/{$jeton}", ['contenu' => 'Merci, ça marche !'])->assertCreated()
            ->assertJsonPath('reponses.1.auteur', 'visiteur');
        $this->assertSame(Message::NOUVEAU, $message->fresh()->statut);
        Mail::assertQueued(EmailSimple::class, fn ($m) => $m->hasTo('admin@exemple.com') && $m->objet === 'Nouvelle réponse à un message de contact');
    }

    public function test_un_lien_expire_ou_remplace_n_est_plus_valable(): void
    {
        $this->envoyer()->assertCreated();
        $message = Message::sole();
        $this->actingAs($this->admin, 'api')->postJson("/api/messages/{$message->id}/reponses", ['contenu' => 'Première réponse'])->assertCreated();
        $ancien = $this->jetonDuDernierEmail();
        Mail::fake();
        $this->postJson("/api/messages/{$message->id}/reponses", ['contenu' => 'Deuxième réponse'])->assertCreated();
        $nouveau = $this->jetonDuDernierEmail();

        app('auth')->forgetGuards();
        $this->getJson("/api/public/messages/{$ancien}")->assertNotFound();
        $this->getJson("/api/public/messages/{$nouveau}")->assertOk();

        $this->travel(Message::JOURS_LIEN + 1)->days();
        $this->getJson("/api/public/messages/{$nouveau}")->assertNotFound();
        $this->postJson("/api/public/messages/{$nouveau}", ['contenu' => 'Trop tard'])->assertNotFound();
    }

    public function test_statuts_filtres_recherche_et_suppression(): void
    {
        $this->envoyer()->assertCreated();
        $this->envoyer(['email' => 'ecole@exemple.com', 'profil' => 'ecole', 'sujet' => 'Partenariat'])->assertCreated();
        $partenariat = Message::where('sujet', 'Partenariat')->sole();

        $this->actingAs($this->admin, 'api')->putJson("/api/messages/{$partenariat->id}/statut", ['statut' => 'archive'])
            ->assertOk()->assertJsonPath('data.statut', 'archive');
        $this->getJson('/api/messages')->assertJsonPath('total', 1); // archives masquées par défaut
        $this->getJson('/api/messages?statut=archive')->assertJsonPath('total', 1)->assertJsonPath('data.0.sujet', 'Partenariat');
        $this->getJson('/api/messages?statut=tous&q=PARTEN')->assertJsonPath('total', 1);
        $this->putJson("/api/messages/{$partenariat->id}/statut", ['statut' => 'inconnu'])->assertStatus(422);

        $this->deleteJson("/api/messages/{$partenariat->id}")->assertOk();
        $this->assertSame(1, Message::count());
    }

    public function test_seul_l_admin_accede_a_la_boite(): void
    {
        $this->envoyer()->assertCreated();
        $candidat = User::create(['email' => 'moussa@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        $id = Message::sole()->id;

        $this->getJson('/api/messages')->assertUnauthorized();
        $this->actingAs($candidat, 'api')->getJson('/api/messages')->assertForbidden();
        $this->actingAs($candidat, 'api')->getJson("/api/messages/{$id}")->assertForbidden();
        $this->actingAs($candidat, 'api')->postJson("/api/messages/{$id}/reponses", ['contenu' => 'x'])->assertForbidden();
        $this->actingAs($candidat, 'api')->deleteJson("/api/messages/{$id}")->assertForbidden();
    }
}
