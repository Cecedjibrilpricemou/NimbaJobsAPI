<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\Profile;
use App\Models\User;
use App\Models\VerificationIdentite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Lot A3.3 : répondre à un petit boulot (court message, CV facultatif), retenir dans
 * la limite des places, numéros partagés après « Retenir », refuser, terminer,
 * annuler (motif) et se désister (motif), avec les emails.
 */
class PetitsBoulotsReponsesTest extends TestCase
{
    use RefreshDatabase;

    private User $awa;    // publie
    private User $moussa; // répond, a un téléphone
    private User $fanta;  // répond, sans téléphone
    private User $patron;

    private const MESSAGE = 'Bonjour, je suis disponible samedi matin et j\'ai déjà aidé à des déménagements.';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $mdp = 'Aa1-' . bin2hex(random_bytes(8));
        $this->awa = $this->candidat('awa@exemple.com', 'Awa', 'Camara', '+224 620 00 00 01', $mdp);
        $this->moussa = $this->candidat('moussa@exemple.com', 'Moussa', 'Bah', '+224 620 00 00 02', $mdp);
        $this->fanta = $this->candidat('fanta@exemple.com', 'Fanta', 'Diallo', null, $mdp);
        VerificationIdentite::create(['user_id' => $this->awa->id, 'type_piece' => 'cni', 'statut' => VerificationIdentite::VERIFIEE,
                                      'soumis_le' => now(), 'decide_le' => now()]);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => 'x', 'role' => 'entreprise']);
        Entreprise::create(['user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
                            'contact' => '+224 620 00 00 00', 'statut' => 'valider']);
    }

    private function candidat(string $email, string $prenom, string $nom, ?string $tel, string $mdp): User
    {
        $u = User::create(['email' => $email, 'password' => $mdp, 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $u->id, 'prenom' => $prenom, 'nom' => $nom, 'ville' => 'Conakry', 'telephone' => $tel]);

        return $u;
    }

    /** Mission publiée et validée (la première mission passe par l'admin) */
    private function mission(User $auteur, int $places = 1): Offre
    {
        $id = $this->actingAs($auteur, 'api')->postJson('/api/petits-boulots', [
            'titre' => 'Aide pour un déménagement',
            'description' => 'Porter des cartons du 2e étage jusqu\'au camion, samedi matin, à Kaloum.',
            'categorie' => 'demenagement', 'pays' => 'Guinée', 'ville' => 'Conakry', 'quartier' => 'Kaloum',
            'debut_le' => now()->addDays(3)->setTime(8, 0)->toIso8601String(),
            'fin_le' => now()->addDays(3)->setTime(12, 0)->toIso8601String(),
            'nombre_personnes' => $places, 'salaire' => 100000, 'devise' => 'GNF', 'salaire_periode' => 'mission',
        ])->assertCreated()->json('petit_boulot.id');
        $offre = Offre::findOrFail($id);
        $offre->forceFill(['moderation' => Offre::MODERATION_PUBLIEE])->save();

        return $offre;
    }

    private function repondre(User $user, Offre $offre, array $champs = [])
    {
        return $this->actingAs($user, 'api')->post("/api/petits-boulots/{$offre->id}/postuler",
            ['message' => self::MESSAGE, ...$champs], ['Accept' => 'application/json']);
    }

    private function reponseDe(User $user, Offre $offre): Candidature
    {
        return Candidature::where('user_id', $user->id)->where('offre_id', $offre->id)->firstOrFail();
    }

    public function test_repondre_demande_un_court_message_et_un_telephone(): void
    {
        $offre = $this->mission($this->awa);

        $this->repondre($this->moussa, $offre, ['message' => 'Trop court'])->assertStatus(422)->assertJsonValidationErrors('message');
        $this->repondre($this->moussa, $offre, ['message' => str_repeat('a', 501)])->assertStatus(422)->assertJsonValidationErrors('message');
        $this->repondre($this->fanta, $offre)->assertStatus(422)->assertJsonValidationErrors('telephone');
        $this->repondre($this->awa, $offre)->assertStatus(422)
            ->assertJsonFragment(['message' => 'Vous ne pouvez pas répondre à votre propre petit boulot.']);
        // L'ancien formulaire (lettre + CV) n'est pas utilisé pour un petit boulot
        $this->actingAs($this->moussa, 'api')->postJson('/api/postuler', ['offre_id' => $offre->id, 'lettre_motivation' => self::MESSAGE])
            ->assertStatus(422);

        // CV facultatif ; le téléphone manquant est enregistré dans le profil
        $this->repondre($this->moussa, $offre)->assertCreated();
        $this->repondre($this->fanta, $offre, ['telephone' => '+224 621 11 22 33'])->assertCreated();
        $this->assertSame('+224 621 11 22 33', Profile::where('user_id', $this->fanta->id)->value('telephone'));
        $this->repondre($this->moussa, $offre)->assertStatus(409);
        $this->assertNull($this->reponseDe($this->moussa, $offre)->cv);

        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com')
            && $m->objet === 'Nouvelle réponse à votre petit boulot « Aide pour un déménagement »'
            && str_contains(implode(' ', $m->lignes), 'Moussa B.'));
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('moussa@exemple.com')
            && $m->objet === 'Réponse envoyée : Aide pour un déménagement');

        // Suivi du candidat : nom court de la personne qui publie, pas encore de téléphone
        $liste = $this->actingAs($this->moussa, 'api')->getJson('/api/candidature')->assertOk()->json();
        $this->assertSame('Awa C.', $liste[0]['offre']['publie_par']['nom']);
        $this->assertNull($liste[0]['contact']);
        $this->assertStringNotContainsString('620 00 00 01', json_encode($liste));

        // Une mission commencée ne reçoit plus de réponse
        $autre = $this->mission($this->awa);
        $this->travelTo($autre->debut_le->copy()->addMinute());
        $this->repondre($this->moussa, $autre)->assertStatus(404);
    }

    public function test_retenir_partage_les_numeros_dans_la_limite_des_places(): void
    {
        $offre = $this->mission($this->awa, 1);
        $this->repondre($this->moussa, $offre)->assertCreated();
        $this->repondre($this->fanta, $offre, ['telephone' => '+224 621 11 22 33'])->assertCreated();

        // Avant « Retenir » : nom court, pas de téléphone ; ouvrir la liste marque les réponses « vues »
        $liste = $this->actingAs($this->awa, 'api')->getJson("/api/petits-boulots/{$offre->id}/reponses")->assertOk()
            ->assertJsonPath('retenues', 0)->assertJsonPath('petit_boulot.nombre_personnes', 1)->json('reponses');
        $this->assertSame(['Moussa B.', 'Fanta D.'], array_column($liste, 'nom'));
        $this->assertSame([null, null], array_column($liste, 'telephone'));
        $this->assertSame(Candidature::STATUS_VUE, $this->reponseDe($this->moussa, $offre)->status);

        // Personne d'autre ne voit les réponses
        $this->actingAs($this->moussa, 'api')->getJson("/api/petits-boulots/{$offre->id}/reponses")->assertNotFound();
        $this->actingAs($this->patron, 'api')->getJson("/api/petits-boulots/{$offre->id}/reponses")->assertNotFound();
        $idMoussa = $this->reponseDe($this->moussa, $offre)->id;
        $this->actingAs($this->fanta, 'api')->putJson("/api/petits-boulots/reponses/{$idMoussa}/retenir")->assertNotFound();

        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idMoussa}/retenir")->assertOk()
            ->assertJsonPath('reponse.status', 'retenue')->assertJsonPath('reponse.nom', 'Moussa Bah')
            ->assertJsonPath('reponse.telephone', '+224 620 00 00 02');
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('moussa@exemple.com')
            && str_starts_with($m->objet, 'Vous êtes retenu ou retenue')
            && str_contains(implode(' ', $m->lignes), '+224 620 00 00 01'));

        // Une seule place : la deuxième personne ne peut pas être retenue
        $idFanta = $this->reponseDe($this->fanta, $offre)->id;
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idFanta}/retenir")->assertStatus(422);

        // Le candidat retenu voit le nom complet et le téléphone
        $this->actingAs($this->moussa, 'api')->getJson('/api/candidature')->assertOk()
            ->assertJsonPath('0.status', 'retenue')
            ->assertJsonPath('0.contact.nom', 'Awa Camara')
            ->assertJsonPath('0.contact.telephone', '+224 620 00 00 01');
        // Les autres non
        $this->actingAs($this->fanta, 'api')->getJson('/api/candidature')->assertOk()->assertJsonPath('0.contact', null);

        // Les compteurs de la mission
        $this->actingAs($this->awa, 'api')->getJson('/api/petits-boulots/mes')->assertOk()
            ->assertJsonPath('petits_boulots.0.retenues', 1)->assertJsonPath('petits_boulots.0.candidatures_count', 2);
    }

    public function test_refuser_terminer_annuler_et_se_desister(): void
    {
        $offre = $this->mission($this->awa, 2);
        $this->repondre($this->moussa, $offre)->assertCreated();
        $this->repondre($this->fanta, $offre, ['telephone' => '+224 621 11 22 33'])->assertCreated();
        $idMoussa = $this->reponseDe($this->moussa, $offre)->id;
        $idFanta = $this->reponseDe($this->fanta, $offre)->id;

        // Refuser (message facultatif) puis se raviser : on peut encore retenir avant le début
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idFanta}/refuser", ['message' => 'Merci, nous avons trouvé.'])
            ->assertOk()->assertJsonPath('reponse.status', 'refusee');
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('fanta@exemple.com') && $m->objet === 'Votre réponse : Aide pour un déménagement');
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idFanta}/retenir")->assertOk();
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idMoussa}/retenir")->assertOk();
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idMoussa}/refuser")->assertStatus(422);

        // Le candidat retenu ne « retire » plus sa réponse : il se désiste avec un motif
        $this->actingAs($this->moussa, 'api')->deleteJson("/api/candidature/{$idMoussa}")->assertStatus(422);
        $this->actingAs($this->moussa, 'api')->putJson("/api/petits-boulots/candidatures/{$idMoussa}/desister", ['motif' => 'Malade'])
            ->assertStatus(422)->assertJsonValidationErrors('motif');
        $this->actingAs($this->fanta, 'api')->putJson("/api/petits-boulots/candidatures/{$idMoussa}/desister", ['motif' => 'Je ne suis plus disponible samedi.'])
            ->assertNotFound();
        $this->actingAs($this->moussa, 'api')->putJson("/api/petits-boulots/candidatures/{$idMoussa}/desister", ['motif' => 'Je ne suis plus disponible samedi.'])
            ->assertOk()->assertJsonPath('candidature.status', 'annulee')->assertJsonPath('candidature.annulee_par', 'candidat');
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('awa@exemple.com')
            && $m->objet === 'Désistement pour « Aide pour un déménagement »'
            && str_contains(implode(' ', $m->lignes), 'Je ne suis plus disponible samedi.'));
        // Après le désistement, plus de téléphone
        $this->actingAs($this->moussa, 'api')->getJson('/api/candidature')->assertOk()->assertJsonPath('0.contact', null);

        // Terminer : seulement à partir du début de la mission
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idFanta}/terminer")->assertStatus(422);
        $this->travelTo($offre->debut_le->copy()->addHour());
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idFanta}/terminer")->assertOk()
            ->assertJsonPath('reponse.status', 'terminee')->assertJsonPath('reponse.telephone', '+224 621 11 22 33');
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('fanta@exemple.com') && $m->objet === 'Mission terminée : Aide pour un déménagement');
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idFanta}/annuler", ['motif' => 'Mission annulée finalement.'])
            ->assertStatus(422);
    }

    public function test_annuler_une_personne_retenue_et_proteger_la_mission(): void
    {
        $offre = $this->mission($this->awa, 1);
        $this->repondre($this->moussa, $offre)->assertCreated();
        $this->repondre($this->fanta, $offre, ['telephone' => '+224 621 11 22 33'])->assertCreated();
        $idMoussa = $this->reponseDe($this->moussa, $offre)->id;
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idMoussa}/retenir")->assertOk();

        // Avec une personne retenue : ni modification, ni retrait de la mission
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/{$offre->id}", [])->assertStatus(422);
        $this->actingAs($this->awa, 'api')->deleteJson("/api/petits-boulots/{$offre->id}")->assertStatus(422);

        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idMoussa}/annuler", [])
            ->assertStatus(422)->assertJsonValidationErrors('motif');
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idMoussa}/annuler", ['motif' => 'La date de la mission change.'])
            ->assertOk()->assertJsonPath('reponse.status', 'annulee')->assertJsonPath('reponse.annulee_par', 'publieur')
            ->assertJsonPath('reponse.telephone', null);
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('moussa@exemple.com')
            && $m->objet === 'Mission annulée : Aide pour un déménagement'
            && str_contains(implode(' ', $m->lignes), 'La date de la mission change.'));
        // Une annulation est définitive
        $this->actingAs($this->awa, 'api')->putJson("/api/petits-boulots/reponses/{$idMoussa}/retenir")->assertStatus(422);

        // La mission peut maintenant être retirée : la personne en attente est prévenue
        $this->actingAs($this->awa, 'api')->deleteJson("/api/petits-boulots/{$offre->id}")->assertOk();
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('fanta@exemple.com') && $m->objet === 'Mission retirée : Aide pour un déménagement');
        $this->assertSame(0, Candidature::count());
    }

    public function test_cv_facultatif_et_petit_boulot_d_entreprise(): void
    {
        $offre = $this->mission($this->patron, 3);
        $cv = UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf');
        $this->repondre($this->moussa, $offre, ['cv' => $cv])->assertCreated();
        $id = $this->reponseDe($this->moussa, $offre)->id;

        // L'entreprise gère les réponses depuis la page « Petits boulots », pas depuis ses candidatures
        $this->actingAs($this->patron, 'api')->getJson('/api/candidature')->assertOk()->assertJsonCount(0);
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$id}/statut", ['status' => 'refusee'])->assertStatus(422);
        $this->actingAs($this->patron, 'api')->getJson("/api/petits-boulots/{$offre->id}/reponses")->assertOk()
            ->assertJsonPath('reponses.0.a_cv', true);
        $this->actingAs($this->patron, 'api')->get("/api/candidature/{$id}/cv")->assertOk();

        $this->actingAs($this->patron, 'api')->putJson("/api/petits-boulots/reponses/{$id}/retenir")->assertOk();
        $this->actingAs($this->moussa, 'api')->getJson('/api/candidature')->assertOk()
            ->assertJsonPath('0.contact.nom', 'Atelier test')->assertJsonPath('0.contact.telephone', '+224 620 00 00 00');

        // Le particulier qui publie lit aussi le CV joint ; un autre candidat non
        $mission = $this->mission($this->awa);
        $this->repondre($this->fanta, $mission, ['telephone' => '+224 621 11 22 33', 'cv' => UploadedFile::fake()->create('cv.pdf', 50, 'application/pdf')])
            ->assertCreated();
        $idFanta = $this->reponseDe($this->fanta, $mission)->id;
        $this->actingAs($this->awa, 'api')->get("/api/candidature/{$idFanta}/cv")->assertOk();
        $this->actingAs($this->moussa, 'api')->get("/api/candidature/{$idFanta}/cv")->assertForbidden();
    }
}
