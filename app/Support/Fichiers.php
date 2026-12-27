<?php

namespace App\Support;

use App\Exceptions\FichierNonEnregistre;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Écriture des fichiers envoyés, avec vérification.
 * Les disques gardent « throw => false » (une lecture d'un fichier absent
 * renvoie null, le code s'y attend) : c'est ici qu'un échec d'écriture
 * devient une erreur, au lieu d'un chemin « false » enregistré en base.
 */
class Fichiers
{
    /** Range le fichier dans $dossier (nom aléatoire, ou $nom) et renvoie son chemin */
    public static function enregistrer(UploadedFile $fichier, string $dossier, string $disque = 'local', ?string $nom = null): string
    {
        $chemin = $nom === null ? $fichier->store($dossier, $disque) : $fichier->storeAs($dossier, $nom, $disque);
        if (!is_string($chemin) || $chemin === '') {
            throw new FichierNonEnregistre($disque, $dossier, error_get_last()['message'] ?? null);
        }
        return $chemin;
    }

    /** Écrit un contenu produit par la plateforme (PDF généré…) */
    public static function ecrire(string $chemin, string $contenu, string $disque = 'local'): void
    {
        if (!Storage::disk($disque)->put($chemin, $contenu)) {
            throw new FichierNonEnregistre($disque, dirname($chemin), error_get_last()['message'] ?? null);
        }
    }

    /** Copie un fichier déjà enregistré (CV du profil joint à une candidature) */
    public static function copier(string $source, string $destination, string $disque = 'local'): void
    {
        if (!Storage::disk($disque)->copy($source, $destination)) {
            throw new FichierNonEnregistre($disque, dirname($destination), error_get_last()['message'] ?? null);
        }
    }

    /** Le disque accepte-t-il une écriture ? (point de santé) */
    public static function disqueInscriptible(string $disque = 'local'): bool
    {
        $chemin = 'sante/' . bin2hex(random_bytes(8)) . '.txt';
        try {
            $ok = Storage::disk($disque)->put($chemin, 'ok') && Storage::disk($disque)->get($chemin) === 'ok';
            Storage::disk($disque)->delete($chemin);
            return $ok;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }
}
