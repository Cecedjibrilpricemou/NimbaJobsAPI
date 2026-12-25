<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Abonnement;
use App\Models\BureauTache;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Membre;
use App\Models\User;
use App\Services\BureauTaches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 8.3 — NimbaJobs Bureau : tâches, « Mes tâches », rappel du matin,
 * modèles prêts par secteur et modèles personnalisés (pass).
 */
class BureauTachesTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        $this->patron = User::create(['email' => 'patron@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Cabinet test', 'secteur_activite' => 'Finance et comptabilité',
            'contact' => 'Fatou Camara', 'statut' => 'valider',
        ]);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function membre(string $role, string $email): User
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Membre::create(['entreprise_id' => $this->entreprise->id, 'user_id' => $u->id, 'email' => $email, 'prenom' => 'Awa', 'nom' => 'Diallo',
            'role' => $role, 'statut' => Membre::ACTIF, 'accepte_le' => now()]);
        return $u;
    }

    private function pass(): void
    {
        Abonnement::create(['entreprise_id' => $this->entreprise->id, 'formule' => 'pro', 'debut_le' => now()->subDay(), 'fin_le' => now()->addMonths(6),
            'statut' => Abonnement::ACTIF, 'origine' => 'offert']);
    }

    public function test_taches_mes_taches_et_cocher(): void
    {
        $lecteur = $this->membre('lecteur', 'lecteur@exemple.com');
        $dossier = $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'TVA janvier'])->json('dossier.id');

        $t1 = $this->comme($this->patron)->postJson('/api/bureau/taches', [
            'titre' => 'Relancer le client', 'dossier_id' => $dossier, 'assigne_id' => $lecteur->id, 'echeance' => now()->subDay()->toDateString(),
        ])->assertCreated()->assertJsonPath('tache.en_retard', true)->assertJsonPath('tache.dossier.libelle', '#1 TVA janvier')
            ->assertJsonPath('tache.assigne.nom', 'Awa Diallo')->json('tache');
        $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => 'Commander du papier'])->assertCreated()
            ->assertJsonPath('tache.dossier', null);
        $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => 'X', 'assigne_id' => 99999])
            ->assertStatus(422)->assertJsonValidationErrors(['assigne_id']);

        // « Mes tâches » du lecteur, tâches du dossier
        $this->comme($lecteur)->getJson('/api/bureau/taches?assigne=moi')->assertOk()->assertJsonCount(1, 'taches')
            ->assertJsonPath('moi', $lecteur->id);
        $this->comme($lecteur)->getJson("/api/bureau/taches?dossier_id={$dossier}")->assertJsonCount(1, 'taches');

        // Le lecteur ne crée pas, mais coche la tâche qui lui est confiée
        $this->comme($lecteur)->postJson('/api/bureau/taches', ['titre' => 'Non'])->assertForbidden();
        $autre = BureauTache::where('titre', 'Commander du papier')->value('id');
        $this->comme($lecteur)->putJson("/api/bureau/taches/{$autre}/fait", ['fait' => true])->assertForbidden();
        $this->comme($lecteur)->putJson("/api/bureau/taches/{$t1['id']}/fait", ['fait' => true])->assertOk()
            ->assertJsonPath('tache.fait', true)->assertJsonPath('tache.fait_par', 'Awa Diallo')->assertJsonPath('tache.en_retard', false);
        $this->comme($lecteur)->getJson('/api/bureau/taches?assigne=moi')->assertJsonCount(0, 'taches');
        $this->comme($lecteur)->getJson('/api/bureau/taches?assigne=moi&etat=fait')->assertJsonCount(1, 'taches');
        $this->comme($this->patron)->putJson("/api/bureau/taches/{$t1['id']}/fait", ['fait' => false])->assertJsonPath('tache.fait', false);

        $this->comme($this->patron)->putJson("/api/bureau/taches/{$t1['id']}", ['titre' => 'Relancer le client par téléphone'])->assertOk()
            ->assertJsonPath('tache.titre', 'Relancer le client par téléphone');
        $this->comme($this->patron)->deleteJson("/api/bureau/taches/{$autre}")->assertOk();

        // Dossier archivé : plus de nouvelle tâche
        $this->comme($this->patron)->putJson("/api/bureau/dossiers/{$dossier}", ['statut' => 'termine']);
        $this->comme($this->patron)->putJson("/api/bureau/dossiers/{$dossier}", ['statut' => 'archive']);
        $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => 'Y', 'dossier_id' => $dossier])->assertStatus(422);

        // Autre entreprise : rien
        $x = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Entreprise::create(['user_id' => $x->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'BTP', 'contact' => 'Moussa', 'statut' => 'valider']);
        $this->comme($x)->getJson('/api/bureau/taches?etat=toutes')->assertJsonCount(0, 'taches');
        $this->comme($x)->putJson("/api/bureau/taches/{$t1['id']}/fait", ['fait' => true])->assertNotFound();

        $actions = HistoriqueActivite::where('categorie', 'bureau')->pluck('action')->all();
        $this->assertContains('bureau_tache_creee', $actions);
        $this->assertContains('bureau_tache_faite', $actions);
        $this->assertContains('bureau_tache_supprimee', $actions);
    }

    public function test_dossier_cree_depuis_un_modele_pret(): void
    {
        $admin = $this->membre('administrateur', 'admin@exemple.com');
        $this->comme($this->patron)->getJson('/api/bureau/modeles')->assertOk()
            ->assertJsonCount(count(BureauTaches::PRETS), 'prets')->assertJsonPath('peut_personnaliser', false)
            ->assertJsonPath('secteurs.transit', 'Transit et douane');

        $id = $this->comme($this->patron)->postJson('/api/bureau/dossiers', [
            'titre' => 'Conteneur MSKU', 'responsable_id' => $admin->id, 'modele' => 'pret:dedouanement-import',
        ])->assertCreated()->json('dossier.id');
        $taches = $this->comme($this->patron)->getJson("/api/bureau/taches?dossier_id={$id}")->json('taches');
        $this->assertCount(6, $taches);
        $this->assertSame('Recevoir facture, connaissement et liste de colisage', $taches[0]['titre']);
        $this->assertSame(today()->toDateString(), $taches[0]['echeance']);
        $this->assertSame($admin->id, $taches[0]['assigne']['id']);
        $this->assertSame(today()->addDays(6)->toDateString(), $taches[5]['echeance']);

        $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'X', 'modele' => 'pret:inconnu'])
            ->assertStatus(422)->assertJsonValidationErrors(['modele']);
    }

    public function test_modeles_personnalises_avec_un_pass(): void
    {
        $modele = ['nom' => 'Dossier de crédit', 'description' => 'Pour les demandes de prêt', 'taches' => [
            ['titre' => 'Collecter les pièces', 'jours' => 0], ['titre' => 'Analyser', 'jours' => 3], ['titre' => 'Décision'],
        ]];
        $this->comme($this->patron)->postJson('/api/bureau/modeles', $modele)->assertForbidden()->assertJsonPath('pass_requis', true);

        $this->pass();
        $cree = $this->comme($this->patron)->postJson('/api/bureau/modeles', $modele)->assertCreated()
            ->assertJsonPath('modele.taches.2.jours', null)->json('modele');
        $this->comme($this->patron)->postJson('/api/bureau/modeles', ['nom' => 'Vide', 'taches' => []])
            ->assertStatus(422)->assertJsonValidationErrors(['taches']);
        $this->comme($this->patron)->putJson("/api/bureau/modeles/{$cree['id']}", ['nom' => 'Crédit PME'] + $modele)->assertOk()
            ->assertJsonPath('modele.nom', 'Crédit PME');

        $d = $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'Prêt Boutique', 'modele' => $cree['cle']])
            ->assertCreated()->json('dossier.id');
        $this->comme($this->patron)->getJson("/api/bureau/taches?dossier_id={$d}")->assertJsonCount(3, 'taches')
            ->assertJsonPath('taches.2.echeance', null)->assertJsonPath('taches.0.assigne.id', $this->patron->id);

        // Pass terminé : le modèle reste visible, mais ne sert plus et ne se modifie plus
        Abonnement::query()->update(['debut_le' => now()->subMonths(2), 'fin_le' => now()->subDay()]);
        $this->comme($this->patron)->getJson('/api/bureau/modeles')->assertJsonCount(1, 'perso')->assertJsonPath('peut_personnaliser', false);
        $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'Encore', 'modele' => $cree['cle']])->assertStatus(422);
        $this->comme($this->patron)->putJson("/api/bureau/modeles/{$cree['id']}", $modele)->assertForbidden();
        $this->comme($this->patron)->deleteJson("/api/bureau/modeles/{$cree['id']}")->assertOk();
    }

    public function test_rappel_du_matin_groupe_une_fois_par_jour(): void
    {
        Mail::fake();
        $admin = $this->membre('administrateur', 'admin@exemple.com');
        foreach ([['En retard', -2], ['Aujourd\'hui', 0], ['Demain', 1], ['Plus tard', 5]] as [$titre, $jours]) {
            $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => $titre, 'assigne_id' => $admin->id,
                'echeance' => today()->addDays($jours)->toDateString()])->assertCreated();
        }
        $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => 'Sans échéance', 'assigne_id' => $this->patron->id])->assertCreated();
        $faite = $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => 'Faite', 'assigne_id' => $this->patron->id,
            'echeance' => today()->toDateString()])->json('tache.id');
        $this->comme($this->patron)->putJson("/api/bureau/taches/{$faite}/fait", ['fait' => true]);

        $this->assertSame(1, BureauTaches::rappeler());
        Mail::assertQueued(EmailSimple::class, fn ($m) => $m->hasTo('admin@exemple.com') && count($m->lignes) === 3
            && str_contains($m->lignes[0], 'En retard') && str_contains($m->lignes[0], 'en retard depuis'));
        // Pas de second email le même jour
        $this->assertSame(0, BureauTaches::rappeler());
        Mail::assertQueued(EmailSimple::class, 1);

        // Ancien membre : plus de rappel
        Membre::where('user_id', $admin->id)->update(['statut' => 'retire']);
        $this->travel(1)->days();
        $this->assertSame(0, BureauTaches::rappeler());
    }
}
