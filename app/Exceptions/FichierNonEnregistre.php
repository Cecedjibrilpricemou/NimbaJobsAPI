<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Un fichier envoyé n'a pas pu être écrit sur le disque (volume plein,
 * droits du volume « fichiers »…). Le disque « local » ne lève pas
 * d'erreur de lui-même (throw => false) : sans cette exception, l'API
 * répondait « enregistré » sans fichier derrière.
 * La cause part dans les logs ; la personne voit un message clair (503).
 */
class FichierNonEnregistre extends RuntimeException
{
    public function __construct(public readonly string $disque, public readonly string $dossier, ?string $cause = null)
    {
        parent::__construct("Écriture impossible sur le disque « {$disque} » ({$dossier})" . ($cause ? " : {$cause}" : ''));
    }

    public function context(): array
    {
        return ['disque' => $this->disque, 'dossier' => $this->dossier];
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => 'Le fichier n\'a pas pu être enregistré. Réessayez dans quelques minutes ; si cela continue, prévenez-nous.',
            'fichier_non_enregistre' => true,
        ], 503);
    }
}
