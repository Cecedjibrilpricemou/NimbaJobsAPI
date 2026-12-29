<?php

namespace Tests\Feature;

use App\Models\LotIa;
use App\Models\OffreImportee;
use App\Models\SourceOffre;
use App\Models\User;
use App\Services\CollecteIa;
use App\Services\CollecteOffres;
use App\Services\Ia\LecteurIa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\FauxLecteurIa;
use Tests\TestCase;

/** Collecte automatique (I2.2) : annonces des flux RSS traduites et résumées par l'IA. */
class CollecteTraductionTest extends TestCase
{
    use RefreshDatabase;

    private const FLUX = 'https://reliefweb.int/jobs/rss.xml?advanced-search=%28C211%29';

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

    private function flux(string ...$items): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><rss version="2.0"><channel><title>ReliefWeb</title>' . implode('', $items) . '</channel></rss>';
    }

    private function fauxFlux(string ...$items): void
    {
        Http::fake(['reliefweb.int/robots.txt' => Http::response(''), 'reliefweb.int/jobs/*' => Http::response($this->flux(...$items))]);
    }

    private function source(array $champs = []): SourceOffre
    {
        return SourceOffre::create([...['nom' => 'ReliefWeb (ONU) - Sierra Leone', 'url' => self::FLUX, 'type_offre' => 'emploi', 'pays' => 'Sierra Leone'], ...$champs]);
    }

    private const ANGLAIS = 'The WASH officer will coordinate the activities of the project and report to the head of the office. You are expected to work with partners.';
    private const FRANCAIS = "Le chargé de projet coordonne les activités du bureau et travaille avec les partenaires dans la région pour la mise en œuvre des actions.";

    public function test_detection_du_francais(): void
    {
        $this->assertFalse(CollecteOffres::enFrancais(self::ANGLAIS));
        $this->assertTrue(CollecteOffres::enFrancais(self::FRANCAIS));
    }

    public function test_seules_les_annonces_pas_en_francais_sont_a_traduire(): void
    {
        Http::fake([
            'reliefweb.int/robots.txt' => Http::response(''),
            self::FLUX . '&x=1' => Http::response($this->flux($this->item('Field Officer', 'https://reliefweb.int/job/3/field-officer', self::ANGLAIS))),
            'reliefweb.int/jobs/*' => Http::response($this->flux(
                $this->item('WASH Officer', 'https://reliefweb.int/job/1/wash-officer', self::ANGLAIS),
                $this->item('Chargé de projet', 'https://reliefweb.int/job/2/charge-de-projet', self::FRANCAIS),
            )),
        ]);
        $source = $this->source();
        $this->ia->cle = false;
        CollecteOffres::source($source);

        $anglaise = OffreImportee::where('titre', 'WASH Officer')->firstOrFail();
        $this->assertSame(OffreImportee::TRADUCTION_A_FAIRE, $anglaise->traduction);
        $this->assertStringContainsString('WASH officer will coordinate', $anglaise->texte_source);
        $this->assertNull(OffreImportee::where('titre', 'Chargé de projet')->firstOrFail()->traduction);

        // Sans clé : rien n'est envoyé, l'annonce reste à traduire
        $this->assertSame(0, app(CollecteIa::class)->envoyerTraductions());
        $this->assertSame(OffreImportee::TRADUCTION_A_FAIRE, $anglaise->fresh()->traduction);

        // Le texte complet ne sort pas dans l'API
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/offres-importees')->assertOk()
            ->assertJsonPath('data.1.traduction', 'a_faire')->assertJsonMissingPath('data.1.texte_source');

        // Source sans traduction
        $autre = $this->source(['nom' => 'Sans traduction', 'url' => self::FLUX . '&x=1', 'traduire' => false]);
        CollecteOffres::source($autre);
        $this->assertNull(OffreImportee::where('titre', 'Field Officer')->firstOrFail()->traduction);
    }

    public function test_traduction_complete_l_annonce_sans_toucher_aux_decisions(): void
    {
        $this->fauxFlux(
            $this->item('WASH Officer', 'https://reliefweb.int/job/1/wash-officer', self::ANGLAIS),
            $this->item('Driver', 'https://reliefweb.int/job/2/driver', self::ANGLAIS . ' Driving licence required.'),
            $this->item('Logistics Assistant', 'https://reliefweb.int/job/3/logistics', self::ANGLAIS . ' Stock management.'),
        );
        $source = $this->source();
        CollecteOffres::source($source);
        $wash = OffreImportee::where('titre', 'WASH Officer')->firstOrFail();
        $chauffeur = OffreImportee::where('titre', 'Driver')->firstOrFail();
        $logistique = OffreImportee::where('titre', 'Logistics Assistant')->firstOrFail();

        $this->assertSame(3, app(CollecteIa::class)->envoyerTraductions());
        $demandes = $this->ia->envois['lot_1'];
        $this->assertStringContainsString('WASH officer will coordinate', $demandes["traduction-{$wash->id}"]['texte']);
        $this->assertSame('traduction', LotIa::first()->etape);
        $this->assertSame(OffreImportee::TRADUCTION_EN_COURS, $wash->fresh()->traduction);
        // Déjà envoyée : pas de second envoi
        $this->assertSame(0, app(CollecteIa::class)->envoyerTraductions());

        // L'admin rejette une annonce avant la réponse de l'IA
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/offres-importees/{$chauffeur->id}/rejeter")->assertOk();

        $this->ia->reponses["traduction-{$wash->id}"] = ['ok', ['est_une_annonce' => true, 'titre' => 'Chargé(e) WASH', 'organisme' => 'UNICEF',
            'type' => 'emploi', 'pays' => 'Atlantis', 'ville' => 'Freetown', 'date_limite' => '2027-02-15',
            'resume' => 'Coordonner les activités eau et assainissement du projet.', 'couverture' => []]];
        $this->ia->reponses["traduction-{$chauffeur->id}"] = ['ok', ['est_une_annonce' => true, 'titre' => 'Chauffeur', 'organisme' => null,
            'type' => 'emploi', 'pays' => null, 'ville' => null, 'date_limite' => null, 'resume' => 'Conduire.', 'couverture' => []]];
        $this->ia->reponses["traduction-{$logistique->id}"] = ['schema', null];
        app(CollecteIa::class)->suivre();

        $wash->refresh();
        $this->assertSame('Chargé(e) WASH', $wash->titre);
        $this->assertSame('Coordonner les activités eau et assainissement du projet.', $wash->resume);
        $this->assertSame('Sierra Leone', $wash->pays); // pays inventé : on garde celui du flux
        $this->assertSame('Freetown', $wash->location);
        $this->assertSame(OffreImportee::TRADUCTION_FAITE, $wash->traduction);
        $this->assertNull($wash->texte_source);
        $this->assertSame(OffreImportee::A_VALIDER, $wash->statut); // toujours à valider

        $chauffeur->refresh();
        $this->assertSame('Driver', $chauffeur->titre); // déjà rejetée : rien ne change
        $this->assertSame(OffreImportee::REJETEE, $chauffeur->statut);

        $logistique->refresh();
        $this->assertSame('Logistics Assistant', $logistique->titre); // réponse écartée : l'annonce reste en anglais
        $this->assertSame(OffreImportee::TRADUCTION_ECHEC, $logistique->traduction);
    }

    public function test_lire_maintenant_envoie_les_traductions_et_option_par_source(): void
    {
        $this->fauxFlux($this->item('WASH Officer', 'https://reliefweb.int/job/1/wash-officer', self::ANGLAIS));
        $id = $this->actingAs($this->admin, 'api')->postJson('/api/admin/sources-offres', ['nom' => 'ReliefWeb', 'url' => self::FLUX, 'type_offre' => 'emploi'])
            ->assertCreated()->json('source.id');
        $this->assertTrue(SourceOffre::find($id)->traduire); // activée par défaut

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/sources-offres/{$id}/collecter")->assertOk();
        $this->assertCount(1, $this->ia->envois);
        $this->assertSame(OffreImportee::TRADUCTION_EN_COURS, OffreImportee::first()->traduction);

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/sources-offres/{$id}", ['nom' => 'ReliefWeb', 'url' => self::FLUX, 'type_offre' => 'emploi', 'traduire' => false])
            ->assertOk();
        $this->assertFalse(SourceOffre::find($id)->traduire);
    }
}
