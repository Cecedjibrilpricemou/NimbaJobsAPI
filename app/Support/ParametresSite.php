<?php

namespace App\Support;

use App\Models\Parametre;
use Illuminate\Support\Facades\Cache;

/**
 * Paramètres du site modifiables depuis Admin > Paramètres.
 *
 * DEFAUTS liste TOUTES les clés autorisées avec :
 *   - leur valeur par défaut (textes actuels du site) ;
 *   - leur règle de validation.
 * Ajouter un paramètre = ajouter une ligne ici (et l'utiliser dans le front).
 *
 * Les listes (points des cartes, FAQ) sont stockées en JSON.
 */
class ParametresSite
{
    private const CLE_CACHE = 'parametres_site';

    /** Clés oui/non : enregistrées « 1 » ou « 0 », rendues en booléen */
    private const BOOLEENS = ['impact_public'];

    public const DEFAUTS = [
        // ----- Identité -----
        'nom_plateforme'     => ['Nimba Jobs', 'required|string|max:60'],
        'slogan'             => ['Stages et emplois partout en Afrique', 'required|string|max:120'],
        'description_courte' => ["La plateforme panafricaine de l'emploi : stages, premiers emplois et nouveaux postes pour les étudiants, les jeunes diplômés et les professionnels.", 'required|string|max:300'],
        'titre_onglet'       => ['Nimba Jobs — Stages et emplois en Afrique', 'required|string|max:80'],
        'logo_url'           => [null, 'prohibited'], // géré par l'envoi de logo uniquement

        // ----- Photos du site (null = photo d'origine fournie par le site) -----
        // Gérées par l'envoi de fichier uniquement (ParametreController::envoyerPhoto)
        'photo_accueil_1'    => [null, 'prohibited'],
        'photo_accueil_2'    => [null, 'prohibited'],
        'photo_accueil_3'    => [null, 'prohibited'],
        'photo_entreprises'  => [null, 'prohibited'],
        'photo_connexion'    => [null, 'prohibited'], // connexion et inscription des candidats
        'photo_connexion_pro' => [null, 'prohibited'], // connexion et inscription des entreprises

        // ----- Contact et réseaux (vide = non affiché) -----
        'telephone'          => ['+224 627 08 26 01', 'nullable|string|max:30|regex:/^\+?[0-9 ()-]{6,30}$/'],
        'email_contact'      => [null, 'nullable|email|max:120'],
        'adresse'            => ['Conakry, Guinée', 'nullable|string|max:150'],
        'facebook'           => [null, 'nullable|url:https|max:255'],
        'linkedin'           => [null, 'nullable|url:https|max:255'],
        'instagram'          => [null, 'nullable|url:https|max:255'],
        'whatsapp'           => [null, 'nullable|string|max:30|regex:/^\+?[0-9 ]{6,30}$/'],

        // ----- Lot 3.1 : tarifs et paiement hors plateforme (vide = pas encore en vente) -----
        'prix_pro_6'          => [null, 'nullable|integer|min:0|max:1000000000'],
        'prix_pro_12'         => [null, 'nullable|integer|min:0|max:1000000000'],
        'prix_entreprise_6'   => [null, 'nullable|integer|min:0|max:1000000000'],
        'prix_entreprise_12'  => [null, 'nullable|integer|min:0|max:1000000000'],
        // Lot C4 : Pass Cabinet (comptes cabinet seulement)
        'prix_cabinet_6'      => [null, 'nullable|integer|min:0|max:1000000000'],
        'prix_cabinet_12'     => [null, 'nullable|integer|min:0|max:1000000000'],
        // Lot 11.2 : formule candidat Plus (null = pas en vente)
        'prix_plus_3'         => [null, 'nullable|integer|min:0|max:1000000000'],
        'prix_plus_12'        => [null, 'nullable|integer|min:0|max:1000000000'],
        // Lot 12 : rapport d'impact public (page /impact), désactivé tant que l'admin ne l'a pas publié
        'impact_public'       => [false, 'boolean'],
        'packs_credits'       => [[], 'present|array|max:6'], // [{credits, prix}]
        'credits_par_mois_pro'        => [2, 'required|integer|min:0|max:100'], // inclus dans le pass
        'credits_par_mois_entreprise' => [6, 'required|integer|min:0|max:100'],
        'credits_par_mois_cabinet'    => [10, 'required|integer|min:0|max:100'],
        'devise_tarifs'       => ['GNF', 'required|string|size:3'],
        'paiement_orange_money' => [null, 'nullable|string|max:30|regex:/^\+?[0-9 ]{6,30}$/'],
        'paiement_mtn'          => [null, 'nullable|string|max:30|regex:/^\+?[0-9 ]{6,30}$/'],
        'paiement_titulaire'    => [null, 'nullable|string|max:120'],

        // ----- Page d'accueil -----
        'accueil_titre_1'      => ['Trouvez votre stage ou votre emploi.', 'required|string|max:80'],
        'accueil_titre_2'      => ['Recrutez vos futurs talents.', 'nullable|string|max:80'],
        'accueil_sous_titre'   => ["Nimba Jobs met en relation les candidats de toute l'Afrique (étudiants, jeunes diplômés et professionnels) avec les entreprises qui recrutent. Postulez avec votre CV en quelques clics, ou publiez vos offres gratuitement.", 'required|string|max:400'],
        'etudiants_titre'      => ['Candidats : stage, premier emploi ou nouveau poste', 'required|string|max:80'],
        'etudiants_points'     => [[
            'Stages et emplois au même endroit, filtrables par pays et par ville',
            'Candidature en ligne avec lettre et CV en PDF',
            'Suivi de chaque candidature : envoyée, consultée, entretien, décision',
        ], 'required|array|min:1|max:6'],
        'entreprises_titre'    => ['Entreprises & recruteurs', 'required|string|max:80'],
        'entreprises_points'   => [[
            '3 offres ouvertes gratuitement, en même temps',
            'Candidatures centralisées : lettres, CV, réponses en un clic',
            "Comptes vérifiés par l'administrateur : des offres fiables",
        ], 'required|array|min:1|max:6'],
        'cta_titre'            => ['Prêt à démarrer ?', 'required|string|max:80'],
        'cta_texte'            => ["Créer un compte prend moins d'une minute. C'est gratuit.", 'nullable|string|max:200'],

        // ----- FAQ -----
        'faq' => [[
            ['q' => "L'inscription est-elle payante ?", 'r' => 'Non. La création de compte, la consultation des offres et les candidatures sont gratuites pour les candidats comme pour les entreprises.'],
            ['q' => 'Comment trouver une offre adaptée à mon profil ?', 'r' => 'Dans la section « Offres », recherchez par mot-clé (ex. Laravel, comptabilité) et filtrez par type, pays ou ville. Les offres ouvertes apparaissent en premier.'],
            ['q' => "Pourquoi mon compte entreprise n'est-il pas encore actif ?", 'r' => "Chaque entreprise est vérifiée par l'administrateur avant de pouvoir publier. Vous recevez l'accès dès la validation de votre inscription."],
            ['q' => 'Comment suivre mes candidatures ?', 'r' => "Depuis votre espace candidat : chaque candidature affiche son statut (en attente, acceptée, refusée). Vous pouvez la retirer tant qu'elle est en attente."],
            ['q' => 'Mes données sont-elles protégées ?', 'r' => "Votre CV n'est accessible qu'à vous, à l'entreprise de l'offre concernée et à l'administrateur. Il n'est jamais publié en ligne."],
        ], 'present|array|max:15'],
    ];

