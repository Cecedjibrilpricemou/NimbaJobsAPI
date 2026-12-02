<?php

namespace App\Services;

use App\Models\User;
use App\Support\Conditions;
use Illuminate\Support\Facades\Hash;

/**
 * Point 10 — le compte administrateur doit toujours exister.
 * Appelé au démarrage du conteneur de l'API (production et préproduction) :
 * crée l'admin défini par ADMIN_EMAIL / ADMIN_PASSWORD s'il n'existe pas.
 * Un admin existant n'est jamais modifié, sauf réinitialisation demandée.
 */
class CompteAdmin
{
    public const MDP_MIN = 12;

    /** @return array{statut: string, message: string} statut : cree | existe | reinitialise | erreur */
    public static function assurer(?string $email, ?string $motDePasse, bool $reinitialiser = false): array
    {
        $email = strtolower(trim((string) $email));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $admins = User::where('role', 'admin')->count();
            return $admins > 0
                ? ['statut' => 'existe', 'message' => "ADMIN_EMAIL non défini : {$admins} administrateur(s) déjà présent(s)."]
                : ['statut' => 'erreur', 'message' => "Aucun administrateur : définissez ADMIN_EMAIL et ADMIN_PASSWORD puis redémarrez l'API."];
        }

        $existant = User::where('email', $email)->first();

        if ($existant && $existant->role !== 'admin') {
            return ['statut' => 'erreur', 'message' => "{$email} existe déjà avec le rôle « {$existant->role} » : choisissez une autre adresse pour l'admin."];
        }

        if ($existant && !$reinitialiser) {
            return ['statut' => 'existe', 'message' => "Administrateur présent : {$email}."];
        }

        if (strlen((string) $motDePasse) < self::MDP_MIN) {
            return ['statut' => 'erreur', 'message' => 'ADMIN_PASSWORD doit contenir au moins ' . self::MDP_MIN . ' caractères.'];
        }

        $admin = $existant ?? new User(['email' => $email]);
        $admin->forceFill([
            'password' => Hash::make($motDePasse),
            'role' => 'admin',
            // Connexion possible tout de suite (le code de connexion part sur cette adresse)
            'email_verified_at' => $admin->email_verified_at ?? now(),
            'cgu_version' => Conditions::VERSION,
            'cgu_acceptees_le' => $admin->cgu_acceptees_le ?? now(),
        ])->save();

        return $existant
            ? ['statut' => 'reinitialise', 'message' => "Mot de passe administrateur réinitialisé : {$email}."]
            : ['statut' => 'cree', 'message' => "Administrateur créé : {$email}."];
    }
}
