<?php

namespace App\Services;

use App\Models\Candidature;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Suppression complète d'un compte : la base (suppression en cascade) ET les
 * fichiers privés que la base ne supprime pas du disque :
 *  - CV joints aux candidatures (du candidat, ou reçues sur les offres de l'entreprise) ;
 *  - CV enregistré dans le profil ;
 *  - pièces KYC de l'entreprise ;
 *  - pièce d'identité du particulier (petits boulots, lot A3.1).
 * Utilisée par l'admin et par l'utilisateur lui-même ("Supprimer mon compte").
 */
class SuppressionCompte
{
    public static function supprimer(User $user): void
    {
        $offreIds = $user->entreprise?->offres()->pluck('id') ?? collect();
        Candidature::supprimerFichiersCv(
            Candidature::where('user_id', $user->id)->orWhereIn('offre_id', $offreIds)->get()
        );

        $cvProfil = Profile::where('user_id', $user->id)->value('cv');
        if ($cvProfil) {
            Storage::disk('local')->delete($cvProfil);
        }

        if ($user->entreprise) {
            Storage::disk('local')->deleteDirectory('kyc/' . $user->entreprise->id);
        }
        Storage::disk('local')->deleteDirectory('identites/' . $user->id);

        $user->delete();
    }
}
