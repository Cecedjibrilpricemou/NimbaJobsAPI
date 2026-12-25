<?php

namespace Tests\Feature;

use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\User;
use App\Services\Historique;
use App\Services\Premium;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 5.2 — historique : 90 jours visibles en Gratuit (rien n'est perdu),
 * export CSV avec un Pass (un an au plus), consultation et contrôle de la
 * chaîne par l'admin.
 */
class HistoriqueExportTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private User $admin;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->patron = User::create(['email' => 'rh@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Atelier test', 'secteur_activite' => 'Informatique',
            'contact' => '+224 620 00 00 00', 'statut' => 'valider',
        ]);
    }

    private function noterLe(Carbon $date, string $action, ?string $objet = null, array $details = []): void
    {
        Carbon::setTestNow($date);
        Historique::noter($this->entreprise, $action, $objet, $details, $this->patron);
        Carbon::setTestNow();
    }

    public function test_gratuit_voit_90_jours_puis_tout_avec_un_pass(): void
    {
        $this->noterLe(now()->subDays(100), 'offre_publiee', 'Ancienne offre');
        $this->noterLe(now()->subDays(10), 'offre_publiee', 'Offre récente');

        $r = $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/historique')->assertOk();
        $this->assertSame(['Offre récente'], collect($r->json('lignes'))->pluck('objet')->all());
        $r->assertJson(['limite_jours' => 90, 'lignes_masquees' => 1, 'export_possible' => false]);
        $this->getJson('/api/entreprise/me/historique/export')->assertForbidden()->assertJson(['code' => 'pass_requis']);

        Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Tests');
        $r = $this->actingAs($this->patron, 'api')->getJson('/api/entreprise/me/historique')->assertOk();
        // L'ancienne ligne n'était pas perdue : elle réapparaît avec le pass
        $this->assertContains('Ancienne offre', collect($r->json('lignes'))->pluck('objet')->all());
        $r->assertJson(['limite_jours' => null, 'lignes_masquees' => 0, 'export_possible' => true]);
    }

    public function test_export_csv(): void
    {
        Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Tests');
        $this->noterLe(now()->subDays(3), 'offre_publiee', '=HYPERLINK("http://x")');
        $this->noterLe(now()->subDays(2), 'candidature_refusee', 'Mamadou Bah — Comptable', ['avant' => 'Entretien', 'apres' => 'Refusée']);
        $this->noterLe(now()->subDays(400), 'offre_publiee', 'Trop ancienne');

        $r = $this->actingAs($this->patron, 'api')->get('/api/entreprise/me/historique/export')->assertOk();
        $this->assertStringContainsString('text/csv', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('historique-', $r->headers->get('Content-Disposition'));
        $csv = $r->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFDate;Heure;Personne;Email;Rôle;Action;Objet;Détails", $csv);
        $this->assertStringContainsString('"Candidature refusée";"Mamadou Bah — Comptable";"Entretien → Refusée"', $csv);
        // Une cellule qui ressemble à une formule est neutralisée
        $this->assertStringContainsString('"\'=HYPERLINK(""http://x"")"', $csv);
        $this->assertStringContainsString('Propriétaire', $csv);
        // Par défaut : la dernière année seulement
        $this->assertStringNotContainsString('Trop ancienne', $csv);

        $filtre = $this->get('/api/entreprise/me/historique/export?type=candidatures')->streamedContent();
        $this->assertStringNotContainsString('HYPERLINK', $filtre);
        $this->getJson('/api/entreprise/me/historique/export?du=2025-01-01&au=2026-06-30')->assertStatus(422);
    }

    public function test_export_reserve_a_voir_l_historique(): void
    {
        Premium::offrirPass($this->entreprise, 'pro', 6, $this->admin, 'Tests');
        $this->actingAs($this->patron, 'api')->postJson('/api/entreprise/me/membres', ['email' => 'awa@exemple.com', 'prenom' => 'Awa', 'nom' => 'Diallo', 'role' => 'recruteur'])->assertCreated();
        $membre = \App\Models\Membre::where('email', 'awa@exemple.com')->first();
        $recruteur = User::create(['email' => 'awa@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $membre->update(['user_id' => $recruteur->id, 'statut' => \App\Models\Membre::ACTIF, 'accepte_le' => now()]);

        $this->actingAs($recruteur->fresh(), 'api')->getJson('/api/entreprise/me/historique/export')->assertForbidden()->assertJson(['permission_refusee' => true]);
    }

    public function test_admin_consulte_sans_limite_et_verifie_la_chaine(): void
    {
        $this->noterLe(now()->subDays(200), 'offre_publiee', 'Ancienne offre');
        foreach (['Un', 'Deux', 'Trois'] as $o) {
            Historique::noter($this->entreprise, 'profil_modifie', $o, ['b' => 1, 'a' => 'é'], $this->patron);
        }
        $url = "/api/admin/entreprises/{$this->patron->id}/historique";

        $this->actingAs($this->patron, 'api')->getJson($url)->assertForbidden();
        $this->actingAs($this->admin, 'api')->getJson($url)->assertOk()->assertJsonPath('total', 4)->assertJsonPath('limite_jours', null);
        $this->getJson("{$url}?recherche=deux")->assertJsonPath('total', 1);
        $this->getJson("{$url}/verifier")->assertOk()->assertJson(['intacte' => true, 'lignes_verifiees' => 4, 'premiere_erreur' => null]);

        // Retouche directe en base (déclencheur coupé pour simuler une fraude)
        $deux = HistoriqueActivite::where('objet', 'Deux')->first();
        DB::statement('ALTER TABLE historique_activites DISABLE TRIGGER historique_protege');
        DB::table('historique_activites')->where('id', $deux->id)->update(['objet' => 'Trafiqué']);
        DB::statement('ALTER TABLE historique_activites ENABLE TRIGGER historique_protege');
        $this->getJson("{$url}/verifier")->assertOk()
            ->assertJson(['intacte' => false, 'premiere_erreur' => ['id' => $deux->id, 'raison' => 'Le contenu de cette ligne a été modifié.']]);

        // Ligne supprimée : la suivante ne se raccroche plus
        DB::statement('ALTER TABLE historique_activites DISABLE TRIGGER historique_protege');
        DB::table('historique_activites')->where('id', $deux->id)->delete();
        DB::statement('ALTER TABLE historique_activites ENABLE TRIGGER historique_protege');
        $trois = HistoriqueActivite::where('objet', 'Trois')->first();
        $this->getJson("{$url}/verifier")->assertOk()
            ->assertJson(['intacte' => false, 'premiere_erreur' => ['id' => $trois->id, 'raison' => 'Une ligne manque ou a été déplacée juste avant celle-ci.']]);
    }
}
