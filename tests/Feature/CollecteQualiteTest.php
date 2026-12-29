<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\Offre;
use App\Models\OffreImportee;
use App\Models\SourceOffre;
use App\Models\User;
use App\Services\CollecteIa;
use App\Services\CollecteOffres;
use App\Services\Ia\LecteurIa;
use App\Services\QualiteCollecte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\FauxLecteurIa;
use Tests\TestCase;

/** Collecte automatique (I3) : liens morts, publication automatique, statistiques, résumé du matin. */
class CollecteQualiteTest extends TestCase
{
    use RefreshDatabase;

    private const FLUX = 'https://reliefweb.int/jobs/rss.xml?advanced-search=%28C211%29';
    private const FRANCAIS = "Le chargé de projet coordonne les activités du bureau et travaille avec les partenaires dans la région pour la mise en œuvre des actions.";
    private const ANGLAIS = 'The officer will coordinate the activities of the project and report to the head of the office. You are expected to work with partners.';

    private User $admin;
    private FauxLecteurIa $ia;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        $this->admin = User::create(['email' => 'admin@exemple.com', 'password' => Str::random(16), 'role' => 'admin']);
        $this->ia = new FauxLecteurIa();
        $this->app->instance(LecteurIa::class, $this->ia);
    }

    private function item(string $titre, string $lien, string $texte): string
    {
        $html = '<div class="tag country">Country: Sierra Leone</div><div class="tag source">Organization: UNICEF</div>'
            . '<div class="date closing">Closing date: 15 Feb 2027</div><p>' . $texte . '</p>';

        return '<item><title>' . htmlspecialchars($titre) . '</title><link>' . $lien . '</link><description>' . htmlspecialchars($html) . '</description></item>';
    }

    private function fauxSites(array $flux, array $liens = []): void
    {
        Http::fake([
            'reliefweb.int/robots.txt' => Http::response(''),
            ...$liens,
            'reliefweb.int/jobs/*' => Http::response('<?xml version="1.0" encoding="utf-8"?><rss version="2.0"><channel><title>ReliefWeb</title>'
                . implode('', $flux) . '</channel></rss>'),
        ]);
    }

    private function source(array $champs = []): SourceOffre
    {
        return SourceOffre::create([...['nom' => 'ReliefWeb (ONU) - Sierra Leone', 'url' => self::FLUX, 'type_offre' => 'emploi', 'pays' => 'Sierra Leone'], ...$champs]);
    }

    public function test_publication_automatique_seulement_si_complete_et_sure(): void
    {
        $this->fauxSites([
            $this->item('Chargé de projet', 'https://reliefweb.int/job/1/charge', self::FRANCAIS),
            $this->item('Assistant administratif', 'https://reliefweb.int/job/2/assistant', self::FRANCAIS . ' Des frais de dossier sont demandés.'),
            $this->item('Logistics Officer', 'https://reliefweb.int/job/3/logistics', self::ANGLAIS),
        ], [
            self::FLUX . '&x=1' => Http::response('<?xml version="1.0"?><rss version="2.0"><channel>'
                . $this->item('Comptable', 'https://reliefweb.int/job/4/comptable', self::FRANCAIS) . '</channel></rss>'),
        ]);
        $source = $this->source(['publier_auto' => true]);
        CollecteOffres::source($source);

        $publiee = OffreImportee::where('titre', 'Chargé de projet')->firstOrFail();
        $this->assertSame(OffreImportee::PUBLIEE, $publiee->statut);
        $this->assertTrue($publiee->publiee_auto);
        $this->assertTrue(Offre::find($publiee->offre_id)->estVisible());

        // Mot d'arnaque : elle attend l'admin
        $this->assertSame(OffreImportee::A_VALIDER, OffreImportee::where('titre', 'Assistant administratif')->firstOrFail()->statut);

        // Pas en français : publiée seulement une fois traduite
        $anglaise = OffreImportee::where('titre', 'Logistics Officer')->firstOrFail();
        $this->assertSame(OffreImportee::A_VALIDER, $anglaise->statut);
        app(CollecteIa::class)->envoyerTraductions();
        $this->ia->reponses["traduction-{$anglaise->id}"] = ['ok', ['est_une_annonce' => true, 'titre' => 'Chargé(e) de logistique', 'organisme' => 'UNICEF',
            'type' => 'emploi', 'pays' => 'Sierra Leone', 'ville' => 'Freetown', 'date_limite' => '2027-02-15',
            'resume' => 'Gérer les stocks et les livraisons du projet.', 'couverture' => []]];
        app(CollecteIa::class)->suivre();
        $anglaise->refresh();
        $this->assertSame(OffreImportee::PUBLIEE, $anglaise->statut);
        $this->assertSame('Chargé(e) de logistique', Offre::find($anglaise->offre_id)->titre);

        // Source sans l'option : tout attend l'admin
        $autre = $this->source(['nom' => 'Autre', 'url' => self::FLUX . '&x=1']);
        CollecteOffres::source($autre);
        $this->assertSame(OffreImportee::A_VALIDER, OffreImportee::where('titre', 'Comptable')->firstOrFail()->statut);

        // Liste « Publiées » : le badge vient de publiee_auto
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/offres-importees?statut=publiee')->assertOk()
            ->assertJsonPath('data.0.publiee_auto', true);
    }

    public function test_retirer_puis_remettre_en_ligne(): void
    {
        $this->fauxSites([$this->item('Chargé de projet', 'https://reliefweb.int/job/1/charge', self::FRANCAIS)]);
        $source = $this->source(['publier_auto' => true]);
        CollecteOffres::source($source);
        $annonce = OffreImportee::firstOrFail();

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres-importees/{$annonce->id}/retirer")->assertOk();
        $offre = Offre::find($annonce->offre_id);
        $this->assertSame(Offre::MODERATION_RETIREE, $offre->moderation);
        $this->assertSame(OffreImportee::REJETEE, $annonce->fresh()->statut);
        $this->getJson("/api/public/offres/{$offre->id}")->assertNotFound();

        // Pas réimportée à la collecte suivante, ni effacée par la purge des rejets
        CollecteOffres::source($source);
        $this->assertSame(1, OffreImportee::count());
        $this->travel(31)->days();
        $this->artisan('offres:purger-rejetees')->assertSuccessful();
        $this->assertSame(1, OffreImportee::count());

        $this->actingAs($this->admin, 'api')->getJson('/api/admin/offres-collectees/retirees')->assertOk()
            ->assertJsonPath('data.0.id', $offre->id)->assertJsonPath('data.0.raison', 'admin')
            ->assertJsonPath('data.0.source.nom', $source->nom);

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres-collectees/{$offre->id}/remettre")->assertOk();
        $this->assertSame(Offre::MODERATION_PUBLIEE, $offre->fresh()->moderation);
        $this->assertSame(OffreImportee::PUBLIEE, $annonce->fresh()->statut);
        $this->getJson("/api/public/offres/{$offre->id}")->assertOk()->assertJsonMissingPath('retrait_collecte');

        // Réservé à l'admin
        $etudiant = User::create(['email' => 'etudiant@exemple.com', 'password' => Str::random(16), 'role' => 'etudiant', 'email_verified_at' => now()]);
        $this->actingAs($etudiant, 'api')->getJson('/api/admin/offres-collectees/retirees')->assertForbidden();
    }

    public function test_lien_mort_deux_nuits_de_suite(): void
    {
        $this->fauxSites([
            $this->item('Poste A', 'https://reliefweb.int/job/1/a', self::FRANCAIS),
            $this->item('Poste B', 'https://reliefweb.int/job/2/b', self::FRANCAIS . ' Poste basé à Bo.'),
            $this->item('Poste C', 'https://reliefweb.int/job/3/c', self::FRANCAIS . ' Poste basé à Kenema.'),
        ], [
            'reliefweb.int/job/1/a' => Http::response('', 404),
            'reliefweb.int/job/2/b' => Http::response('', 503),
            'reliefweb.int/job/3/c' => Http::sequence()->push('', 405)->push('<html>ok</html>', 200)->push('', 405)->push('<html>ok</html>', 200),
        ]);
        CollecteOffres::source($this->source(['publier_auto' => true]));
        $this->assertSame(3, Offre::count());
        [$a, $b, $c] = Offre::orderBy('id')->get()->all();

        $this->assertSame(0, QualiteCollecte::verifierLiens());
        $this->assertNotNull($a->fresh()->lien_mort_le);
        $this->assertNull($b->fresh()->lien_mort_le); // panne : rien
        $this->assertNull($c->fresh()->lien_mort_le); // HEAD refusé, GET répond
        // Déjà vérifiées aujourd'hui
        $this->assertSame(0, QualiteCollecte::verifierLiens());

        $this->travel(1)->days();
        $this->assertSame(1, QualiteCollecte::verifierLiens());
        $this->assertSame(Offre::MODERATION_RETIREE, $a->fresh()->moderation);
        $this->assertSame(QualiteCollecte::LIEN_MORT, $a->fresh()->retrait_collecte);
        $this->assertSame(Offre::MODERATION_PUBLIEE, $b->fresh()->moderation); // une panne ne retire jamais
        $this->assertSame(Offre::MODERATION_PUBLIEE, $c->fresh()->moderation);

        $this->actingAs($this->admin, 'api')->getJson('/api/admin/sources-offres')->assertOk()
            ->assertJsonPath('sources.0.stats.liens_morts', 1)->assertJsonPath('sources.0.stats.publiees', 3);
    }

    public function test_statistiques_et_alerte_qualite(): void
    {
        $source = $this->source();
        $propre = $this->source(['nom' => 'Propre', 'url' => self::FLUX . '&x=2']);
        foreach (range(1, 21) as $i) {
            OffreImportee::create(['source_offre_id' => $source->id, 'cle' => hash('sha256', "r{$i}"), 'lien' => "https://reliefweb.int/job/r{$i}",
                'titre' => "Rejetée {$i}", 'type' => 'emploi'])->forceFill(['statut' => OffreImportee::REJETEE, 'decide_le' => now()])->save();
        }
        OffreImportee::create(['source_offre_id' => $propre->id, 'cle' => hash('sha256', 'p'), 'lien' => 'https://reliefweb.int/job/p',
            'titre' => 'Rejetée', 'type' => 'emploi'])->forceFill(['statut' => OffreImportee::REJETEE, 'decide_le' => now()])->save();

        $sources = collect($this->actingAs($this->admin, 'api')->getJson('/api/admin/sources-offres')->assertOk()->json('sources'))->keyBy('id');
        $this->assertSame(21, $sources[$source->id]['stats']['rejetees']);
        $this->assertSame(21, $sources[$source->id]['stats']['lues']);
        $this->assertTrue($sources[$source->id]['stats']['alerte_rejets']);
        $this->assertFalse($sources[$propre->id]['stats']['alerte_rejets']); // moins de 20 décisions
    }

    public function test_resume_du_matin_seulement_s_il_y_a_du_nouveau(): void
    {
        $this->assertFalse(QualiteCollecte::envoyerResume());
        Mail::assertNothingQueued();

        $this->fauxSites([$this->item('Chargé de projet', 'https://reliefweb.int/job/1/charge', self::FRANCAIS)]);
        CollecteOffres::source($this->source());
        $this->assertTrue(QualiteCollecte::envoyerResume());
        Mail::assertQueued(EmailSimple::class, fn (EmailSimple $m) => $m->hasTo('admin@exemple.com')
            && str_contains(implode(' ', $m->lignes), '1 annonce(s) attendent votre validation'));

        // Coupé depuis les réglages
        $this->actingAs($this->admin, 'api')->putJson('/api/admin/collecte-ia', ['modele' => 'claude-opus-5-6', 'limite_jour' => 100, 'budget_mois' => 5, 'resume_email' => false])
            ->assertOk()->assertJson(['resume_email' => false]);
        $this->assertFalse(QualiteCollecte::envoyerResume());
    }
}