    /** Règles supplémentaires pour le contenu des listes. */
    public const REGLES_LISTES = [
        'etudiants_points.*'   => 'required|string|max:150',
        'entreprises_points.*' => 'required|string|max:150',
        'faq.*.q'              => 'required|string|max:200',
        'faq.*.r'              => 'required|string|max:1000',
        'packs_credits.*.credits' => 'required|integer|min:1|max:1000',
        'packs_credits.*.prix'    => 'required|integer|min:0|max:1000000000',
    ];

    /** Tous les paramètres (défauts + valeurs modifiées), mis en cache. */
    public static function tous(): array
    {
        return Cache::rememberForever(self::CLE_CACHE, function () {
            $valeurs = array_map(fn ($d) => $d[0], self::DEFAUTS);

            foreach (Parametre::all() as $p) {
                if (array_key_exists($p->cle, self::DEFAUTS)) {
                    $valeurs[$p->cle] = self::estListe($p->cle) ? json_decode($p->valeur, true) : $p->valeur;
                }
            }
            foreach (self::BOOLEENS as $cle) {
                $valeurs[$cle] = filter_var($valeurs[$cle], FILTER_VALIDATE_BOOLEAN);
            }

            return $valeurs;
        });
    }

    /** Enregistre des valeurs (déjà validées) puis vide le cache. */
    public static function enregistrer(array $valeurs): void
    {
        foreach ($valeurs as $cle => $valeur) {
            if (!array_key_exists($cle, self::DEFAUTS)) {
                continue;
            }
            Parametre::updateOrCreate(
                ['cle' => $cle],
                ['valeur' => self::estListe($cle) ? json_encode(array_values($valeur), JSON_UNESCAPED_UNICODE)
                    : (in_array($cle, self::BOOLEENS, true) ? (filter_var($valeur, FILTER_VALIDATE_BOOLEAN) ? '1' : '0') : $valeur)]
            );
        }
        Cache::forget(self::CLE_CACHE);
    }

    /** Règles de validation pour une mise à jour partielle. */
    public static function regles(): array
    {
        $regles = [];
        foreach (self::DEFAUTS as $cle => [, $regle]) {
            $regles[$cle] = 'sometimes|' . $regle;
        }
        return $regles + self::REGLES_LISTES;
    }

    private static function estListe(string $cle): bool
    {
        return is_array(self::DEFAUTS[$cle][0]);
    }
}
