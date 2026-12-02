<?php

namespace App\Support;

/**
 * Conditions d'utilisation et politique de confidentialité.
 * Changer VERSION quand le texte change de façon importante : chaque
 * utilisateur devra accepter la nouvelle version à sa prochaine connexion.
 */
class Conditions
{
    public const VERSION = '2026-12-02';

    /** Règle de validation : case "J'accepte" cochée */
    public const REGLE = 'accepted';

    public const MESSAGE = "Vous devez accepter les conditions d'utilisation et la politique de confidentialité.";

    /** Champs à enregistrer sur le compte au moment de l'acceptation */
    public static function acceptation(): array
    {
        return ['cgu_version' => self::VERSION, 'cgu_acceptees_le' => now()];
    }
}
