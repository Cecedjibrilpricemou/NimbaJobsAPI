<?php

namespace Tests\Feature;

use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Offres publiées par l'admin pour un organisme (sans compte entreprise) et
 * offres avec un lien de candidature externe.
 */
class OffresOrganismeTest extends TestCase
{
    use RefreshDatabase;

    private function entreprise(string $statut): Entreprise
    {
        $user = User::create(['email' => uniqid('ent') . '@exemple.com', 'password' => 'x', 'role' => 'entreprise']);

        return Entreprise::create([
            'user_id' => $user->id, 'nom_entreprise' => "Entreprise {$statut}", 'secteur_activite' => 'Informatique',
            'contact' => '+221 77 000 00 00', 'statut' => $statut,
        ]);
    }

    private function offre(array $champs): Offre
    {
        return Offre::create([
            'titre' => 'Offre', 'description' => 'Une description de test', 'duree' => '3 mois', 'pays' => 'Sénégal',
            'mode_travail' => 'sur_site', 'location' => 'Dakar', 'type' => 'emploi',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->addMonth()->toDateString(),
            ...$champs,
        ]);
    }

    public function test_la_liste_publique_montre_les_offres_d_organisme(): void
    {
        $this->offre(['titre' => 'Validée', 'entreprise_id' => $this->entreprise('valider')->id]);
        $this->offre(['titre' => 'En attente', 'entreprise_id' => $this->entreprise('en_cours')->id]);
        $this->offre(['titre' => 'Bourse', 'organisme' => 'Fondation Exemple', 'lien_candidature' => 'https://exemple.org/postuler']);

        $reponse = $this->getJson('/api/offre')->assertOk();

        $titres = collect($reponse->json())->pluck('titre')->sort()->values()->all();
        $this->assertSame(['Bourse', 'Validée'], $titres);
        $organisme = collect($reponse->json())->firstWhere('titre', 'Bourse');
        $this->assertSame('Fondation Exemple', $organisme['entreprise_nom']);
        $this->assertSame('https://exemple.org/postuler', $organisme['lien_candidature']);
    }

    public function test_la_page_publique_d_une_offre_d_organisme(): void
    {
        $offre = $this->offre(['organisme' => 'Fondation Exemple', 'lien_candidature' => 'https://exemple.org/postuler']);

        $this->getJson("/api/public/offres/{$offre->id}")
            ->assertOk()
            ->assertJsonPath('entreprise', null)
            ->assertJsonPath('entreprise_nom', 'Fondation Exemple')
            ->assertJsonPath('lien_candidature', 'https://exemple.org/postuler');
    }

    public function test_une_offre_sans_entreprise_ni_organisme_reste_cachee(): void
    {
        $offre = $this->offre([]);

        $this->getJson("/api/public/offres/{$offre->id}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/offre')->json());
    }

    public function test_seuls_les_liens_https_sont_acceptes(): void
    {
        $regles = ['lien_candidature' => Offre::regleLien()];

        foreach (['https://exemple.org/postuler', null] as $bon) {
            $this->assertFalse(validator(['lien_candidature' => $bon], $regles)->fails(), (string) $bon);
        }
        foreach (['http://exemple.org', 'javascript:alert(1)', 'mailto:rh@exemple.org', 'exemple.org', 'https://'] as $mauvais) {
            $this->assertTrue(validator(['lien_candidature' => $mauvais], $regles)->fails(), $mauvais);
        }
    }
}
