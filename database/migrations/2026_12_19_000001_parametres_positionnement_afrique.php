<?php

use App\Support\ParametresSite;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Positionnement : la plateforme s'adresse à tous les candidats (étudiants, jeunes diplômés,
 * professionnels) partout en Afrique, et plus seulement aux débutants en Guinée.
 *
 * Les nouveaux textes par défaut sont dans ParametresSite::DEFAUTS. Ici, on remplace en base
 * UNIQUEMENT les valeurs restées identiques aux anciens textes par défaut : un texte modifié
 * depuis Admin > Paramètres n'est jamais touché.
 */
return new class extends Migration
{
    /** Anciens textes par défaut (avant le 19/12/2026). */
    private const ANCIENS = [
        'slogan' => 'Stages et premiers emplois en Guinée',
        'description_courte' => 'La plateforme guinéenne qui rapproche étudiants, jeunes diplômés et entreprises autour des stages et des premiers emplois.',
        'titre_onglet' => 'Nimba Jobs — Stages et emplois en Guinée',
        'accueil_titre_1' => 'Trouvez votre stage.',
        'accueil_sous_titre' => 'Nimba Jobs met en relation les étudiants, les jeunes diplômés et les entreprises. Postulez avec votre CV en quelques clics, ou publiez vos offres gratuitement.',
        'etudiants_titre' => 'Étudiants & jeunes diplômés',
        'etudiants_points' => [
            'Toutes les offres de stage au même endroit, filtrables par ville',
            'Candidature en ligne avec lettre et CV en PDF',
            'Suivi du statut : en attente, acceptée, refusée',
        ],
        'faq' => [
            ['q' => "L'inscription est-elle payante ?", 'r' => 'Non. La création de compte, la consultation des offres et les candidatures sont gratuites pour les étudiants comme pour les entreprises.'],
            ['q' => 'Comment trouver un stage adapté à mon profil ?', 'r' => 'Dans la section « Offres de stage », recherchez par mot-clé (ex. Laravel, comptabilité) et filtrez par ville. Les offres ouvertes apparaissent en premier.'],
            ['q' => "Pourquoi mon compte entreprise n'est-il pas encore actif ?", 'r' => "Chaque entreprise est vérifiée par l'administrateur avant de pouvoir publier. Vous recevez l'accès dès la validation de votre inscription."],
            ['q' => 'Comment suivre mes candidatures ?', 'r' => "Depuis votre espace étudiant : chaque candidature affiche son statut (en attente, acceptée, refusée). Vous pouvez la retirer tant qu'elle est en attente."],
            ['q' => 'Mes données sont-elles protégées ?', 'r' => "Votre CV n'est accessible qu'à vous, à l'entreprise de l'offre concernée et à l'administrateur. Il n'est jamais publié en ligne."],
        ],
    ];

    public function up(): void
    {
        foreach (self::ANCIENS as $cle => $ancien) {
            $this->remplacer($cle, $ancien, ParametresSite::DEFAUTS[$cle][0]);
        }
        Cache::forget('parametres_site');
    }

    public function down(): void
    {
        foreach (self::ANCIENS as $cle => $ancien) {
            $this->remplacer($cle, ParametresSite::DEFAUTS[$cle][0], $ancien);
        }
        Cache::forget('parametres_site');
    }

    /** Remplace la valeur enregistrée seulement si elle vaut exactement $avant. */
    private function remplacer(string $cle, string|array $avant, string|array $apres): void
    {
        $ligne = DB::table('parametres')->where('cle', $cle)->first();
        if (!$ligne) {
            return; // jamais enregistrée : le texte par défaut du code s'applique déjà
        }
        $liste = is_array($avant);
        $actuel = $liste ? json_decode((string) $ligne->valeur, true) : $ligne->valeur;
        if ($actuel !== $avant) {
            return; // texte personnalisé par l'administrateur : on le garde
        }
        DB::table('parametres')->where('cle', $cle)->update([
            'valeur' => $liste ? json_encode(array_values($apres), JSON_UNESCAPED_UNICODE) : $apres,
            'updated_at' => now(),
        ]);
    }
};
