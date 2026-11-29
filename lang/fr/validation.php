<?php

/*
|--------------------------------------------------------------------------
| Messages de validation en français (lot 4)
|--------------------------------------------------------------------------
| Laravel n'embarque que l'anglais : sans ce fichier, les erreurs non
| personnalisées s'affichaient en anglais dans l'application
| (ex. "The salaire field must not be greater than 999999.99.").
| Activé par APP_LOCALE=fr dans .env. Seules les règles utilisées dans le
| projet sont traduites ; les autres retombent sur l'anglais.
*/

return [
    'after_or_equal' => 'Le champ :attribute doit être une date postérieure ou égale au :date.',
    'date'           => 'Le champ :attribute n\'est pas une date valide.',
    'email'          => 'Le champ :attribute doit être une adresse email valide.',
    'exists'         => 'La valeur sélectionnée pour :attribute est invalide.',
    'file'           => 'Le champ :attribute doit être un fichier.',
    'in'             => 'La valeur sélectionnée pour :attribute est invalide.',
    'integer'        => 'Le champ :attribute doit être un nombre entier.',
    'max'            => [
        'numeric' => 'Le champ :attribute ne doit pas dépasser :max.',
        'file'    => 'Le fichier :attribute ne doit pas dépasser :max Ko.',
        'string'  => 'Le champ :attribute ne doit pas dépasser :max caractères.',
        'array'   => 'Le champ :attribute ne doit pas contenir plus de :max éléments.',
    ],
    'mimes'          => 'Le champ :attribute doit être un fichier de type : :values.',
    'min'            => [
        'numeric' => 'Le champ :attribute doit être supérieur ou égal à :min.',
        'file'    => 'Le fichier :attribute doit faire au moins :min Ko.',
        'string'  => 'Le champ :attribute doit contenir au moins :min caractères.',
        'array'   => 'Le champ :attribute doit contenir au moins :min éléments.',
    ],
    'numeric'        => 'Le champ :attribute doit être un nombre.',
    'regex'          => 'Le format du champ :attribute est invalide.',
    'required'       => 'Le champ :attribute est obligatoire.',
    'string'         => 'Le champ :attribute doit être une chaîne de caractères.',
    'unique'         => 'Cette valeur de :attribute est déjà utilisée.',
    'url'            => 'Le champ :attribute doit être une adresse web valide.',

    /* Noms lisibles des champs, utilisés à la place de :attribute */
    'attributes' => [
        'email'               => 'email',
        'password'            => 'mot de passe',
        'titre'               => 'titre',
        'description'         => 'description',
        'location'            => 'lieu',
        'localisation'        => 'localisation',
        'duree'               => 'durée',
        'salaire'             => 'gratification',
        'date_debut'          => 'date de début',
        'date_fin'            => 'date de fin',
        'lettre_motivation'   => 'lettre de motivation',
        'cv'                  => 'CV',
        'offre_id'            => 'offre',
        'nom'                 => 'nom',
        'prenom'              => 'prénom',
        'niveau_etude'        => 'niveau d\'étude',
        'filiere'             => 'filière',
        'etablissement'       => 'établissement',
        'telephone'           => 'téléphone',
        'nom_entreprise'      => 'nom de l\'entreprise',
        'secteur_activite'    => 'secteur d\'activité',
        'contact'             => 'contact',
        'sujet'               => 'sujet',
        'message'             => 'message',
        'ancien_mot_de_passe' => 'mot de passe actuel',
        'nouveau_mot_de_passe'=> 'nouveau mot de passe',
    ],
];
