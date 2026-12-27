<?php

namespace App\Services;

use App\Models\CvthequeContact;
use App\Models\Entreprise;
use App\Models\Profile;

/**
 * Lot 11.1 : CVthèque. Seules les personnes qui l'ont choisi y figurent.
 * Les entreprises avec un pass cherchent et contactent par email (quota sur 30 jours) ;
 * jamais d'email, de téléphone, d'adresse, d'âge ni de genre, ni de fichier CV.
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

    public static function quota(Entreprise $entreprise): int
    {
        return self::QUOTAS[Premium::formule($entreprise)] ?? 0;
    }

    public static function contactsUtilises(Entreprise $entreprise): int
    {
        return CvthequeContact::where('entreprise_id', $entreprise->id)->where('created_at', '>=', now()->subDays(30))->count();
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
        ];
    }
}
