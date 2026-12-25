<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Abonnement;
use App\Models\AbonnementPlus;
use App\Models\Entreprise;
use App\Models\Parrainage;
use App\Models\Profile;
use App\Models\User;
use App\Services\AlertesOffres;
use App\Services\Plus;
use App\Support\ContenuCv;
use App\Support\ParametresSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 11.2 — formule candidat Plus (paiement vérifié, offert, parrainage) et ses avantages. */
class PlusParrainageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['app.admin_email' => 'admin@exemple.com']);
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin', 'email_verified_at' => now()]);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function candidat(string $email): User
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::create(['user_id' => $u->id, 'prenom' => 'Awa', 'nom' => 'Diallo', 'type_profil' => 'diplome', 'ville' => 'Conakry',
            'metier' => 'Comptable', 'competences' => ['Sage']]);
        return $u;
    }

    public function test_paiement_declare_puis_valide_ou_refuse(): void
    {
        $awa = $this->candidat('awa@exemple.com');
        $this->comme($awa)->getJson('/api/plus')->assertOk()->assertJsonPath('actif', false)->assertJsonPath('tarifs.prix', []);
        $paiement = ['mois' => 3, 'operateur' => 'orange', 'numero_transaction' => 'MP2501.1234'];
        $this->comme($awa)->postJson('/api/plus/demande', $paiement)->assertStatus(422);

        ParametresSite::enregistrer(['prix_plus_3' => 30000, 'prix_plus_12' => 90000]);
        $ref = $this->comme($awa)->postJson('/api/plus/demande', $paiement)->assertCreated()
            ->assertJsonPath('demande.montant', 30000)->json('demande.reference');
        $this->assertMatchesRegularExpression('/^NJ-[2-9A-Z]{5}$/', $ref);
        Mail::assertQueued(EmailSimple::class, fn ($m) => $m->hasTo('admin@exemple.com') && str_contains($m->objet, $ref));
        $this->comme($awa)->postJson('/api/plus/demande', $paiement)->assertStatus(422);

        // Même numéro de transaction déclaré par une autre personne : refusé
        $binta = $this->candidat('binta@exemple.com');
        $this->comme($binta)->postJson('/api/plus/demande', $paiement)->assertStatus(422);

        // Seul l'admin voit et traite
        $this->comme($awa)->getJson('/api/admin/plus')->assertForbidden();
        $id = $this->comme($this->admin)->getJson('/api/admin/plus')->assertOk()->assertJsonPath('compteurs.demandes', 1)->json('lignes.0.id');
        $this->comme($this->admin)->postJson("/api/admin/plus/{$id}/valider")->assertOk();
        $this->comme($this->admin)->postJson("/api/admin/plus/{$id}/valider")->assertStatus(422);
        Mail::assertQueued(EmailSimple::class, fn ($m) => $m->hasTo('awa@exemple.com') && $m->objet === 'Plus est activé');

        $etat = $this->comme($awa)->getJson('/api/plus')->assertOk()->assertJsonPath('actif', true)->assertJsonPath('plus.origine', 'paiement');
        $this->assertNotNull($etat->json('stats'));
        $this->assertEqualsWithDelta(now()->addMonths(3)->timestamp, strtotime($etat->json('plus.fin_le')), 5);

        // Refus avec motif
        $this->comme($binta)->postJson('/api/plus/demande', [...$paiement, 'numero_transaction' => 'MP2501.9999', 'mois' => 12])->assertCreated();
        $idB = AbonnementPlus::where('user_id', $binta->id)->value('id');
        $this->comme($this->admin)->postJson("/api/admin/plus/{$idB}/refuser", [])->assertStatus(422);
        $this->comme($this->admin)->postJson("/api/admin/plus/{$idB}/refuser", ['motif' => 'Aucun paiement reçu'])->assertOk();
        $this->comme($binta)->getJson('/api/plus')->assertJsonPath('actif', false)->assertJsonPath('refus.motif', 'Aucun paiement reçu')
            ->assertJsonPath('stats', null);

        // Offert : s'ajoute à la suite de la période en cours
        $this->comme($this->admin)->postJson("/api/admin/candidats/{$awa->id}/plus", ['mois' => 1, 'motif' => 'Gagnante du concours'])->assertCreated();
        $fin = $this->comme($awa)->getJson('/api/plus')->json('plus.fin_le');
        $this->assertEqualsWithDelta(now()->addMonths(3)->addMonth()->timestamp, strtotime($fin), 5);
        $this->comme($this->admin)->postJson("/api/admin/candidats/{$this->admin->id}/plus", ['mois' => 1, 'motif' => 'Pas un candidat'])->assertNotFound();
    }

    public function test_parrainage_code_places_et_suivi_public(): void
    {
        $r = $this->comme($this->admin)->postJson('/api/admin/parrainages', [
            'nom_organisation' => 'ONG Jeunesse', 'type' => 'ong', 'places' => 3, 'mois' => 6,
        ])->assertCreated();
        $code = $r->json('parrainage.code');
        $jeton = $r->json('parrainage.jeton_suivi');
        $this->assertSame(8, strlen($code));
        $this->assertSame(40, strlen($jeton));

        $a = $this->candidat('a@exemple.com');
        $this->comme($a)->postJson('/api/plus/code', ['code' => 'ZZZZZZZZ'])->assertStatus(422);
        $this->comme($a)->postJson('/api/plus/code', ['code' => strtolower($code)])->assertOk()
            ->assertJsonPath('actif', true)->assertJsonPath('plus.origine', 'parrainage');
        $this->comme($a)->postJson('/api/plus/code', ['code' => $code])->assertStatus(422)->assertJsonPath('message', 'Vous avez déjà utilisé ce code.');

        // Moins de 3 jeunes : résultats masqués, jamais de nom
        $suivi = $this->getJson("/api/public/parrainages/{$jeton}")->assertOk()
            ->assertJsonPath('organisation', 'ONG Jeunesse')->assertJsonPath('utilisees', 1)->assertJsonPath('resultats', null);
        $this->assertStringNotContainsString('a@exemple.com', $suivi->getContent());
        $this->assertStringNotContainsString('Diallo', $suivi->getContent());
        $this->getJson('/api/public/parrainages/' . str_repeat('x', 40))->assertNotFound();

        foreach (['b', 'c'] as $n) {
            $this->comme($this->candidat("{$n}@exemple.com"))->postJson('/api/plus/code', ['code' => $code])->assertOk();
        }
        $this->comme($this->candidat('d@exemple.com'))->postJson('/api/plus/code', ['code' => $code])->assertStatus(422)
            ->assertJsonPath('message', 'Toutes les places de ce code sont déjà prises.');
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/parrainages/{$jeton}")->assertJsonPath('utilisees', 3)->assertJsonPath('actives', 3)
            ->assertJsonPath('resultats.candidatures', 0);

        // Places sous le nombre utilisé : refusé ; désactivé : code refusé
        $id = Parrainage::value('id');
        $this->comme($this->admin)->putJson("/api/admin/parrainages/{$id}", ['places' => 2])->assertStatus(422);
        $this->comme($this->admin)->putJson("/api/admin/parrainages/{$id}", ['places' => 10, 'actif' => false])->assertOk();
        $this->comme($this->candidat('e@exemple.com'))->postJson('/api/plus/code', ['code' => $code])->assertStatus(422);
    }

    public function test_avantages_modele_cv_statistiques_et_alertes(): void
    {
        $awa = $this->candidat('awa@exemple.com');
        $cv = ['experiences' => [], 'formations' => [], 'langues' => [], 'liens' => [], 'cv_modele' => 'elegant'];
        $this->comme($awa)->putJson('/api/cv', $cv)->assertStatus(422)->assertJsonValidationErrors('cv_modele');
        $this->comme($awa)->postJson('/api/cv/apercu', $cv)->assertOk();

        Plus::offrir($awa, 1, $this->admin, 'Test des avantages');
        $this->comme($awa)->putJson('/api/cv', $cv)->assertOk();
        $this->assertSame('elegant', ContenuCv::pourModele($awa->profile->fresh(), $awa)['cv_modele']);

        // Plus terminé : le PDF revient au modèle classique
        AbonnementPlus::query()->update(['fin_le' => now()->subMinute()]);
        $this->assertSame('classique', ContenuCv::pourModele($awa->profile->fresh(), $awa)['cv_modele']);
        $this->assertSame([], Plus::utilisateurs());
        $this->assertSame(0, AlertesOffres::envoyer([]));

        // Apparitions dans la CVthèque comptées pour les statistiques
        $awa->profile->update(['cvtheque' => true]);
        $rh = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $e = Entreprise::create(['user_id' => $rh->id, 'nom_entreprise' => 'Atelier', 'secteur_activite' => 'Informatique', 'contact' => 'Fatou', 'statut' => 'valider']);
        Abonnement::create(['entreprise_id' => $e->id, 'formule' => 'pro', 'debut_le' => now()->subDay(), 'fin_le' => now()->addMonth(),
            'statut' => Abonnement::ACTIF, 'origine' => 'offert']);
        $this->comme($rh)->getJson('/api/entreprise/me/cvtheque')->assertOk();
        $this->comme($rh)->getJson('/api/entreprise/me/cvtheque?q=Comptable')->assertOk();
        $this->assertSame(2, (int) DB::table('cvtheque_apparitions')->where('user_id', $awa->id)->sum('nb'));
        $this->assertSame(2, Plus::stats($awa->id)['apparitions_cvtheque']);
    }
}
