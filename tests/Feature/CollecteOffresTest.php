<?php

namespace Tests\Feature;

use App\Models\Offre;
use App\Models\OffreImportee;
use App\Models\SourceOffre;
use App\Models\User;
use App\Services\CollecteOffres;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Collecte automatique (I1) : sources officielles, flux RSS, annonces à valider, publication. */
class CollecteOffresTest extends TestCase
{
    use RefreshDatabase;

    private const FLUX = 'https://reliefweb.int/jobs/rss.xml?advanced-search=%28C110%29';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin']);
    }

    private function item(string $titre, string $lien, string $pays, string $organisme, ?string $cloture, string $texte): string
    {
        $html = '<div class="tag country">Country: ' . $pays . '</div><div class="tag source">Organization: ' . $organisme . '</div>'
            . ($cloture ? '<div class="date closing">Closing date: ' . $cloture . '</div>' : '') . '<p>' . $texte . '</p>';

        return '<item><title>' . htmlspecialchars($titre) . '</title><link>' . $lien . '</link><description>' . htmlspecialchars($html) . '</description></item>';
    }

    private function flux(string ...$items): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><rss version="2.0"><channel><title>ReliefWeb - Guinea Jobs</title>' . implode('', $items) . '</channel></rss>';
    }

    private function source(array $champs = []): SourceOffre
    {
        return SourceOffre::create([...['nom' => 'ReliefWeb (ONU) - Guinée', 'url' => self::FLUX, 'type_offre' => 'emploi', 'pays' => 'Guinée'], ...$champs]);
    }

    public function test_lit_le_flux_et_met_les_annonces_a_valider(): void
    {
        $long = str_repeat('Coordonner les activités du projet avec les partenaires locaux. ', 20);
        Http::fake([
            'reliefweb.int/robots.txt' => Http::response("User-agent: *\nDisallow: /admin/\nDisallow: /search/"),
            'reliefweb.int/jobs/*' => Http::response($this->flux(
                $this->item('Chargé de projet WASH', 'https://reliefweb.int/job/1/charge-projet', 'Guinea', 'UNICEF', now()->addDays(10)->format('j M Y'), $long),
                $this->item('Stagiaire en communication', 'https://reliefweb.int/job/2/stagiaire', 'Sierra Leone, Guinea', 'Plan International', null, 'Appui à la communication.'),
                $this->item('Consultant évaluation', 'https://reliefweb.int/job/3/consultant', 'Guinea', 'PNUD', now()->addDays(5)->format('j M Y'), 'Évaluation finale.'),
                // Date limite passée : ignorée
                $this->item('Ancien poste', 'https://reliefweb.int/job/4/ancien', 'Guinea', 'OMS', now()->subDay()->format('j M Y'), 'Fermé.'),
                // Demande d'argent : gardée, mais marquée suspecte
                $this->item('Agent de terrain', 'https://reliefweb.int/job/5/agent', 'Guinea', 'ONG Exemple', null, 'Des frais de dossier sont demandés.'),
                // Lien non https : ignoré
                $this->item('Poste http', 'http://exemple.org/poste', 'Guinea', 'ONG', null, 'Texte.'),
            )),
        ]);
        $source = $this->source();

        $this->assertSame([$source->id => 4], CollecteOffres::toutes());

        $wash = OffreImportee::where('titre', 'Chargé de projet WASH')->first();
        $this->assertSame('UNICEF', $wash->organisme);
        $this->assertSame('Guinée', $wash->pays);
        $this->assertSame('emploi', $wash->type);
        $this->assertSame(now()->addDays(10)->toDateString(), $wash->date_limite->toDateString());
        $this->assertLessThanOrEqual(CollecteOffres::LONGUEUR_RESUME + 1, mb_strlen($wash->resume));
        $this->assertStringEndsWith('…', $wash->resume);
        $this->assertSame(OffreImportee::A_VALIDER, $wash->statut);

        $stage = OffreImportee::where('lien', 'https://reliefweb.int/job/2/stagiaire')->first();
        $this->assertSame('stage', $stage->type);
        $this->assertSame('Sierra Leone', $stage->pays);
        $this->assertNull($stage->date_limite);
        $this->assertSame('freelance', OffreImportee::where('organisme', 'PNUD')->value('type'));
        $this->assertNotEmpty(OffreImportee::where('organisme', 'ONG Exemple')->first()->signaux);
        $this->assertNull($wash->signaux);

        // Rien n'est publié sans l'admin
        $this->assertSame(0, Offre::count());
        $source->refresh();
        $this->assertSame(4, $source->dernieres_nouvelles);
        $this->assertNull($source->derniere_erreur);

        // Seconde nuit : aucune annonce en double
        $this->assertSame([$source->id => 0], CollecteOffres::toutes());
        $this->assertSame(4, OffreImportee::count());
        Http::assertSent(fn ($r) => str_starts_with($r->header('User-Agent')[0] ?? '', 'NimbaJobsBot/'));
    }

    public function test_respecte_robots_txt_et_garde_l_erreur(): void
    {
        Http::fake([
            'reliefweb.int/robots.txt' => Http::response("User-agent: Googlebot\nDisallow:\n\nUser-agent: *\nDisallow: /jobs/"),
            'reliefweb.int/jobs/*' => Http::response($this->flux($this->item('Poste', 'https://reliefweb.int/job/9/poste', 'Guinea', 'UNICEF', null, 'Texte.'))),
        ]);
        $source = $this->source();

        $this->assertSame(0, CollecteOffres::source($source));
        $this->assertStringContainsString('robots.txt', $source->refresh()->derniere_erreur);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/jobs/rss.xml'));

        // Groupe à notre nom : il remplace « * »
        $this->assertSame([], CollecteOffres::interditsRobots("User-agent: *\nDisallow: /\n\nUser-agent: NimbaJobsBot\nDisallow:"));
        $this->assertSame(['/'], CollecteOffres::interditsRobots("User-agent: *\nDisallow: /"));
    }

    public function test_flux_illisible_ou_site_en_panne(): void
    {
        Http::fake([
            'reliefweb.int/robots.txt' => Http::response('', 404),
            'reliefweb.int/jobs/*' => Http::sequence()->push('<html>pas un flux</html>')->push('', 503),
        ]);
        $source = $this->source();

        $this->assertSame(0, CollecteOffres::source($source));
        $this->assertSame("Ce n'est pas un flux RSS lisible.", $source->refresh()->derniere_erreur);
        $this->assertSame(0, CollecteOffres::source($source));
        $this->assertSame('Le site a répondu 503.', $source->refresh()->derniere_erreur);
    }

    public function test_limite_par_source(): void
    {
        $items = [];
        for ($i = 1; $i <= CollecteOffres::PAR_SOURCE + 5; $i++) {
            $items[] = $this->item("Poste {$i}", "https://reliefweb.int/job/{$i}/poste", 'Guinea', 'UNICEF', null, 'Texte.');
        }
        Http::fake(['reliefweb.int/robots.txt' => Http::response(''), 'reliefweb.int/jobs/*' => Http::response($this->flux(...$items))]);
        $source = $this->source();

        $this->assertSame(CollecteOffres::PAR_SOURCE, CollecteOffres::source($source));
        $this->assertSame(CollecteOffres::PAR_SOURCE, OffreImportee::count());
    }

    public function test_sources_reservees_a_l_admin_et_sites_d_emploi_refuses(): void
    {
        $etudiant = User::create(['email' => 'awa@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        $this->getJson('/api/admin/sources-offres')->assertUnauthorized();
        $this->actingAs($etudiant, 'api')->getJson('/api/admin/sources-offres')->assertForbidden();

        $this->actingAs($this->admin, 'api')->postJson('/api/admin/sources-offres', ['nom' => 'LinkedIn', 'url' => 'https://www.linkedin.com/jobs/rss', 'type_offre' => 'emploi'])
            ->assertStatus(422)->assertJsonPath('errors.url.0', 'Site non autorisé.');
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/sources-offres', ['nom' => 'Local', 'url' => 'https://127.0.0.1/flux', 'type_offre' => 'emploi'])
            ->assertStatus(422);
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/sources-offres', ['nom' => 'HTTP', 'url' => 'http://reliefweb.int/jobs/rss.xml', 'type_offre' => 'emploi'])
            ->assertStatus(422)->assertJsonValidationErrors('url');
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/sources-offres', ['nom' => 'ReliefWeb', 'url' => self::FLUX, 'type_offre' => 'emploi', 'pays' => 'Paris'])
            ->assertStatus(422)->assertJsonValidationErrors('pays');

        $id = $this->actingAs($this->admin, 'api')->postJson('/api/admin/sources-offres', ['nom' => 'ReliefWeb', 'url' => self::FLUX, 'type_offre' => 'emploi', 'pays' => 'Guinée'])
            ->assertCreated()->json('source.id');
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/sources-offres', ['nom' => 'Doublon', 'url' => self::FLUX, 'type_offre' => 'emploi'])
            ->assertStatus(422)->assertJsonValidationErrors('url');
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/sources-offres/{$id}", ['nom' => 'ReliefWeb Guinée', 'url' => self::FLUX, 'type_offre' => 'emploi', 'active' => false])
            ->assertOk()->assertJsonPath('source.active', false);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/sources-offres/{$id}/collecter")->assertStatus(422);
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/sources-offres')->assertOk()
            ->assertJsonPath('sources.0.nom', 'ReliefWeb Guinée')->assertJsonPath('sources.0.a_valider', 0);
    }

    public function test_publier_cree_une_offre_externe_visible_avec_sa_source(): void
    {
        $source = $this->source();
        $annonce = OffreImportee::create(['source_offre_id' => $source->id, 'cle' => hash('sha256', 'a'), 'lien' => 'https://reliefweb.int/job/1/charge-projet',
            'titre' => 'Chargé de projet', 'organisme' => 'UNICEF', 'type' => 'emploi', 'pays' => 'Guinée', 'resume' => 'Coordonner le projet.']);

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres-importees/{$annonce->id}/publier", [
            'titre' => 'Chargé de projet', 'organisme' => 'UNICEF', 'type' => 'emploi', 'pays' => 'Paris', 'resume' => 'x',
        ])->assertStatus(422)->assertJsonValidationErrors('pays');
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres-importees/{$annonce->id}/publier", [
            'titre' => 'Chargé de projet', 'organisme' => 'UNICEF', 'type' => 'emploi', 'pays' => 'Guinée', 'resume' => 'x', 'date_limite' => now()->subDay()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('date_limite');

        $offreId = $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres-importees/{$annonce->id}/publier", [
            'titre' => 'Chargé de projet WASH', 'organisme' => 'UNICEF', 'type' => 'emploi', 'pays' => 'Guinée', 'location' => 'Conakry',
            'resume' => 'Coordonner le projet WASH à Conakry.', 'date_limite' => now()->addDays(12)->toDateString(),
        ])->assertOk()->json('offre_id');

        $offre = Offre::find($offreId);
        $this->assertTrue($offre->estVisible());
        $this->assertTrue($offre->seCandidateAilleurs());
        $this->assertNull($offre->entreprise_id);
        $this->assertSame('https://reliefweb.int/job/1/charge-projet', $offre->lien_candidature);
        $this->assertSame(now()->addDays(12)->toDateString(), $offre->date_fin->toDateString());
        $this->assertStringContainsString('Annonce reprise de ReliefWeb (ONU) - Guinée', $offre->description);
        $this->assertSame(OffreImportee::PUBLIEE, $annonce->refresh()->statut);
        $this->assertSame($offreId, $annonce->offre_id);

        $this->getJson("/api/public/offres/{$offreId}")->assertOk()
            ->assertJsonPath('source_nom', 'ReliefWeb (ONU) - Guinée')->assertJsonPath('organisme', 'UNICEF')->assertJsonMissingPath('source_offre_id');

        // Déjà publiée : plus dans la file
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres-importees/{$annonce->id}/publier", [
            'titre' => 'Autre', 'organisme' => 'UNICEF', 'type' => 'emploi', 'pays' => 'Guinée', 'resume' => 'x',
        ])->assertNotFound();

        // Sans date limite : ouverte 30 jours
        $sansDate = OffreImportee::create(['source_offre_id' => $source->id, 'cle' => hash('sha256', 'b'), 'lien' => 'https://reliefweb.int/job/2/bourse',
            'titre' => 'Bourse de master', 'organisme' => 'Fondation', 'type' => 'bourse', 'pays' => 'Guinée', 'resume' => 'Bourse.']);
        $bourse = $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres-importees/{$sansDate->id}/publier", [
            'titre' => 'Bourse de master', 'organisme' => 'Fondation', 'type' => 'bourse', 'pays' => 'France', 'resume' => 'Bourse de master en France.',
        ])->assertOk()->json('offre_id');
        $this->assertSame(now()->addDays(30)->toDateString(), Offre::find($bourse)->date_fin->toDateString());

        // Supprimer la source : l'offre reste en ligne
        $this->actingAs($this->admin, 'api')->deleteJson("/api/admin/sources-offres/{$source->id}")->assertOk();
        $this->assertTrue(Offre::find($offreId)->estVisible());
        $this->getJson("/api/public/offres/{$offreId}")->assertOk()->assertJsonPath('source_nom', null);
    }

    public function test_rejeter_puis_purger_apres_30_jours(): void
    {
        $source = $this->source();
        $annonce = OffreImportee::create(['source_offre_id' => $source->id, 'cle' => hash('sha256', 'https://reliefweb.int/job/7/poste'),
            'lien' => 'https://reliefweb.int/job/7/poste', 'titre' => 'Poste', 'organisme' => 'UNICEF', 'type' => 'emploi']);

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres-importees/{$annonce->id}/rejeter")->assertOk();
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/offres-importees?statut=rejetee')->assertOk()->assertJsonPath('data.0.id', $annonce->id);
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/offres-importees')->assertOk()->assertJsonCount(0, 'data');

        // Rejetée : pas réimportée
        Http::fake(['reliefweb.int/robots.txt' => Http::response(''),
            'reliefweb.int/jobs/*' => Http::response($this->flux($this->item('Poste', 'https://reliefweb.int/job/7/poste', 'Guinea', 'UNICEF', null, 'Texte.')))]);
        $this->assertSame(0, CollecteOffres::source($source));

        $this->artisan('offres:purger-rejetees')->assertSuccessful();
        $this->assertSame(1, OffreImportee::count());
        $annonce->forceFill(['decide_le' => now()->subDays(31)])->save();
        $this->artisan('offres:purger-rejetees')->assertSuccessful();
        $this->assertSame(0, OffreImportee::count());
    }
}
