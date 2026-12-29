<?php

namespace App\Services\Ia;

/**
 * Lecture de pages par l'IA, par envoi groupé. Remplacé par un faux dans les tests.
 */
interface LecteurIa
{
    /** Une clé d'API est configurée */
    public function disponible(): bool;

    /**
     * Envoie un lot de demandes. Chaque demande : consigne (system), texte de la
     * page, schéma JSON de la réponse et nombre maximum de jetons en sortie.
     *
     * @param array<string, array{consigne: string, texte: string, schema: array, max: int}> $demandes
     * @return string identifiant du lot
     */
    public function envoyer(string $modele, array $demandes): string;

    /**
     * Réponses d'un lot, ou null s'il est encore en cours.
     * statut : ok (donnees = JSON décodé), refus, schema (réponse hors schéma), coupee, erreur.
     *
     * @return null|list<array{demande: string, statut: string, donnees: ?array, entree: int, sortie: int}>
     */
    public function resultats(string $lot): ?array;
}
