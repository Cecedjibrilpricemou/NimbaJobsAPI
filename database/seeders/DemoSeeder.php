<?php

namespace Database\Seeders;

use App\Models\Entreprise;
use App\Models\Offre;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * Données de DÉMONSTRATION (développement uniquement) :
 *   - 1 entreprise validée   : demo.entreprise@devstage.gn
 *   - 1 étudiant             : demo.etudiant@devstage.gn
 *   - 4 offres (dont 1 expirée et 1 qui commence plus tard)
 *
 * Mot de passe des deux comptes : variable DEMO_PASSWORD du fichier .env
 * Commande : php artisan db:seed --class=DemoSeeder   (relançable sans doublon)
 * NE PAS lancer en production.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command->error('DemoSeeder refusé en production.');
            return;
        }

        $motDePasse = env('DEMO_PASSWORD');
        if (!$motDePasse || strlen($motDePasse) < 8) {
            $this->command->error('Définissez DEMO_PASSWORD (8 caractères min.) dans .env');
            return;
        }

        // ----- Entreprise validée -----
        $userEntreprise = User::updateOrCreate(
            ['email' => 'demo.entreprise@devstage.gn'],
            ['password' => Hash::make($motDePasse), 'role' => 'entreprise']
        );
        $entreprise = Entreprise::updateOrCreate(['user_id' => $userEntreprise->id], [
            'nom_entreprise'   => 'Kaloum Digital',
            'secteur_activite' => 'Informatique',
            'contact'          => '+224 620 11 22 33',
            'localisation'     => 'Kaloum, Conakry',
            'description'      => 'Agence de développement web et mobile basée à Conakry.',
            'statut'           => 'valider',
        ]);

        // ----- Étudiant (profil complété) -----
        $userEtudiant = User::updateOrCreate(
            ['email' => 'demo.etudiant@devstage.gn'],
            ['password' => Hash::make($motDePasse), 'role' => 'etudiant']
        );
        Profile::updateOrCreate(['user_id' => $userEtudiant->id], [
            'nom' => 'Bah', 'prenom' => 'Mamadou', 'niveau_etude' => 'Licence 3',
            'filiere' => 'Génie informatique', 'etablissement' => 'IST Mamou',
            'sexe' => 'Masculin', 'age' => 22, 'telephone' => '+224 621 00 00 00',
        ]);

        // ----- Offres -----
        $aujourdhui = Carbon::today();
        $offres = [
            ['titre' => 'Stage développeur Angular', 'location' => 'Conakry', 'duree' => '3 mois', 'salaire' => 1500000,
             'debut' => $aujourdhui->copy()->subWeek(), 'fin' => $aujourdhui->copy()->addMonths(3),
             'description' => "Participez au développement de nos applications web Angular au sein d'une équipe agile."],
            ['titre' => 'Stage développeur Laravel', 'location' => 'Conakry', 'duree' => '6 mois', 'salaire' => null,
             'debut' => $aujourdhui->copy()->subDays(2), 'fin' => $aujourdhui->copy()->addMonths(6),
             'description' => "Conception d'API REST avec Laravel, tests automatisés et revue de code."],
            ['titre' => 'Stage DevOps junior', 'location' => 'Kindia', 'duree' => '4 mois', 'salaire' => 1000000,
             'debut' => $aujourdhui->copy()->addMonth(), 'fin' => $aujourdhui->copy()->addMonths(5),
             'description' => 'Mise en place de pipelines CI/CD, conteneurisation Docker et supervision.'],
            ['titre' => 'Stage support informatique', 'location' => 'Mamou', 'duree' => '2 mois', 'salaire' => null,
             'debut' => $aujourdhui->copy()->subMonths(4), 'fin' => $aujourdhui->copy()->subMonths(2),
             'description' => 'Assistance aux utilisateurs et maintenance du parc informatique.'],
            // Priorité 2 : la plateforme couvre aussi l'emploi, l'alternance et le freelance
            ['titre' => 'Développeur Laravel confirmé', 'type' => 'emploi', 'niveau' => 'Licence (Bac+3)', 'location' => 'Conakry', 'duree' => 'CDI', 'salaire' => 6000000,
             'debut' => $aujourdhui->copy()->addWeeks(2), 'fin' => $aujourdhui->copy()->addMonths(2),
             'description' => "Poste en CDI : développement et maintenance de nos API Laravel, encadrement des stagiaires.\nProfil : 2 ans d'expérience minimum, PostgreSQL, Git."],
            ['titre' => 'Alternance assistant comptable', 'type' => 'alternance', 'domaine' => 'Finance et comptabilité', 'niveau' => 'Bac+2',
             'location' => 'Conakry', 'duree' => '12 mois', 'salaire' => 800000,
             'debut' => $aujourdhui->copy()->addMonth(), 'fin' => $aujourdhui->copy()->addMonths(13),
             'description' => 'Saisie comptable, rapprochements bancaires et préparation des déclarations, en alternance avec votre formation.'],
            ['titre' => 'Mission freelance : site vitrine', 'type' => 'freelance', 'domaine' => 'Marketing et communication',
             'location' => 'À distance', 'duree' => '1 mois', 'salaire' => 3000000,
             'debut' => $aujourdhui->copy()->addWeek(), 'fin' => $aujourdhui->copy()->addMonths(2),
             'description' => "Création d'un site vitrine responsive (5 pages) pour un client, avec formulaire de contact."],
        ];

        foreach ($offres as $o) {
            $offre = Offre::updateOrCreate(
                ['entreprise_id' => $entreprise->id, 'titre' => $o['titre']],
                [
                    'description' => $o['description'], 'location' => $o['location'], 'duree' => $o['duree'],
                    'salaire' => $o['salaire'], 'date_debut' => $o['debut'], 'date_fin' => $o['fin'],
                    'type' => $o['type'] ?? 'stage',
                    'domaine' => $o['domaine'] ?? 'Informatique',
                    'niveau_requis' => $o['niveau'] ?? null,
                ]
            );
            $offre->dateverify(); // statut calculé depuis les dates
        }

        $this->command->info('Démo prête : demo.entreprise@devstage.gn / demo.etudiant@devstage.gn (mot de passe : DEMO_PASSWORD dans .env)');
    }
}
