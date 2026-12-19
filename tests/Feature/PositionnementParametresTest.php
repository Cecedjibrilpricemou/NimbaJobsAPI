<?php

namespace Tests\Feature;

use App\Models\Parametre;
use App\Support\ParametresSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Positionnement « tous les candidats, partout en Afrique » : la mise à jour de la base
 * remplace les anciens textes par défaut, mais jamais un texte modifié par l'admin.
 */
class PositionnementParametresTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_19_000001_parametres_positionnement_afrique.php');
    }

    public function test_les_nouveaux_textes_par_defaut_parlent_de_toute_l_afrique(): void
    {
        $this->getJson('/api/parametres')
            ->assertOk()
            ->assertJsonPath('slogan', 'Stages et emplois partout en Afrique')
            ->assertJsonPath('titre_onglet', 'Nimba Jobs — Stages et emplois en Afrique')
            ->assertJsonPath('etudiants_titre', 'Candidats : stage, premier emploi ou nouveau poste');
    }

    public function test_un_ancien_texte_par_defaut_est_remplace(): void
    {
        Parametre::create(['cle' => 'slogan', 'valeur' => 'Stages et premiers emplois en Guinée']);
        Parametre::create(['cle' => 'etudiants_points', 'valeur' => json_encode([
            'Toutes les offres de stage au même endroit, filtrables par ville',
            'Candidature en ligne avec lettre et CV en PDF',
            'Suivi du statut : en attente, acceptée, refusée',
        ], JSON_UNESCAPED_UNICODE)]);

        $this->migration()->up();

        $this->assertSame(ParametresSite::DEFAUTS['slogan'][0], Parametre::where('cle', 'slogan')->value('valeur'));
        $this->assertSame(ParametresSite::DEFAUTS['etudiants_points'][0],
            json_decode(Parametre::where('cle', 'etudiants_points')->value('valeur'), true));
        $this->assertSame('Stages et emplois partout en Afrique', ParametresSite::tous()['slogan']);
    }

    public function test_un_texte_modifie_par_l_admin_est_garde(): void
    {
        Parametre::create(['cle' => 'slogan', 'valeur' => 'Mon slogan personnalisé']);
        Parametre::create(['cle' => 'faq', 'valeur' => json_encode([['q' => 'Ma question', 'r' => 'Ma réponse']], JSON_UNESCAPED_UNICODE)]);

        $this->migration()->up();

        $this->assertSame('Mon slogan personnalisé', Parametre::where('cle', 'slogan')->value('valeur'));
        $this->assertSame([['q' => 'Ma question', 'r' => 'Ma réponse']], json_decode(Parametre::where('cle', 'faq')->value('valeur'), true));
        $this->assertNull(Parametre::where('cle', 'accueil_titre_1')->first(), 'Aucune ligne ne doit être créée');
    }

    public function test_retour_arriere(): void
    {
        Parametre::create(['cle' => 'accueil_titre_1', 'valeur' => 'Trouvez votre stage.']);
        $migration = $this->migration();

        $migration->up();
        $this->assertSame('Trouvez votre stage ou votre emploi.', Parametre::where('cle', 'accueil_titre_1')->value('valeur'));

        $migration->down();
        Cache::flush();
        $this->assertSame('Trouvez votre stage.', Parametre::where('cle', 'accueil_titre_1')->value('valeur'));
    }
}
