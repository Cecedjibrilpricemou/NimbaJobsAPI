<?php

namespace Tests\Feature;

use App\Mail\CodeConnexion;
use App\Mail\EmailSimple;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Offre;
use App\Models\User;
use App\Services\Historique;
use App\Services\Premium;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * Lot 5.1 — historique d'activité infalsifiable : actions notées avec la
 * personne, lignes impossibles à modifier ou supprimer, chaîne d'empreintes,
 * page réservée à « Voir l'historique », filtres.
 */
class HistoriqueTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $admin;
    private Entreprise $entreprise;
    private string $mdp;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->mdp = Str::random(16);
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => $this->mdp, 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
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
        return User::where('email', $email)->firstOrFail();
    }

    private function publier(User $auteur, string $titre)
    {
        return $this->actingAs($auteur, 'api')->postJson('/api/offre', [
            'titre' => $titre, 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'stage',
            'remuneration' => 'a_negocier', 'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addMonths(3)->toDateString(),
        ]);
    }

    private function lignes(): \Illuminate\Support\Collection
    {
        return HistoriqueActivite::where('entreprise_id', $this->entreprise->id)->orderBy('id')->get();
    }

    public function test_les_actions_sont_notees_avec_la_personne(): void
    {
        $id = $this->publier($this->patron, 'Comptable junior')->assertCreated()->json('offre.id');
        $recruteur = $this->membre('awa@exemple.com', 'recruteur');
        $this->publier($recruteur, 'Stage marketing')->assertCreated();
        $this->actingAs($this->patron, 'api')->deleteJson("/api/offre/{$id}")->assertOk();

        $l = $this->lignes();
        $this->assertSame(['offre_publiee', 'membre_invite', 'membre_arrive', 'offre_publiee', 'offre_supprimee'], $l->pluck('action')->all());
        $this->assertSame(['proprietaire', 'rh@exemple.com', 'Propriétaire'], [$l[0]->auteur_type, $l[0]->auteur_email, $l[0]->auteur_role]);
        $this->assertSame('Awa Diallo (awa@exemple.com)', $l[1]->objet);
        $this->assertSame(['role' => 'Recruteur'], $l[1]->details);
        $this->assertSame(['membre', 'Awa Diallo', 'awa@exemple.com', 'Recruteur'], [$l[3]->auteur_type, $l[3]->auteur_nom, $l[3]->auteur_email, $l[3]->auteur_role]);
        // Le titre reste lisible après la suppression de l'offre
        $this->assertSame('Comptable junior', $l[4]->objet);
        $this->assertNull(Offre::find($id));
        // Une action refusée n'est pas notée
        $this->actingAs($this->patron, 'api')->deleteJson('/api/offre/999999');
        $this->assertCount(5, $this->lignes());
    }

    public function test_decisions_sur_une_candidature_avec_avant_et_apres(): void
    {
        $etudiant = User::create(['email' => 'candidat@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant']);
        $etudiant->profile()->create(['prenom' => 'Mamadou', 'nom' => 'Bah']);
        $offre = Offre::create([
            'titre' => 'Comptable', 'description' => 'Tenue de la comptabilité', 'duree' => '6 mois', 'pays' => 'Guinée',
            'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi', 'remuneration' => 'a_negocier',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(), 'entreprise_id' => $this->entreprise->id,
        ]);
        $c = Candidature::create(['user_id' => $etudiant->id, 'offre_id' => $offre->id, 'status' => Candidature::STATUS_VUE,
            'lettre_motivation' => 'Je suis très motivé par ce poste de comptable.', 'cv' => 'cvs/test.pdf']);

        $date = now()->addDays(2)->setTime(10, 0);
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'entretien', 'date_entretien' => $date->toDateTimeString(), 'lieu_entretien' => 'Kaloum'])
            ->assertOk();
        $this->actingAs($this->patron, 'api')->putJson("/api/candidature/{$c->id}/statut", ['status' => 'refusee'])->assertOk();

        $l = $this->lignes();
        $this->assertSame(['entretien_programme', 'candidature_refusee'], $l->pluck('action')->all());
        $this->assertSame('Mamadou Bah — Comptable', $l[0]->objet);
        $this->assertSame(['date_entretien' => $date->format('Y-m-d H:i'), 'avant' => 'Vue', 'apres' => 'Entretien'], $l[0]->details);
        $this->assertSame(['avant' => 'Entretien', 'apres' => 'Refusée'], $l[1]->details);
    }

    public function test_connexion_et_actions_de_notre_equipe_notees(): void
    {
        $challenge = $this->postJson('/api/login', ['email' => 'rh@exemple.com', 'password' => $this->mdp, 'espace' => 'pro'])->json('challenge');
        $this->postJson('/api/login/otp/verifier', ['challenge' => $challenge, 'code' => Mail::queued(CodeConnexion::class)->last()->code])->assertOk();
        Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Geste commercial');

        $l = $this->lignes();
        $this->assertSame(['connexion', 'pass_offert'], $l->pluck('action')->all());
        $this->assertSame('proprietaire', $l[0]->auteur_type);
        // L'email de l'administrateur n'est pas montré à l'entreprise
        $this->assertSame(['admin', null], [$l[1]->auteur_type, $l[1]->auteur_email]);
        $this->assertSame('Pass Pro 6 mois', $l[1]->objet);
    }

    public function test_lignes_impossibles_a_modifier_ou_supprimer(): void
    {
        Historique::noter($this->entreprise, 'profil_modifie', 'Atelier test', [], $this->patron);
        $ligne = $this->lignes()->first();

        try {
            $ligne->update(['objet' => 'Trafiqué']);
            $this->fail('La modification aurait dû être refusée.');
        } catch (LogicException) {
        }
        try {
            $ligne->delete();
            $this->fail('La suppression aurait dû être refusée.');
        } catch (LogicException) {
        }
        // Même en passant par la base : le déclencheur refuse
        foreach (["UPDATE historique_activites SET objet = 'Trafiqué'", 'DELETE FROM historique_activites'] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail("La base aurait dû refuser : {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('ni modifiées ni supprimées', $e->getMessage());
            }
        }
        $this->assertSame('Atelier test', $ligne->fresh()->objet);
        // Supprimer le compte entreprise efface ses lignes
        $this->entreprise->delete();
        $this->assertSame(0, HistoriqueActivite::count());
    }

    public function test_chaine_d_empreintes(): void
    {
        foreach (['profil_modifie', 'offre_publiee', 'role_cree'] as $i => $action) {
            Historique::noter($this->entreprise, $action, "Objet {$i}", ['b' => 2, 'a' => ['z' => 1, 'y' => 'é']], $this->patron);
        }
        $l = $this->lignes();
        $this->assertNull($l[0]->empreinte_precedente);
        foreach ($l as $i => $ligne) {
            $this->assertSame($ligne->empreinte, Historique::empreinteDe($ligne));
            if ($i > 0) {
                $this->assertSame($l[$i - 1]->empreinte, $ligne->empreinte_precedente);
            }
        }
        // Une retouche du contenu donne une autre empreinte
        $retouche = $l[1]->replicate();
        $retouche->objet = 'Autre';
        $this->assertNotSame($l[1]->empreinte, Historique::empreinteDe($retouche));
    }

    public function test_page_reservee_et_isolee(): void
    {
        $this->publier($this->patron, 'Comptable junior')->assertCreated();
        Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Tests');
        $recruteur = $this->membre('awa@exemple.com', 'recruteur');
        $adminEquipe = $this->membre('chef@exemple.com', 'administrateur');

        $this->actingAs($recruteur->fresh(), 'api')->getJson('/api/entreprise/me/historique')->assertForbidden()->assertJson(['permission_refusee' => true]);
        $this->actingAs($adminEquipe->fresh(), 'api')->getJson('/api/entreprise/me/historique')->assertOk();
        $r = $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/historique')->assertOk();
        $this->assertSame('Membre arrivé', $r->json('lignes.0.libelle'));
        $this->assertSame(50, $r->json('par_page'));
        $this->assertContains('Awa Diallo', collect($r->json('personnes'))->pluck('libelle')->all());

        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'Commerce', 'contact' => '+224 620 00 00 01', 'statut' => 'valider']);
        $this->actingAs($autre, 'api')->getJson('/api/entreprise/me/historique')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($recruteur->fresh(), 'api')->getJson('/api/entreprise/me/droits')->assertJsonMissing(['historique']);
    }

    public function test_filtres_et_pages(): void
    {
        $recruteur = $this->membre('awa@exemple.com', 'recruteur');
        $this->publier($recruteur, 'Stage marketing')->assertCreated();
        $this->publier($this->patron, 'Comptable junior')->assertCreated();
        for ($i = 0; $i < 55; $i++) {
            Historique::noter($this->entreprise, 'profil_modifie', 'Atelier test', [], $this->patron);
        }
        $url = '/api/entreprise/me/historique';
        $this->actingAs($this->patron, 'api');

        $tout = $this->getJson($url)->assertOk();
        $this->assertSame(59, $tout->json('total'));
        $this->assertCount(50, $tout->json('lignes'));
        $this->assertCount(9, $this->getJson("{$url}?page=2")->json('lignes'));

        // Son arrivée dans l'équipe et sa publication
        $this->assertSame(2, $this->getJson("{$url}?personne={$recruteur->id}")->json('total'));
        $this->assertSame(2, $this->getJson("{$url}?type=offres")->json('total'));
        $this->assertSame(['Stage marketing'], collect($this->getJson("{$url}?recherche=MARKET")->json('lignes'))->pluck('objet')->all());
        $this->assertSame(0, $this->getJson("{$url}?au=" . now()->subDay()->toDateString())->json('total'));
        $this->assertSame(59, $this->getJson("{$url}?du=" . now()->toDateString() . '&au=' . now()->toDateString())->json('total'));
        $this->getJson("{$url}?type=inconnu")->assertStatus(422);
        $this->getJson("{$url}?du=2026-12-10&au=2026-12-01")->assertStatus(422);
    }
}
