<?php

namespace Tests\Feature;

use App\Support\ParametresSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Lot « Nos formules » : tarifs publics, sans numéros de paiement */
class TarifsPublicsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tarifs_et_avantages_sans_numeros_de_paiement(): void
    {
        ParametresSite::enregistrer([
            'prix_pro_6' => 600000, 'prix_pro_12' => 1000000, 'prix_entreprise_12' => 3000000, 'credits_par_mois_pro' => 2,
            'packs_credits' => [['credits' => 5, 'prix' => 100000]],
            'paiement_orange_money' => '+224 620 11 22 33', 'paiement_titulaire' => 'Nimba SARL',
        ]);

        $r = $this->getJson('/api/public/tarifs')->assertOk();
        $r->assertJsonPath('formules.0', ['formule' => 'gratuit', 'offres_ouvertes' => 3, 'membres' => 1, 'historique_jours' => 90,
            'export_historique' => false, 'credits_par_mois' => 0, 'roles_personnalises' => true, 'modeles_messages' => 3]);
        $r->assertJsonPath('formules.1.formule', 'pro')->assertJsonPath('formules.1.offres_ouvertes', null)
            ->assertJsonPath('formules.1.membres', 5)->assertJsonPath('formules.1.credits_par_mois', 2)
            ->assertJsonPath('formules.2.membres', 20);
        $this->assertSame([['formule' => 'pro', 'mois' => 6, 'prix' => 600000, 'credits_inclus' => 12], ['formule' => 'pro', 'mois' => 12, 'prix' => 1000000, 'credits_inclus' => 24],
            ['formule' => 'entreprise', 'mois' => 12, 'prix' => 3000000, 'credits_inclus' => 72]], $r->json('pass'));
        $r->assertJsonPath('packs', [['credits' => 5, 'prix' => 100000]])->assertJsonPath('operateurs', ['orange_money' => true, 'mtn' => false]);
        // Numéros et titulaire : jamais en public
        $this->assertStringNotContainsString('620 11 22 33', $r->getContent());
        $this->assertStringNotContainsString('Nimba SARL', $r->getContent());
        $this->assertArrayNotHasKey('paiement', $r->json());
    }

    public function test_sans_prix_saisis(): void
    {
        $this->getJson('/api/public/tarifs')->assertOk()->assertJsonPath('pass', [])->assertJsonPath('packs', [])
            ->assertJsonCount(3, 'formules');
    }
}
