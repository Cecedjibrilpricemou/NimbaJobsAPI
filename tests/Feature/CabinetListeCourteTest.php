<?php

namespace Tests\Feature;

use App\Models\BureauClient;
use App\Models\Candidature;
use App\Models\Entreprise;
use App\Models\Mandat;
use App\Models\Presentation;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot C3 « Cabinets » : liste courte, accord de la personne candidate, avis du client par lien. */
class CabinetListeCourteTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Entreprise $cabinet;
    private Mandat $mandat;
    private User $candidat;
    private Candidature $candidature;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->patron = User::create(['email' => 'patron@cabinet.test', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->cabinet = Entreprise::create(['user_id' => $this->patron->id, 'nom_entreprise' => 'Cabinet Kaloum RH', 'secteur_activite' => 'Ressources humaines',
            'contact' => 'Mariama Bah', 'statut' => 'valider']);
        $this->cabinet->cabinet = true;
        $this->cabinet->save();
        $client = BureauClient::forceCreate(['entreprise_id' => $this->cabinet->id, 'nom' => 'Banque du Golfe', 'type' => 'entreprise']);
        $this->mandat = Mandat::forceCreate(['entreprise_id' => $this->cabinet->id, 'numero' => 1, 'client_id' => $client->id, 'poste' => 'Chargé de clientèle']);

        $offreId = $this->comme($this->patron)->postJson('/api/offre', [
            'titre' => 'Chargé de clientèle', 'description' => 'Accueil et conseil des clients', 'duree' => '12 mois',
            'pays' => 'Guinée', 'mode_travail' => 'sur_site', 'location' => 'Conakry', 'type' => 'emploi', 'remuneration' => 'a_negocier',
            'date_debut' => now()->addDays(20)->toDateString(), 'date_fin' => now()->addMonths(3)->toDateString(), 'mandat_id' => $this->mandat->id,
        ])->assertCreated()->json('offre.id');

        $this->candidat = User::create(['email' => 'fanta@candidat.test', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        Profile::forceCreate(['user_id' => $this->candidat->id, 'nom' => 'Camara', 'prenom' => 'Fanta', 'niveau_etude' => 'Licence',
            'telephone' => '+224620000000']);
        Storage::disk('local')->put('cvs/fanta.pdf', '%PDF-1.4 test');
        $this->candidature = Candidature::create(['user_id' => $this->candidat->id, 'offre_id' => $offreId, 'status' => 'en_attente', 'cv' => 'cvs/fanta.pdf']);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function lien(): string
    {
        $url = $this->comme($this->patron)->postJson("/api/entreprise/me/mandats/{$this->mandat->id}/lien-client")->assertCreated()->json('url');
        $this->app['auth']->forgetGuards();
        return substr($url, strrpos($url, '/') + 1);
    }

    public function test_aucun_profil_montre_sans_accord(): void
    {
        $base = "/api/entreprise/me/mandats/{$this->mandat->id}";
        $this->comme($this->patron)->getJson($base)->assertOk()
            ->assertJsonPath('candidatures_disponibles.0.id', $this->candidature->id)->assertJsonPath('lien_client.actif', false);
        $pid = $this->postJson("{$base}/presentations", ['candidature_id' => $this->candidature->id, 'note' => 'Très bon contact client'])
            ->assertCreated()->assertJsonPath('presentation.statut', 'en_attente_accord')->json('presentation.id');
        $this->postJson("{$base}/presentations", ['candidature_id' => $this->candidature->id])->assertStatus(422);
        $this->getJson($base)->assertJsonPath('presentations.0.id', $pid)->assertJsonCount(0, 'candidatures_disponibles');

        $jeton = $this->lien();
        $this->getJson("/api/public/mandat-client/{$jeton}")->assertOk()->assertJsonPath('client', 'Banque du Golfe')
            ->assertJsonCount(0, 'presentations')->assertDontSee('Fanta');
        $this->getJson("/api/public/mandat-client/{$jeton}/presentations/{$pid}/cv")->assertNotFound();
        $this->putJson("/api/public/mandat-client/{$jeton}/presentations/{$pid}", ['decision' => 'retenu'])->assertNotFound();

        // La personne candidate voit la demande et refuse
        $this->comme($this->candidat)->getJson('/api/presentations')->assertOk()->assertJsonPath('presentations.0.cabinet', 'Cabinet Kaloum RH')
            ->assertJsonPath('presentations.0.client', 'Banque du Golfe');
        $this->putJson("/api/presentations/{$pid}", ['accord' => false])->assertOk();
        $this->assertSame(Presentation::ACCORD_REFUSE, Presentation::find($pid)->statut);
        // Le cabinet ne peut pas la remettre
        $this->comme($this->patron)->postJson("{$base}/presentations", ['candidature_id' => $this->candidature->id])->assertStatus(422);
    }

    public function test_accord_puis_avis_du_client_sans_contacts(): void
    {
        $base = "/api/entreprise/me/mandats/{$this->mandat->id}";
        $pid = $this->comme($this->patron)->postJson("{$base}/presentations", ['candidature_id' => $this->candidature->id, 'note' => 'Très bon contact client'])
            ->assertCreated()->json('presentation.id');
        $this->comme($this->candidat)->putJson("/api/presentations/{$pid}", ['accord' => true])->assertOk()->assertJsonPath('presentation.statut', 'presente');

        $jeton = $this->lien();
        $this->getJson("/api/public/mandat-client/{$jeton}")->assertOk()
            ->assertJsonPath('presentations.0.candidat', 'Fanta Camara')->assertJsonPath('presentations.0.note_cabinet', 'Très bon contact client')
            ->assertJsonMissingPath('presentations.0.a_cv')->assertDontSee('fanta@candidat.test')->assertDontSee('620000000');
        // Le CV (avec les coordonnées) n'est jamais téléchargeable par le client
        $this->get("/api/public/mandat-client/{$jeton}/presentations/{$pid}/cv")->assertNotFound();
        $this->putJson("/api/public/mandat-client/{$jeton}/presentations/{$pid}", ['decision' => 'autre'])->assertStatus(422);
        $this->putJson("/api/public/mandat-client/{$jeton}/presentations/{$pid}", ['decision' => 'retenu', 'avis' => 'À rencontrer mardi'])
            ->assertOk()->assertJsonPath('presentation.statut', 'retenu');
        $this->comme($this->patron)->getJson($base)->assertJsonPath('presentations.0.statut', 'retenu')
            ->assertJsonPath('presentations.0.avis_client', 'À rencontrer mardi');

        // La personne retire son accord : le client ne la voit plus
        $this->comme($this->candidat)->putJson("/api/presentations/{$pid}", ['accord' => false])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/mandat-client/{$jeton}")->assertJsonCount(0, 'presentations');
    }

    public function test_lien_client_desactive_ou_mandat_clos(): void
    {
        $jeton = $this->lien();
        $this->getJson("/api/public/mandat-client/{$jeton}")->assertOk();
        // Un nouveau lien remplace l'ancien
        $nouveau = $this->lien();
        $this->getJson("/api/public/mandat-client/{$jeton}")->assertNotFound();
        $this->getJson("/api/public/mandat-client/{$nouveau}")->assertOk();
        // Mandat pourvu : le lien ne marche plus
        $this->mandat->forceFill(['statut' => 'pourvu'])->save();
        $this->getJson("/api/public/mandat-client/{$nouveau}")->assertNotFound();
        $this->mandat->forceFill(['statut' => 'ouvert'])->save();
        $this->comme($this->patron)->deleteJson("/api/entreprise/me/mandats/{$this->mandat->id}/lien-client")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/mandat-client/{$nouveau}")->assertNotFound();
    }

    public function test_seules_les_candidatures_du_mandat(): void
    {
        $autre = User::create(['email' => 'autre@cabinet.test', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $e = Entreprise::create(['user_id' => $autre->id, 'nom_entreprise' => 'Autre cabinet', 'secteur_activite' => 'RH', 'contact' => 'Alpha', 'statut' => 'valider']);
        $e->cabinet = true;
        $e->save();
        $c2 = BureauClient::forceCreate(['entreprise_id' => $e->id, 'nom' => 'Client B', 'type' => 'entreprise']);
        $m2 = Mandat::forceCreate(['entreprise_id' => $e->id, 'numero' => 1, 'client_id' => $c2->id, 'poste' => 'Comptable']);
        $this->comme($autre)->postJson("/api/entreprise/me/mandats/{$m2->id}/presentations", ['candidature_id' => $this->candidature->id])->assertStatus(422);
        $this->comme($autre)->deleteJson("/api/entreprise/me/mandats/{$this->mandat->id}/lien-client")->assertNotFound();
        // Une autre personne candidate ne voit pas la demande
        $pid = $this->comme($this->patron)->postJson("/api/entreprise/me/mandats/{$this->mandat->id}/presentations", ['candidature_id' => $this->candidature->id])
            ->json('presentation.id');
        $intrus = User::create(['email' => 'intrus@candidat.test', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        $this->comme($intrus)->getJson('/api/presentations')->assertJsonCount(0, 'presentations');
        $this->putJson("/api/presentations/{$pid}", ['accord' => true])->assertNotFound();
        // Candidature refusée : on ne peut plus la présenter
        $this->candidature->update(['status' => 'refusee']);
        $this->comme($this->patron)->deleteJson("/api/entreprise/me/mandats/{$this->mandat->id}/presentations/{$pid}")->assertOk();
        $this->postJson("/api/entreprise/me/mandats/{$this->mandat->id}/presentations", ['candidature_id' => $this->candidature->id])->assertStatus(422);
    }
}
