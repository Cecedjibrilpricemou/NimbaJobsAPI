<?php

namespace App\Services;

use App\Mail\NotificationStage;
use App\Models\Candidature;
use App\Models\Stage;
use App\Support\ParametresSite;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Point 5 — ouverture des dossiers de stage et emails de chaque étape.
 * Un email qui ne part pas n'annule jamais l'action (consigné dans le journal).
 */
class DossierStage
{
    /** Ouvre le dossier quand une candidature est acceptée (une seule fois) : stage, embauche ou mission selon l'offre. */
    public static function ouvrir(Candidature $candidature): ?Stage
    {
        $offre = $candidature->offre;
        if (!$offre || !in_array($offre->type, Stage::TYPES_OFFRE, true)) return null;

        $existant = Stage::where('candidature_id', $candidature->id)->first();
        if ($existant) {
            // Acceptée de nouveau après une annulation due à un refus : le dossier repart
            if ($existant->statut === Stage::ANNULE && $existant->evalue_le === null) {
                $existant->update(['statut' => Stage::CONVENTION, 'annule_le' => null, 'motif_annulation' => null,
                    'valide_entreprise_le' => null, 'valide_entreprise_par' => null, 'valide_etudiant_le' => null]);
            }
            return $existant;
        }

        // Document pré-rempli avec l'offre : l'entreprise n'a plus qu'à compléter
        $nature = Stage::NATURES[$offre->type];
        // Emploi : la date de fin de l'offre est celle de la publication, pas celle du contrat
        $contrat = $nature === 'emploi' ? (collect(Stage::CONTRATS)->first(fn ($c) => stripos((string) $offre->duree, $c) !== false)) : null;
        $stage = Stage::create([
            'nature' => $nature,
            'type_contrat' => $contrat,
            'candidature_id' => $candidature->id,
            'offre_id' => $offre->id,
            'entreprise_id' => $offre->entreprise_id,
            'etudiant_id' => $candidature->user_id,
            'statut' => Stage::CONVENTION,
            'date_debut' => $offre->date_debut,
            'date_fin' => $nature === 'emploi' ? null : $offre->date_fin,
            'lieu' => $offre->mode_travail === 'teletravail' ? 'Télétravail' : ($offre->location ?: null),
            'gratification' => $offre->salaire ?: null,
            'devise' => $offre->devise,
            'missions' => Str::limit((string) $offre->description, 2000, ''),
        ]);

        $stage->load('offre', 'entreprise.user', 'etudiant.profile');
        $titre = $offre->titre;
        $entreprise = $stage->entreprise->nom_entreprise;
        $personne = self::nomStagiaire($stage);
        $dossier = $stage->libelle('dossier');
        $document = $stage->libelle('document');
        self::versEtudiant($stage, "Candidature acceptée chez {$entreprise} : votre {$dossier} est ouvert", 'Félicitations, votre candidature est acceptée !', [
            "{$entreprise} a accepté votre candidature « {$titre} ».",
            "L'entreprise complète la {$document} (dates, lieu, missions, {$stage->libelle('responsable')}). Vous serez prévenu(e) dès qu'elle sera prête à valider.",
        ], 'Voir mon dossier');
        self::versEntreprise($stage, ucfirst($dossier) . " ouvert : {$personne}", ucfirst($dossier) . ' ouvert', [
            "Vous avez accepté la candidature de {$personne} pour « {$titre} ».",
            "Complétez la {$document} puis validez-la : le / la {$stage->libelle('personne')} la validera à son tour.",
        ], 'Compléter la ' . $document);

        return $stage;
    }

    /** La candidature passe de "acceptée" à "refusée" : le dossier non encore commencé est annulé. */
    public static function annulerSiRefus(Candidature $candidature): void
    {
        Stage::where('candidature_id', $candidature->id)->where('statut', Stage::CONVENTION)
            ->update(['statut' => Stage::ANNULE, 'annule_le' => now(), 'motif_annulation' => 'Candidature finalement non retenue par l’entreprise.']);
    }

    public static function nomStagiaire(Stage $stage): string
    {
        $p = $stage->etudiant?->profile;
        return trim(($p?->prenom ?? '') . ' ' . ($p?->nom ?? '')) ?: ($stage->etudiant?->email ?? 'le stagiaire');
    }

    public static function versEtudiant(Stage $stage, string $objet, string $titre, array $lignes, string $bouton): void
    {
        $prenom = $stage->etudiant?->profile?->prenom;
        self::envoyer($stage->etudiant?->email, $objet, $prenom ? "Bonjour {$prenom}" : 'Bonjour', $titre, $lignes, $bouton,
            config('app.front_url') . "/dashboardetudiant/stages/{$stage->id}");
    }

    public static function versEntreprise(Stage $stage, string $objet, string $titre, array $lignes, string $bouton): void
    {
        $entreprise = $stage->entreprise;
        self::envoyer($entreprise?->user?->email, $objet, 'Bonjour ' . ($entreprise?->nom_entreprise ?? ''), $titre, $lignes, $bouton,
            config('app.front_url') . "/entreprisedashboard/stages/{$stage->id}");
    }

    private static function envoyer(?string $email, string $objet, string $salutation, string $titre, array $lignes, string $bouton, string $lien): void
    {
        if (!$email) return;
        $plateforme = ParametresSite::tous()['nom_plateforme'] ?? config('app.name');
        try {
            Mail::to($email)->send(new NotificationStage("{$objet} · {$plateforme}", $salutation, $titre, $lignes, $bouton, $lien, $plateforme));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
