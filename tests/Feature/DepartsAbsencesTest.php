<?php

namespace Tests\Feature;

use App\Mail\EmailSimple;
use App\Models\BureauDossier;
use App\Models\BureauTache;
use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Models\Membre;
use App\Models\User;
use App\Services\BureauTaches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 9 — départs (passation obligatoire), absences (rappels confiés au remplaçant)
 * et tableau du patron (charge, retards, score de dépendance).
 */
class DepartsAbsencesTest extends TestCase
{
    use RefreshDatabase;

    private User $patron;
    private Entreprise $entreprise;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->patron = User::create(['email' => 'patron@exemple.com', 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        $this->entreprise = Entreprise::create([
            'user_id' => $this->patron->id, 'nom_entreprise' => 'Cabinet test', 'secteur_activite' => 'Finance et comptabilité',
            'contact' => 'Fatou Camara', 'statut' => 'valider',
        ]);
    }

    private function comme(User $u): self
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($u, 'api');
    }

    private function membre(string $role, string $email, string $prenom = 'Awa'): User
    {
        $u = User::create(['email' => $email, 'password' => Str::random(16), 'role' => 'entreprise', 'email_verified_at' => now()]);
        Membre::create(['entreprise_id' => $this->entreprise->id, 'user_id' => $u->id, 'email' => $email, 'prenom' => $prenom, 'nom' => 'Diallo',
            'role' => $role, 'statut' => Membre::ACTIF, 'accepte_le' => now()]);
        return $u;
    }

    private function dossier(string $titre, ?int $responsable, array $extra = []): int
    {
        return $this->comme($this->patron)->postJson('/api/bureau/dossiers', ['titre' => $titre, 'responsable_id' => $responsable] + $extra)
            ->assertCreated()->json('dossier.id');
    }

