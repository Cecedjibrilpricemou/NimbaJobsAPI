<?php

namespace App\Services;

use App\Models\Candidature;

/**
 * Lot 6.1 : option « CV anonyme » d'une offre.
 * Tant qu'aucun entretien n'est programmé, l'entreprise ne voit ni le nom,
 * ni les contacts, ni l'âge, ni le fichier CV ou la lettre (un PDF ne se
 * noircit pas : il est caché en entier). Elle voit le parcours (formations,
 * expériences, compétences). L'admin voit tout.
 */
class Anonymat
{
    /** À partir de ces statuts, l'identité devient visible (entretien programmé) */
    public const STATUTS_VISIBLES = [
        Candidature::STATUS_ENTRETIEN, Candidature::STATUS_ACCEPTEE, Candidature::STATUS_ANNULEE,
        Candidature::STATUS_RETENUE, Candidature::STATUS_TERMINEE,
    ];

    private const PROFIL = ['nom', 'prenom', 'telephone', 'liens', 'sexe', 'date_naissance'];
    private const CANDIDATURE = ['lettre_motivation', 'cv', 'cv_est_fichier', 'a_lettre_fichier', 'telephone'];

    public static function estAnonyme(Candidature $c): bool
    {
        return (bool) $c->offre?->cv_anonyme && !in_array($c->status, self::STATUTS_VISIBLES, true);
    }

    public static function libelle(Candidature $c): string
    {
        return "Candidature n°{$c->id}";
    }

    /** Cache l'identité des candidatures encore anonymes (réponse envoyée à l'entreprise) */
    public static function appliquer(iterable $candidatures): void
    {
        foreach ($candidatures as $c) {
            if (!self::estAnonyme($c)) {
                continue;
            }
            $c->makeHidden(self::CANDIDATURE);
            $c->user?->makeHidden('email');
            $c->user?->profile?->makeHidden(self::PROFIL);
            $c->setAttribute('anonyme', true);
            $c->setAttribute('libelle_anonyme', self::libelle($c));
        }
    }
}
