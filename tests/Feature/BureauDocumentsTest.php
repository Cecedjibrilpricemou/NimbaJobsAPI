<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Abonnement;
use App\Models\BureauDocument;
use App\Models\BureauDocumentVersion;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Membre;
use App\Models\User;
use App\Services\Bureau;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 8.2 — NimbaJobs Bureau : documents privés, versions, corbeille,
 * espace de stockage par formule, lien de dépôt pour le client.
 */
class BureauDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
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

    private function dossier(array $champs = []): int
    {
        return $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => 'Déclaration TVA'] + $champs)->json('dossier.id');
    }

    private function pdf(string $nom = 'releve.pdf', int $ko = 50): UploadedFile
    {
        return UploadedFile::fake()->create($nom, $ko, 'application/pdf');
    }

    public function test_versions_par_nom_et_telechargement(): void
    {
        $id = $this->dossier();
        $doc = $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf()])
            ->assertCreated()->assertJsonPath('document.version', 1)->assertJsonPath('document.ajoute_par', 'Fatou Camara')->json('document');
        // Même nom (casse ignorée) : nouvelle version, l'ancienne reste
        $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf('Releve.PDF', 80)])
            ->assertCreated()->assertJsonPath('message', 'Nouvelle version enregistrée (version 2).')
            ->assertJsonPath('document.id', $doc['id'])->assertJsonPath('document.nom', 'Releve.PDF')->assertJsonCount(2, 'document.versions');
        $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => UploadedFile::fake()->create('photo.png', 20, 'image/png')])
            ->assertCreated();

        $this->comme($this->patron)->getJson("/api/bureau/dossiers/{$id}/documents")->assertOk()->assertJsonCount(2, 'documents')
            ->assertJsonPath('stockage.limite', Bureau::STOCKAGE['gratuit'])->assertJsonPath('stockage.utilise', (50 + 80 + 20) * 1024)
            ->assertJsonPath('lien_depot', null)->assertJsonPath('proprietaire', true);

        $r = $this->comme($this->patron)->get("/api/bureau/documents/{$doc['id']}/telecharger?version=1")->assertOk();
        $this->assertStringContainsString('attachment', $r->headers->get('content-disposition'));
        $this->assertStringContainsString('no-store', $r->headers->get('cache-control'));
        $this->comme($this->patron)->get("/api/bureau/documents/{$doc['id']}/telecharger?version=9")->assertNotFound();

        // Formats et taille
        $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => UploadedFile::fake()->create('outil.exe', 10, 'application/x-msdownload')])
            ->assertStatus(422)->assertJsonValidationErrors(['fichier']);
        $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf('gros.pdf', 10241)])
            ->assertStatus(422)->assertJsonValidationErrors(['fichier']);

        // Dossier archivé : plus d'ajout
        $this->comme($this->patron)->putJson("/api/bureau/dossiers/{$id}", ['statut' => 'termine'])->assertOk();
        $this->comme($this->patron)->putJson("/api/bureau/dossiers/{$id}", ['statut' => 'archive'])->assertOk();
        $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf('autre.pdf')])->assertStatus(422);

        $this->assertSame(3, HistoriqueActivite::where('action', 'bureau_document_ajoute')->count());
    }

    public function test_corbeille_et_suppression_par_le_proprietaire_seulement(): void
    {
        $admin = $this->membre('administrateur', 'admin@exemple.com');
        $id = $this->dossier();
        $doc = $this->comme($admin)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf()])->assertCreated()->json('document');
        $this->comme($admin)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf()])->assertCreated();
        $chemins = BureauDocumentVersion::pluck('chemin')->all();
        $this->assertCount(2, $chemins);

        // Pas de suppression définitive hors corbeille, ni par un membre
        $this->comme($this->patron)->deleteJson("/api/bureau/documents/{$doc['id']}")->assertNotFound();
        $this->comme($admin)->putJson("/api/bureau/documents/{$doc['id']}/corbeille")->assertOk();
        $this->comme($admin)->getJson("/api/bureau/dossiers/{$id}/documents")->assertJsonCount(0, 'documents')->assertJsonPath('proprietaire', false);
        $this->comme($admin)->getJson('/api/bureau/corbeille')->assertOk()->assertJsonCount(1, 'documents')
            ->assertJsonPath('documents.0.mis_par', 'Awa Diallo')->assertJsonPath('documents.0.dossier.libelle', '#1 Déclaration TVA');
        $this->comme($admin)->deleteJson("/api/bureau/documents/{$doc['id']}")->assertForbidden();

        $this->comme($admin)->putJson("/api/bureau/documents/{$doc['id']}/restaurer")->assertOk();
        $this->comme($admin)->getJson("/api/bureau/dossiers/{$id}/documents")->assertJsonCount(1, 'documents');

        // Un fichier du même nom déposé alors que le document est à la corbeille : il en ressort
        $this->comme($admin)->putJson("/api/bureau/documents/{$doc['id']}/corbeille")->assertOk();
        $this->comme($admin)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf()])->assertJsonPath('document.version', 3);
        $this->comme($admin)->putJson("/api/bureau/documents/{$doc['id']}/corbeille")->assertOk();

        $this->comme($this->patron)->deleteJson("/api/bureau/documents/{$doc['id']}")->assertOk()->assertJsonPath('stockage.utilise', 0);
        foreach ($chemins as $c) Storage::disk('local')->assertMissing($c);
        $this->assertSame(0, BureauDocument::count());
        $this->assertSame(1, HistoriqueActivite::where('action', 'bureau_document_supprime')->count());
        $this->assertSame(1, HistoriqueActivite::where('action', 'bureau_document_restaure')->count());
    }

    public function test_droits_voir_et_gerer_les_documents(): void
    {
        $id = $this->dossier();
        $doc = $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf()])->json('document');
        $lecteur = $this->membre('lecteur', 'lecteur@exemple.com');
        $recruteur = $this->membre('recruteur', 'recruteur@exemple.com');

        $this->comme($lecteur)->getJson("/api/bureau/dossiers/{$id}/documents")->assertOk()->assertJsonCount(1, 'documents');
        $this->comme($lecteur)->get("/api/bureau/documents/{$doc['id']}/telecharger")->assertOk();
        $this->comme($lecteur)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf('x.pdf')])->assertForbidden();
        $this->comme($lecteur)->putJson("/api/bureau/documents/{$doc['id']}/corbeille")->assertForbidden();
        $this->comme($lecteur)->postJson("/api/bureau/dossiers/{$id}/lien-depot")->assertForbidden();
        $this->comme($recruteur)->getJson("/api/bureau/dossiers/{$id}/documents")->assertForbidden();
        $this->comme($recruteur)->get("/api/bureau/documents/{$doc['id']}/telecharger")->assertForbidden();

        // Autre entreprise : rien n'est visible
        $autre = User::create(['email' => 'autre@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre', 'secteur_activite' => 'BTP', 'contact' => 'Moussa', 'statut' => 'valider']);
        $this->comme($autre)->get("/api/bureau/documents/{$doc['id']}/telecharger")->assertNotFound();
        $this->comme($autre)->getJson("/api/bureau/dossiers/{$id}/documents")->assertNotFound();
        $this->comme($autre)->putJson("/api/bureau/documents/{$doc['id']}/corbeille")->assertNotFound();
    }

    public function test_espace_de_stockage_selon_la_formule(): void
    {
        $id = $this->dossier();
        $doc = $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf()])->json('document');
        // Presque plein (corbeille comprise)
        BureauDocumentVersion::create(['document_id' => $doc['id'], 'entreprise_id' => $this->entreprise->id, 'numero' => 50,
            'chemin' => 'bureau/fictif.pdf', 'taille' => Bureau::STOCKAGE['gratuit'] - 100 * 1024]);
        $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf('b.pdf', 20)])->assertCreated();
        $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf('c.pdf', 40)])
            ->assertStatus(422)->assertJsonPath('stockage_plein', true);

        // Avec un pass Pro : 2 Go
        Abonnement::create(['entreprise_id' => $this->entreprise->id, 'formule' => 'pro', 'debut_le' => now()->subDay(), 'fin_le' => now()->addMonths(6),
            'statut' => Abonnement::ACTIF, 'origine' => 'offert']);
        $this->comme($this->patron)->postJson("/api/bureau/dossiers/{$id}/documents", ['fichier' => $this->pdf('c.pdf', 20)])
            ->assertCreated()->assertJsonPath('stockage.limite', Bureau::STOCKAGE['pro']);
    }

    public function test_lien_de_depot_pour_le_client(): void
    {
        Mail::fake();
        $admin = $this->membre('administrateur', 'admin@exemple.com');
        $client = $this->comme($this->patron)->postJson('/api/bureau/clients', ['nom' => 'Boutique Kaloum'])->json('client');
        $id = $this->dossier(['client_id' => $client['id'], 'responsable_id' => $admin->id]);

        $r = $this->comme($admin)->postJson("/api/bureau/dossiers/{$id}/lien-depot")->assertCreated()->assertJsonPath('lien_depot.depots', 0);
        $jeton = Str::afterLast($r->json('url'), '/depot/');
        $this->assertSame(48, strlen($jeton));
        $this->comme($admin)->getJson("/api/bureau/dossiers/{$id}/documents")->assertJsonPath('lien_depot.depots', 0);

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/depot/{$jeton}")->assertOk()->assertJsonPath('entreprise', 'Cabinet test')
            ->assertJsonPath('client', 'Boutique Kaloum')->assertJsonPath('restants', 20)->assertJsonMissingPath('documents');
        $this->postJson("/api/public/depot/{$jeton}", ['fichier' => $this->pdf('facture.pdf')])->assertCreated()->assertJsonPath('restants', 19);
        $this->postJson("/api/public/depot/{$jeton}", ['fichier' => $this->pdf('recu.pdf')])->assertCreated();
        $this->postJson("/api/public/depot/{$jeton}", ['fichier' => UploadedFile::fake()->create('x.exe', 5, 'application/x-msdownload')])
            ->assertStatus(422);

        // Un seul email par heure au responsable
        Mail::assertQueued(EmailSimple::class, 1);
        Mail::assertQueued(EmailSimple::class, fn ($m) => $m->hasTo('admin@exemple.com'));
        $docs = $this->comme($admin)->getJson("/api/bureau/dossiers/{$id}/documents")->assertJsonCount(2, 'documents')->json('documents');
        $this->assertTrue($docs[0]['par_client']);
        $this->assertSame('Client', $docs[0]['ajoute_par']);
        $this->assertSame(2, HistoriqueActivite::where('action', 'bureau_document_depose_client')->where('auteur_type', 'systeme')->count());

        // Nouveau lien : l'ancien ne marche plus ; lien désactivé ; lien expiré
        $r2 = $this->comme($admin)->postJson("/api/bureau/dossiers/{$id}/lien-depot")->assertCreated();
        $jeton2 = Str::afterLast($r2->json('url'), '/depot/');
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/depot/{$jeton}")->assertNotFound();
        $this->getJson("/api/public/depot/{$jeton2}")->assertOk();
        $this->travel(8)->days();
        $this->getJson("/api/public/depot/{$jeton2}")->assertNotFound();
        $this->travelBack();
        $this->comme($admin)->deleteJson("/api/bureau/dossiers/{$id}/lien-depot")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/depot/{$jeton2}")->assertNotFound();
        $this->postJson("/api/public/depot/{$jeton2}", ['fichier' => $this->pdf('z.pdf')])->assertNotFound();
        $this->getJson('/api/public/depot/' . Str::random(48))->assertNotFound();
    }
}
