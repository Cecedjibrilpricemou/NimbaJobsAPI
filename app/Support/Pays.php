<?php

namespace App\Support;

/**
 * Pays du monde (193 États membres de l'ONU, Palestine et Vatican), en français,
 * rangés par continent. Utilisés pour le pays d'études d'une bourse : on peut
 * étudier partout. Les offres d'emploi, de stage, d'alternance et de freelance
 * gardent la liste africaine (ProfilCandidat::PAYS).
 * Même liste côté site : src/app/shared/pays-du-monde.ts (NimbaJobsFrontend).
 */
class Pays
{
    public const PAR_CONTINENT = [
        'Afrique' => [
            'Afrique du Sud', 'Algérie', 'Angola', 'Bénin', 'Botswana', 'Burkina Faso', 'Burundi',
            'Cabo Verde', 'Cameroun', 'Comores', 'Congo', 'Côte d\'Ivoire', 'Djibouti', 'Égypte', 'Érythrée',
            'Eswatini', 'Éthiopie', 'Gabon', 'Gambie', 'Ghana', 'Guinée', 'Guinée équatoriale',
            'Guinée-Bissau', 'Kenya', 'Lesotho', 'Libéria', 'Libye', 'Madagascar', 'Malawi', 'Mali', 'Maroc',
            'Maurice', 'Mauritanie', 'Mozambique', 'Namibie', 'Niger', 'Nigeria', 'Ouganda', 'RD Congo',
            'République centrafricaine', 'Rwanda', 'Sao Tomé-et-Principe', 'Sénégal', 'Seychelles',
            'Sierra Leone', 'Somalie', 'Soudan', 'Soudan du Sud', 'Tanzanie', 'Tchad', 'Togo', 'Tunisie',
            'Zambie', 'Zimbabwe',
        ],
        'Europe' => [
            'Albanie', 'Allemagne', 'Andorre', 'Autriche', 'Belgique', 'Biélorussie', 'Bosnie-Herzégovine',
            'Bulgarie', 'Chypre', 'Croatie', 'Danemark', 'Espagne', 'Estonie', 'Finlande', 'France', 'Grèce',
            'Hongrie', 'Irlande', 'Islande', 'Italie', 'Lettonie', 'Liechtenstein', 'Lituanie', 'Luxembourg',
            'Macédoine du Nord', 'Malte', 'Moldavie', 'Monaco', 'Monténégro', 'Norvège', 'Pays-Bas',
            'Pologne', 'Portugal', 'République tchèque', 'Roumanie', 'Royaume-Uni', 'Russie', 'Saint-Marin',
            'Serbie', 'Slovaquie', 'Slovénie', 'Suède', 'Suisse', 'Ukraine', 'Vatican',
        ],
        'Amériques' => [
            'Antigua-et-Barbuda', 'Argentine', 'Bahamas', 'Barbade', 'Belize', 'Bolivie', 'Brésil', 'Canada',
            'Chili', 'Colombie', 'Costa Rica', 'Cuba', 'Dominique', 'Équateur', 'États-Unis', 'Grenade',
            'Guatemala', 'Guyana', 'Haïti', 'Honduras', 'Jamaïque', 'Mexique', 'Nicaragua', 'Panama',
            'Paraguay', 'Pérou', 'République dominicaine', 'Saint-Christophe-et-Niévès',
            'Saint-Vincent-et-les-Grenadines', 'Sainte-Lucie', 'Salvador', 'Suriname', 'Trinité-et-Tobago',
            'Uruguay', 'Venezuela',
        ],
        'Asie' => [
            'Afghanistan', 'Arabie saoudite', 'Arménie', 'Azerbaïdjan', 'Bahreïn', 'Bangladesh', 'Bhoutan',
            'Birmanie', 'Brunei', 'Cambodge', 'Chine', 'Corée du Nord', 'Corée du Sud',
            'Émirats arabes unis', 'Géorgie', 'Inde', 'Indonésie', 'Irak', 'Iran', 'Israël', 'Japon',
            'Jordanie', 'Kazakhstan', 'Kirghizistan', 'Koweït', 'Laos', 'Liban', 'Malaisie', 'Maldives',
            'Mongolie', 'Népal', 'Oman', 'Ouzbékistan', 'Pakistan', 'Palestine', 'Philippines', 'Qatar',
            'Singapour', 'Sri Lanka', 'Syrie', 'Tadjikistan', 'Thaïlande', 'Timor oriental', 'Turkménistan',
            'Turquie', 'Viêt Nam', 'Yémen',
        ],
        'Océanie' => [
            'Australie', 'Fidji', 'Îles Marshall', 'Îles Salomon', 'Kiribati', 'Micronésie', 'Nauru',
            'Nouvelle-Zélande', 'Palaos', 'Papouasie-Nouvelle-Guinée', 'Samoa', 'Tonga', 'Tuvalu', 'Vanuatu',
        ],
    ];

    /** Tous les pays du monde, plus « Autre pays » (valeur déjà possible avant la liste mondiale). */
    public static function monde(): array
    {
        return [...array_merge(...array_values(self::PAR_CONTINENT)), 'Autre pays'];
    }
}
