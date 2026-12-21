<?php
/**
 * Admin JETABLE pour les tests de bout en bout (scripts/test-api.mjs).
 *   php scripts/admin-de-test.php creer     -> crée le compte, affiche "email mot_de_passe"
 *   php scripts/admin-de-test.php supprimer -> supprime le compte et les comptes *@test.gn restants
 *   php scripts/admin-de-test.php entretien-passe <id> -> entretien d'une candidature de test placé 1 h dans le passé
 * Les tests ne dépendent ainsi plus du vrai compte administrateur.
 * Refusé en production.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

if (app()->environment('production')) {
    fwrite(STDERR, "Refusé en production.\n");
    exit(1);
}

$email = 'admin.tests@test.gn';
$action = $argv[1] ?? 'creer';

if ($action === 'creer') {
    $mdp = Str::password(20, symbols: false);
    User::updateOrCreate(['email' => $email], ['password' => Hash::make($mdp), 'role' => 'admin']);
    echo "{$email} {$mdp}";
} elseif ($action === 'lien-alerte') {
    // Lien de désinscription des alertes d'un compte de test (tests de bout en bout)
    $u = User::where('email', $argv[2] ?? '')->where('email', 'like', '%@test.gn')->firstOrFail();
    echo App\Services\AlertesOffres::lienDesinscription($u->id);
} elseif ($action === 'entretien-passe') {
    // Pas d'acceptation sans entretien : simule un entretien déjà tenu (candidature d'un compte de test)
    $c = App\Models\Candidature::whereKey((int) ($argv[2] ?? 0))
        ->whereHas('user', fn ($q) => $q->where('email', 'like', '%@test.gn'))->firstOrFail();
    $c->update(['status' => 'entretien', 'date_entretien' => now()->subHour(), 'lieu_entretien' => $c->lieu_entretien ?? 'Siège']);
    echo 'ok';
} else {
    // Pièces KYC des entreprises de test (fichiers privés, hors base)
    User::where('email', 'like', '%@test.gn')->with('entreprise')->get()
        ->each(fn ($u) => $u->entreprise && Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory('kyc/'.$u->entreprise->id));
    $n = User::where('email', 'like', '%@test.gn')->delete();
    echo "{$n} compte(s) de test supprimé(s)\n";
}
