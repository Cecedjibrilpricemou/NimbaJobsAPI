<?php

namespace Tests\Feature;

use App\Models\Offre;
use App\Support\Pays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Offres de bourses : pays d'études, niveau, date limite et ce que couvre la bourse ;
 * ni mode de travail ni rémunération.
 */
class OffresBoursesTest extends TestCase
{
    use RefreshDatabase;

    public function test_une_bourse_n_a_ni_remuneration_ni_mode_de_travail(): void
    {
        $donnees = Offre::preparerSelonType(
            ['salaire' => 500000, 'devise' => 'XOF', 'mode_travail' => 'teletravail', 'couverture' => ['scolarite', 'logement', 'scolarite']],
            'bourse'
        );

        $this->assertNull($donnees['salaire']);
        $this->assertNull($donnees['devise']);
        $this->assertSame('sur_site', $donnees['mode_travail']);
        $this->assertSame(['scolarite', 'logement'], $donnees['couverture']);
    }

    public function test_seule_une_bourse_a_une_couverture(): void
    {
        $donnees = Offre::preparerSelonType(['salaire' => 300000, 'couverture' => ['logement']], 'emploi');

        $this->assertNull($donnees['couverture']);
        $this->assertSame(300000, $donnees['salaire']);
        $this->assertNull(Offre::preparerSelonType(['couverture' => []], 'bourse')['couverture']);
    }

    public function test_regles_d_une_bourse(): void
    {
        $regles = Offre::reglesLieu('bourse');

        // Ni ville ni mode de travail obligatoires ; pays d'études obligatoire
        $this->assertFalse(validator(['pays' => 'Maroc'], $regles)->fails());
        $this->assertTrue(validator([], $regles)->fails());
        $this->assertFalse(validator(['pays' => 'Maroc', 'couverture' => ['scolarite', 'allocation']], $regles)->fails());
        $this->assertTrue(validator(['pays' => 'Maroc', 'couverture' => ['repas']], $regles)->fails());
        $this->assertTrue(validator(['pays' => 'Maroc', 'couverture' => 'scolarite'], $regles)->fails());
        // Une offre d'emploi garde ses règles (mode de travail obligatoire)
        $this->assertTrue(validator(['pays' => 'Maroc', 'location' => 'Rabat'], Offre::reglesLieu('emploi'))->fails());
    }

    public function test_une_bourse_peut_etre_partout_dans_le_monde(): void
    {
        $bourse = Offre::reglesLieu('bourse');
        foreach (['Canada', 'France', 'Chine', 'Turquie', 'Australie', 'Maroc'] as $pays) {
            $this->assertFalse(validator(['pays' => $pays], $bourse)->fails(), $pays);
        }
        $this->assertTrue(validator(['pays' => 'Pays imaginaire'], $bourse)->fails());

        // Les autres offres restent en Afrique
        $emploi = ['mode_travail' => 'sur_site', 'location' => 'Toronto'];
        $this->assertTrue(validator(['pays' => 'Canada', ...$emploi], Offre::reglesLieu('emploi'))->fails());
        $this->assertFalse(validator(['pays' => 'Sénégal', ...$emploi], Offre::reglesLieu('emploi'))->fails());

        // 193 États membres de l'ONU, Palestine et Vatican, sans doublon, plus « Autre pays »
        $this->assertCount(196, Pays::monde());
        $this->assertCount(196, array_unique(Pays::monde()));
    }

    public function test_la_couverture_est_publique(): void
    {
        $offre = Offre::create([
            'titre' => 'Bourse de master', 'description' => 'Bourse complète', 'duree' => '2 ans', 'pays' => 'Maroc',
            'type' => 'bourse', 'organisme' => 'Fondation Exemple', 'lien_candidature' => 'https://exemple.org/bourses',
            'couverture' => ['scolarite', 'allocation'], 'niveau_requis' => 'Licence (Bac+3)',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(),
        ]);

        $this->getJson("/api/public/offres/{$offre->id}")
            ->assertOk()
            ->assertJsonPath('type', 'bourse')
            ->assertJsonPath('couverture', ['scolarite', 'allocation']);
    }
}
