<?php

namespace Tests\Feature;

use App\Models\BureauClient;
use App\Models\Entreprise;
use App\Models\Mandat;
use App\Models\User;
use App\Services\Membres;
use App\Services\Premium;
use App\Support\ParametresSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot C4 « Cabinets » : tableau de bord du cabinet et Pass Cabinet. */
class CabinetTableauFormuleTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $admin;
    private Entreprise $cabinet;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['app.admin_email' => 'admin@exemple.com']);
        $this->patron = User::create(['email' => 'patron@cabinet.test', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin', 'email_verified_at' => now()]);
        $this->cabinet = Entreprise::create(['user_id' => $this->patron->id, 'nom_entreprise' => 'Cabinet Kaloum RH', 'secteur_activite' => 'Ressources humaines',
            'contact' => 'Mariama Bah', 'statut' => 'valider']);
        ParametresSite::enregistrer(['prix_pro_6' => 600000, 'prix_entreprise_12' => 3000000, 'prix_cabinet_6' => 2000000, 'prix_cabinet_12' => 3500000,
            'credits_par_mois_cabinet' => 10, 'paiement_orange_money' => '+224 620 11 22 33']);
    }

    private function activerCabinet(): void
    {
        $this->cabinet->cabinet = true;
        $this->cabinet->save();
        $this->patron->unsetRelation('entreprise');
    }

    public function test_tableau_du_cabinet(): void
    {
        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/cabinet/tableau')->assertForbidden();
        $this->activerCabinet();
        $client = BureauClient::forceCreate(['entreprise_id' => $this->cabinet->id, 'nom' => 'Banque du Golfe', 'type' => 'entreprise']);
        $autre = BureauClient::forceCreate(['entreprise_id' => $this->cabinet->id, 'nom' => 'ONG Santé', 'type' => 'entreprise']);
        $base = ['entreprise_id' => $this->cabinet->id, 'client_id' => $client->id];
        Mandat::forceCreate($base + ['numero' => 1, 'poste' => 'Caissier', 'date_limite' => today()->subDays(2)]);
        Mandat::forceCreate(['numero' => 2, 'poste' => 'Comptable', 'date_limite' => today()->addDays(5), 'client_id' => $autre->id] + $base);
        Mandat::forceCreate($base + ['numero' => 3, 'poste' => 'Juriste', 'date_limite' => today()->addDays(60)]);
        Mandat::forceCreate($base + ['numero' => 4, 'poste' => 'Chauffeur', 'statut' => 'pourvu', 'cloture_le' => now()->subDays(10)]);
        Mandat::forceCreate($base + ['numero' => 5, 'poste' => 'Agent', 'statut' => 'pourvu', 'cloture_le' => now()->subDays(200)]);

        $this->getJson('/api/entreprise/me/cabinet/tableau')->assertOk()
            ->assertJsonPath('compteurs.mandats_en_cours', 3)->assertJsonPath('compteurs.mandats_en_retard', 1)
            ->assertJsonPath('compteurs.mandats_pourvus_90j', 1)->assertJsonPath('compteurs.clients_actifs', 2)
            ->assertJsonPath('compteurs.accords_en_attente', 0)
            ->assertJsonCount(2, 'echeances')->assertJsonPath('echeances.0.reference', 'M-1')->assertJsonPath('echeances.1.reference', 'M-2')
            ->assertJsonPath('echeances.0.en_retard', true);
    }

    public function test_pass_cabinet_reserve_aux_comptes_cabinet(): void
    {
        // Pas sur le site public
        $public = $this->getJson('/api/public/tarifs')->assertOk();
        $this->assertNotContains('cabinet', array_column($public->json('formules'), 'formule'));
        $this->assertNotContains('cabinet', array_column($public->json('pass'), 'formule'));

        // Entreprise classique : ni vu, ni demandé
        $etat = $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/abonnement')->assertOk();
        $this->assertNotContains('cabinet', array_column($etat->json('tarifs.pass'), 'formule'));
        $this->postJson('/api/entreprise/me/demandes', ['objet' => 'pass', 'formule' => 'cabinet', 'duree_mois' => 6])->assertStatus(422);

        // Compte cabinet : vu et demandé, puis validé par l'admin
        $this->activerCabinet();
        $etat = $this->getJson('/api/entreprise/me/abonnement')->assertOk();
        $pass = collect($etat->json('tarifs.pass'))->firstWhere('formule', 'cabinet');
        $this->assertSame(2000000, $pass['prix']);
        $this->assertSame(60, $pass['credits_inclus']);
        $id = $this->postJson('/api/entreprise/me/demandes', ['objet' => 'pass', 'formule' => 'cabinet', 'duree_mois' => 6])->assertCreated()->json('demande.id');
        $this->postJson("/api/entreprise/me/demandes/{$id}/paiement", ['operateur' => 'orange', 'numero_transaction' => 'OM12345'])->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/demandes/{$id}/valider")->assertOk();

        $this->cabinet->refresh();
        $this->assertSame('cabinet', Premium::formule($this->cabinet));
        $this->assertSame(Membres::LIMITES['cabinet'], Membres::limite($this->cabinet));
        $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/abonnement')->assertJsonPath('formule', 'cabinet')
            ->assertJsonPath('credits.solde', 60);
    }
}