    public function test_depart_avec_passation_obligatoire(): void
    {
        $cece = $this->membre('administrateur', 'cece@exemple.com', 'Cécé');
        $awa = $this->membre('administrateur', 'awa@exemple.com');
        $d1 = $this->dossier('Dossier 1', $cece->id);
        $d2 = $this->dossier('Dossier 2', $cece->id);
        $this->comme($this->patron)->putJson("/api/bureau/dossiers/{$d2}", ['statut' => 'termine']);
        $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => 'Appeler', 'assigne_id' => $cece->id])->assertCreated();
        $faite = $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => 'Fait', 'assigne_id' => $cece->id])->json('tache.id');
        $this->comme($this->patron)->putJson("/api/bureau/taches/{$faite}/fait", ['fait' => true]);
        $idMembre = Membre::where('user_id', $cece->id)->value('id');

        $this->comme($this->patron)->getJson("/api/entreprise/me/membres/{$idMembre}/passation")->assertOk()
            ->assertJsonPath('a_reprendre', ['dossiers' => 1, 'taches' => 1])->assertJsonCount(2, 'equipe');

        // Sans personne pour reprendre : refus ; soi-même ou quelqu'un d'extérieur : refus
        $this->comme($this->patron)->postJson("/api/entreprise/me/membres/{$idMembre}/retirer")
            ->assertStatus(422)->assertJsonPath('code', 'passation_requise')->assertJsonPath('a_reprendre.dossiers', 1);
        $this->comme($this->patron)->postJson("/api/entreprise/me/membres/{$idMembre}/retirer", ['reprendre_par' => $cece->id])->assertStatus(422);
        $this->assertSame(Membre::ACTIF, Membre::find($idMembre)->statut);

        $this->comme($this->patron)->postJson("/api/entreprise/me/membres/{$idMembre}/retirer", ['reprendre_par' => $awa->id])->assertOk();
        $this->assertSame(Membre::RETIRE, Membre::find($idMembre)->statut);
        $this->assertSame($awa->id, BureauDossier::find($d1)->responsable_id);
        $this->assertSame($cece->id, BureauDossier::find($d2)->responsable_id); // terminé : inchangé (historique)
        $this->assertSame($awa->id, BureauTache::where('titre', 'Appeler')->value('assigne_id'));
        $this->assertSame($cece->id, BureauTache::find($faite)->assigne_id); // faite : inchangée
        $ligne = HistoriqueActivite::where('action', 'passation')->first();
        $this->assertSame('Awa Diallo', $ligne->details['repris_par']);
        $this->assertSame(1, $ligne->details['dossiers']);

        // Sans rien en charge : retrait direct
        $vide = $this->membre('lecteur', 'vide@exemple.com');
        $this->comme($this->patron)->postJson('/api/entreprise/me/membres/' . Membre::where('user_id', $vide->id)->value('id') . '/retirer')->assertOk();
    }

    public function test_absences_et_rappel_au_remplacant(): void
    {
        $cece = $this->membre('lecteur', 'cece@exemple.com', 'Cécé');
        $awa = $this->membre('administrateur', 'awa@exemple.com');
        $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => 'Relancer la banque', 'assigne_id' => $cece->id,
            'echeance' => today()->toDateString()])->assertCreated();

        // Le lecteur déclare sa propre absence, pas celle d'un autre
        $this->comme($cece)->postJson('/api/bureau/absences', ['user_id' => $awa->id, 'du' => today()->toDateString(), 'au' => today()->toDateString(), 'motif' => 'conge'])
            ->assertForbidden();
        $abs = $this->comme($cece)->postJson('/api/bureau/absences', ['du' => today()->toDateString(), 'au' => today()->addDays(4)->toDateString(),
            'motif' => 'conge', 'remplacant_id' => $awa->id])->assertCreated()->assertJsonPath('absence.en_cours', true)
            ->assertJsonPath('absence.remplacant.nom', 'Awa Diallo')->json('absence');
        $this->comme($cece)->postJson('/api/bureau/absences', ['du' => today()->addDays(2)->toDateString(), 'au' => today()->addDays(6)->toDateString(), 'motif' => 'maladie'])
            ->assertStatus(422)->assertJsonValidationErrors(['du']);
        $this->comme($cece)->postJson('/api/bureau/absences', ['du' => today()->addDays(9)->toDateString(), 'au' => today()->addDays(8)->toDateString(), 'motif' => 'conge'])
            ->assertStatus(422)->assertJsonValidationErrors(['au']);
        $this->comme($this->patron)->postJson('/api/bureau/absences', ['user_id' => $awa->id, 'du' => today()->addDays(20)->toDateString(),
            'au' => today()->addDays(21)->toDateString(), 'motif' => 'formation'])->assertCreated();

        $this->comme($this->patron)->getJson('/api/bureau/absences')->assertOk()->assertJsonCount(2, 'absences')->assertJsonPath('pour_tous', true);
        $equipe = collect($this->comme($this->patron)->getJson('/api/bureau/taches')->json('equipe'))->keyBy('id');
        $this->assertSame(today()->addDays(4)->toDateString(), $equipe[$cece->id]['absent_jusqu_au']);
        $this->assertNull($equipe[$awa->id]['absent_jusqu_au']);

        // Rappel : la tâche de Cécé part chez Awa, Cécé ne reçoit rien
        $this->assertSame(1, BureauTaches::rappeler());
        Mail::assertQueued(EmailSimple::class, fn ($m) => $m->hasTo('awa@exemple.com') && str_contains($m->lignes[0], 'pour Cécé Diallo'));
        Mail::assertNotQueued(EmailSimple::class, fn ($m) => $m->hasTo('cece@exemple.com'));

        $this->comme($awa)->deleteJson("/api/bureau/absences/{$abs['id']}")->assertForbidden();
        $this->comme($cece)->deleteJson("/api/bureau/absences/{$abs['id']}")->assertOk();
        $this->assertSame(1, HistoriqueActivite::where('action', 'absence_annulee')->count());
    }

    public function test_tableau_du_patron_et_score_de_dependance(): void
    {
        $cece = $this->membre('administrateur', 'cece@exemple.com', 'Cécé');
        $awa = $this->membre('recruteur', 'awa@exemple.com');
        $client = $this->comme($this->patron)->postJson('/api/bureau/clients', ['nom' => 'Boutique Kaloum'])->json('client.id');
        foreach (range(1, 5) as $i) {
            $this->dossier("Dossier {$i}", $cece->id, $i <= 2 ? ['client_id' => $client] : []);
        }
        $this->dossier('En retard', $this->patron->id, ['echeance' => today()->subDays(3)->toDateString()]);
        $this->comme($this->patron)->postJson('/api/bureau/taches', ['titre' => 'Sans personne'])->assertCreated();

        $r = $this->comme($this->patron)->getJson('/api/bureau/tableau')->assertOk()
            ->assertJsonPath('totaux.dossiers_en_cours', 6)->assertJsonPath('totaux.dossiers_en_retard', 1)
            ->assertJsonPath('totaux.taches_sans_personne', 1)->assertJsonPath('totaux.clients', 1)
            ->assertJsonPath('dependance.niveau', 'fort')->assertJsonPath('dependance.personne.nom', 'Cécé Diallo')
            ->assertJsonPath('dependance.clients_seul', 1)->json();
        $this->assertSame(71, $r['dependance']['score']); // 5 éléments sur 7
        $this->assertSame('Cécé Diallo', $r['personnes'][0]['nom']);
        $this->assertSame(1, $r['personnes'][0]['clients_seul']);

        // Réservé au droit « membres » (propriétaire, Administrateur)
        $this->comme($cece)->getJson('/api/bureau/tableau')->assertOk();
        $lecteur = $this->membre('lecteur', 'lecteur@exemple.com');
        $this->comme($lecteur)->getJson('/api/bureau/tableau')->assertForbidden();
    }

    public function test_dependance_rien_a_dire_seul_ou_peu_de_travail(): void
    {
        $this->assertSame('seul', \App\Http\Controllers\EquipeBureauController::dependance([], 10, 1)['niveau']);
        $this->assertSame('peu', \App\Http\Controllers\EquipeBureauController::dependance([['part' => 100, 'id' => 1, 'nom' => 'A', 'clients_seul' => 0]], 3, 2)['niveau']);
        $this->assertSame('faible', \App\Http\Controllers\EquipeBureauController::dependance([['part' => 35, 'id' => 1, 'nom' => 'A', 'clients_seul' => 0]], 20, 3)['niveau']);
    }
}
