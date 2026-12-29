<?php

namespace App\Services;

use App\Models\CvthequeContact;
use App\Models\CvthequeTelechargement;
use App\Models\Entreprise;
use App\Models\Profile;

/**
 * Lot 11.1 : CVthèque. Seules les personnes qui l'ont choisi y figurent.
 * Les entreprises avec un pass cherchent et contactent par email (quota sur 30 jours) ;
 * la fiche ne montre jamais d'email, de téléphone, d'adresse, d'âge ni de genre.
 * Le fichier CV n'est téléchargeable que si la personne l'a autorisé (plafond par jour,
 * téléchargement en masse limité aux résultats d'une recherche par mot-clé).
 */
class Cvtheque
{
    public const PAR_PAGE = 20;
    /** Contacts par période de 30 jours, selon le pass */
    public const QUOTAS = ['pro' => 30, 'entreprise' => 100, 'cabinet' => 200];
    /** Une même entreprise ne recontacte pas la même personne avant 30 jours */
    public const JOURS_ENTRE_CONTACTS = 30;
    public const MESSAGE_MIN = 20;
    public const MESSAGE_MAX = 1000;
    /** Téléchargements de CV : par jour et par entreprise, et par fichier ZIP */
    public const TELECHARGEMENTS_PAR_JOUR = 500;
    public const CV_PAR_ZIP = 100;

    public static function quota(Entreprise $entreprise): int
    {
        return self::QUOTAS[Premium::formule($entreprise)] ?? 0;
    }

    public static function contactsUtilises(Entreprise $entreprise): int
    {
        return CvthequeContact::where('entreprise_id', $entreprise->id)->where('created_at', '>=', now()->subDays(30))->count();
    }

    public static function telechargementsDuJour(Entreprise $entreprise): int
    {
        return CvthequeTelechargement::where('entreprise_id', $entreprise->id)->where('created_at', '>=', today())->count();
    }

    /** Nom du fichier dans le ZIP : « Comptable - Awa D.pdf » (caractères sûrs seulement) */
    public static function nomFichier(Profile $p): string
    {
        return self::nettoyerNom(trim((string) ($p->metier ?: $p->domaine ?: 'Profil')) . ' - ' . self::nomCourt($p), 'Profil');
    }

    /** Garde lettres, chiffres, espaces, point, apostrophe et tiret (80 caractères au plus) */
    public static function nettoyerNom(string $texte, string $parDefaut): string
    {
        $texte = preg_replace('/[^\pL\pN .\'-]+/u', ' ', $texte) ?? '';
        $texte = trim(preg_replace('/\s+/u', ' ', $texte) ?? '', ' .-');
        return mb_substr($texte !== '' ? $texte : $parDefaut, 0, 80);
    }

    /** Prénom et initiale du nom : « Awa D. » */
    public static function nomCourt(?Profile $p): string
    {
        if (!$p) return 'Profil';
        $initiale = $p->nom ? mb_strtoupper(mb_substr(trim($p->nom), 0, 1)) . '.' : '';
        return trim(trim((string) $p->prenom) . ' ' . $initiale) ?: 'Profil';
    }

    /** Fiche montrée aux entreprises (aucune donnée de contact) */
    public static function carte(Profile $p, ?string $dejaContacte = null): array
    {
        return [
            'id' => $p->user_id,
            'nom' => self::nomCourt($p),
            'type_profil' => $p->type_profil,
            'metier' => $p->metier,
            'domaine' => $p->domaine,
            'filiere' => $p->filiere,
            'niveau_etude' => $p->niveau_etude,
            'annees_experience' => $p->annees_experience,
            'ville' => $p->ville,
            'pays' => $p->pays,
            'competences' => array_slice($p->competences ?? [], 0, 8),
            'langues' => $p->langues ?? [],
            'disponibilite' => $p->disponibilite,
            'presentation_courte' => $p->presentation_courte,
            'experiences_verifiees' => (int) ($p->experiences_verifiees_count ?? 0),
            'deja_contacte_le' => $dejaContacte,
            'cv_telechargeable' => $p->cvTelechargeable(),
        ];
    }
}
