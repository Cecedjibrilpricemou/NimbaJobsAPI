<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * Profil d'un candidat : informations demandées selon son type.
 *  - étudiant      : pays, université, faculté, filière, niveau en cours (L1 → Doctorat) ;
 *  - jeune diplômé : pays, diplôme (Licence / Master / Doctorat), domaine, année d'obtention, établissement (facultatif) ;
 *  - professionnel : pays, domaine, métier ou poste, années d'expérience.
 * Plateforme panafricaine : aucune liste d'universités imposée (saisie libre,
 * avec suggestions issues des établissements déjà saisis).
 */
class ProfilCandidat
{
    public const PAYS = [
        'Afrique du Sud', 'Algérie', 'Angola', 'Bénin', 'Botswana', 'Burkina Faso', 'Burundi', 'Cabo Verde', 'Cameroun',
        'Comores', 'Congo', "Côte d'Ivoire", 'Djibouti', 'Égypte', 'Érythrée', 'Eswatini', 'Éthiopie', 'Gabon', 'Gambie',
        'Ghana', 'Guinée', 'Guinée équatoriale', 'Guinée-Bissau', 'Kenya', 'Lesotho', 'Libéria', 'Libye', 'Madagascar',
        'Malawi', 'Mali', 'Maroc', 'Maurice', 'Mauritanie', 'Mozambique', 'Namibie', 'Niger', 'Nigeria', 'Ouganda',
        'RD Congo', 'République centrafricaine', 'Rwanda', 'Sao Tomé-et-Principe', 'Sénégal', 'Seychelles',
        'Sierra Leone', 'Somalie', 'Soudan', 'Soudan du Sud', 'Tanzanie', 'Tchad', 'Togo', 'Tunisie', 'Zambie', 'Zimbabwe',
        'Autre pays',
    ];

    /** Niveau en cours d'un étudiant (système LMD) */
    public const NIVEAUX_ETUDIANT = ['Licence 1', 'Licence 2', 'Licence 3', 'Master 1', 'Master 2', 'Doctorat'];

    /** Diplôme obtenu par un jeune diplômé */
    public const DIPLOMES = ['Licence', 'Master', 'Doctorat'];

    /** Années d'expérience d'un professionnel */
    public const EXPERIENCES = ['1-2', '3-5', '6-10', '10+'];

    /**
     * Règles des champs propres au type de profil.
     * $obligatoire = false (mise à jour) : chaque champ envoyé est contrôlé,
     * les champs absents restent inchangés.
     */
    public static function regles(string $type, bool $obligatoire): array
    {
        $req = $obligatoire ? 'required' : 'sometimes|required';
        $annee = (int) date('Y');

        $communes = ['pays' => [$req, 'string', Rule::in(self::PAYS)]];

        return $communes + match ($type) {
            'diplome' => [
                'niveau_etude'  => [$req, 'string', Rule::in(self::DIPLOMES)],
                'domaine'       => "$req|string|max:100",
                'annee_diplome' => "$req|integer|min:" . ($annee - 15) . "|max:$annee",
                'etablissement' => 'sometimes|nullable|string|max:150',
            ],
            'professionnel' => [
                'domaine'    => "$req|string|max:100",
                'poste'      => "$req|string|max:150",
                'experience' => [$req, 'string', Rule::in(self::EXPERIENCES)],
            ],
            default => [ // étudiant
                'etablissement' => "$req|string|max:150",
                'faculte'       => "$req|string|max:150",
                'filiere'       => "$req|string|max:150",
                'niveau_etude'  => [$req, 'string', Rule::in(self::NIVEAUX_ETUDIANT)],
            ],
        };
    }

    /** Champs qui ne concernent pas un type (vidés quand le profil change de type). */
    public static function champsHorsType(string $type): array
    {
        $tous = ['faculte', 'filiere', 'etablissement', 'niveau_etude', 'domaine', 'annee_diplome', 'poste', 'experience'];
        $utiles = match ($type) {
            'diplome' => ['niveau_etude', 'domaine', 'annee_diplome', 'etablissement'],
            'professionnel' => ['domaine', 'poste', 'experience'],
            default => ['etablissement', 'faculte', 'filiere', 'niveau_etude'],
        };
        return array_values(array_diff($tous, $utiles));
    }

    public static function messages(): array
    {
        return [
            'pays.required' => 'Indiquez votre pays.',
            'pays.in' => 'Pays inconnu.',
            'etablissement.required' => 'Indiquez votre université ou école.',
            'faculte.required' => 'Indiquez votre faculté.',
            'filiere.required' => 'Indiquez votre filière.',
            'niveau_etude.required' => 'Indiquez votre niveau.',
            'niveau_etude.in' => 'Niveau invalide.',
            'domaine.required' => 'Indiquez votre domaine.',
            'annee_diplome.required' => "Indiquez l'année d'obtention du diplôme.",
            'annee_diplome.min' => "Année d'obtention trop ancienne pour un jeune diplômé.",
            'annee_diplome.max' => "L'année d'obtention ne peut pas être dans le futur.",
            'poste.required' => 'Indiquez votre métier ou poste.',
            'experience.required' => "Indiquez vos années d'expérience.",
            'experience.in' => "Durée d'expérience invalide.",
        ];
    }
}
