<?php

namespace App\Services;

use App\Models\BureauDocument;
use App\Models\BureauDocumentVersion;
use App\Models\BureauDossier;
use App\Models\Entreprise;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Lot 8.2 « NimbaJobs Bureau » : ajout d'un fichier dans un dossier (par l'équipe ou par le client).
 * Un même nom dans le dossier devient une nouvelle version ; un document à la corbeille en ressort.
 */
class BureauDocuments
{
    public const DISQUE = 'local'; // disque privé : storage/app/private

    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx'];

    public const TAILLE_MAX_KO = 10240;

    /** Règles de validation du fichier envoyé */
    public static function regles(): array
    {
        $liste = implode(',', self::EXTENSIONS);
        return ['fichier' => ['required', 'file', "mimes:{$liste}", "extensions:{$liste}", 'max:' . self::TAILLE_MAX_KO]];
    }

    public static function messages(): array
    {
        return [
            'fichier.required' => 'Choisissez un fichier.',
            'fichier.uploaded' => 'Le fichier n\'a pas pu être envoyé (10 Mo au plus).',
            'fichier.mimes' => 'Formats acceptés : PDF, JPG, PNG, Word ou Excel.',
            'fichier.extensions' => 'Formats acceptés : PDF, JPG, PNG, Word ou Excel.',
            'fichier.max' => 'Le fichier ne doit pas dépasser 10 Mo.',
        ];
    }

    /** Nom affiché : sans chemin ni caractères de contrôle, 200 caractères au plus */
    public static function nomPropre(UploadedFile $fichier): string
    {
        $nom = basename(str_replace('\\', '/', $fichier->getClientOriginalName()));
        $nom = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $nom) ?? '');
        if ($nom === '' || $nom === '.' || $nom === '..') {
            $nom = 'document.' . strtolower($fichier->getClientOriginalExtension() ?: 'pdf');
        }
        if (mb_strlen($nom) > 200) {
            $ext = pathinfo($nom, PATHINFO_EXTENSION);
            $nom = mb_substr(pathinfo($nom, PATHINFO_FILENAME), 0, 190) . ($ext !== '' ? '.' . mb_substr($ext, 0, 8) : '');
        }
        return $nom;
    }

    /** @return array{0: BureauDocument, 1: BureauDocumentVersion} */
    public static function ajouter(Entreprise $entreprise, BureauDossier $dossier, UploadedFile $fichier, ?User $auteur, bool $parClient = false): array
    {
        $nom = self::nomPropre($fichier);
        $chemin = $fichier->store("bureau/{$entreprise->id}/{$dossier->id}", self::DISQUE);
        if (!$chemin) {
            throw new \RuntimeException('Fichier non enregistré.');
        }
        try {
            return DB::transaction(function () use ($entreprise, $dossier, $fichier, $auteur, $parClient, $nom, $chemin) {
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(8002, ?)', [$dossier->id]);
                }
                $document = BureauDocument::where('dossier_id', $dossier->id)->where('nom_cle', BureauDocument::cle($nom))->first();
                if ($document) {
                    $document->update(['nom' => $nom, 'corbeille_le' => null, 'corbeille_par' => null]);
                } else {
                    $document = BureauDocument::create(['entreprise_id' => $entreprise->id, 'dossier_id' => $dossier->id,
                        'nom' => $nom, 'nom_cle' => BureauDocument::cle($nom), 'cree_par' => $auteur?->id]);
                }
                $version = BureauDocumentVersion::create([
                    'document_id' => $document->id, 'entreprise_id' => $entreprise->id,
                    'numero' => (int) $document->versions()->max('numero') + 1,
                    'chemin' => $chemin, 'taille' => $fichier->getSize(), 'mime' => $fichier->getMimeType(),
                    'ajoute_par' => $auteur?->id, 'par_client' => $parClient,
                ]);
                $document->touch();
                return [$document, $version];
            });
        } catch (\Throwable $e) {
            Storage::disk(self::DISQUE)->delete($chemin);
            throw $e;
        }
    }

    /** Supprime pour de bon un document et tous ses fichiers */
    public static function supprimer(BureauDocument $document): void
    {
        $chemins = $document->versions()->pluck('chemin')->all();
        $document->delete();
        Storage::disk(self::DISQUE)->delete($chemins);
    }

    /** Résumé pour l'équipe (noms des personnes pris dans l'équipe) */
    public static function resume(BureauDocument $d, array $noms): array
    {
        $versions = $d->versions;
        $derniere = $versions->first();
        $auteur = fn ($v) => $v->par_client ? 'Client' : ($noms[$v->ajoute_par] ?? 'Ancien membre');
        return [
            'id' => $d->id,
            'nom' => $d->nom,
            'version' => $derniere?->numero ?? 1,
            'taille' => $derniere?->taille ?? 0,
            'par_client' => (bool) $derniere?->par_client,
            'ajoute_par' => $derniere ? $auteur($derniere) : null,
            'modifie_le' => $derniere?->created_at?->toIso8601String(),
            'corbeille_le' => $d->corbeille_le?->toIso8601String(),
            'versions' => $versions->map(fn ($v) => [
                'numero' => $v->numero, 'taille' => $v->taille, 'par_client' => $v->par_client,
                'ajoute_par' => $auteur($v), 'ajoute_le' => $v->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
