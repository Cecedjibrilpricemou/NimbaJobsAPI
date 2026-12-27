<?php

namespace App\Http\Controllers;

use App\Support\ParametresSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * Paramètres du site (Admin > Paramètres).
 *
 *  GET    /parametres        public : textes du site (défauts + valeurs modifiées)
 *  PUT    /parametres        admin  : mise à jour (partielle) validée
 *  POST   /parametres/logo   admin  : envoi du logo (PNG, JPG, WebP — 1 Mo max)
 *  DELETE /parametres/logo   admin  : retour à l'icône par défaut
 *  GET    /parametres/logo   public : lecture du logo
 *
 *  POST   /parametres/photos/{emplacement}   admin  : envoi d'une photo du site (JPG, PNG, WebP — 2 Mo max)
 *  DELETE /parametres/photos/{emplacement}   admin  : retour à la photo d'origine du site
 *  GET    /parametres/photos/{emplacement}   public : lecture de la photo
 *  emplacement : accueil_1, accueil_2, accueil_3 (haut de page) ou entreprises (bloc entreprises)
 */
class ParametreController extends Controller
{
    /** Disque privé : le logo est servi par l'API (pas besoin de "storage:link"). */
    private const DISQUE = 'local';
    private const DOSSIER_LOGO = 'branding';
    private const DOSSIER_PHOTOS = 'branding/photos';

    /** Emplacements des photos du site (clé de paramètre : "photo_" + emplacement). */
    public const EMPLACEMENTS_PHOTOS = ['accueil_1', 'accueil_2', 'accueil_3', 'entreprises', 'connexion', 'connexion_pro'];

    public function index()
    {
        // Point 10 : le front affiche un bandeau « Préproduction » quand APP_ENV=staging
        return response()->json([...ParametresSite::tous(), 'environnement' => app()->environment()]);
    }

    public function update(Request $request)
    {
        // Seules les clés connues sont prises en compte (les autres sont ignorées)
        $donnees = $request->only(array_keys(ParametresSite::DEFAUTS));

        $validator = Validator::make($donnees, ParametresSite::regles(), [
            'logo_url.prohibited' => 'Le logo se modifie avec le bouton d’envoi de fichier.',
            'photo_*.prohibited'  => 'Les photos se modifient avec le bouton d’envoi de fichier.',
            '*.url'               => 'Le lien doit commencer par https://',
            'telephone.regex'     => 'Numéro invalide (chiffres, espaces, + et tirets).',
            'whatsapp.regex'      => 'Numéro WhatsApp invalide.',
        ], [
            'nom_plateforme' => 'nom de la plateforme', 'description_courte' => 'description',
            'titre_onglet' => "titre de l'onglet", 'email_contact' => 'email de contact',
            'accueil_titre_1' => 'titre (ligne 1)', 'accueil_titre_2' => 'titre (ligne 2)',
            'accueil_sous_titre' => 'sous-titre', 'etudiants_titre' => 'titre de la carte étudiants',
            'entreprises_titre' => 'titre de la carte entreprises', 'cta_titre' => "titre de l'appel à l'action",
            'etudiants_points.*' => 'point (étudiants)', 'entreprises_points.*' => 'point (entreprises)',
            'faq.*.q' => 'question', 'faq.*.r' => 'réponse',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        ParametresSite::enregistrer($validator->validated());

        return response()->json([
            'message'    => 'Paramètres enregistrés.',
            'parametres' => ParametresSite::tous(),
        ]);
    }

    public function envoyerLogo(Request $request)
    {
        // SVG volontairement exclu : un SVG peut contenir du JavaScript (risque XSS)
        $request->validate([
            'logo' => 'required|file|mimes:png,jpg,jpeg,webp|max:1024',
        ], [
            'logo.mimes' => 'Le logo doit être une image PNG, JPG ou WebP.',
            'logo.max'   => 'Le logo ne doit pas dépasser 1 Mo.',
        ]);

        $this->supprimerFichiersLogo();
        $fichier = $request->file('logo');
        \App\Support\Fichiers::enregistrer($fichier, self::DOSSIER_LOGO, self::DISQUE, 'logo.' . $fichier->extension());

        // "?v=" change à chaque envoi : le navigateur ne garde pas l'ancien logo en cache
        ParametresSite::enregistrer(['logo_url' => '/parametres/logo?v=' . time()]);

        return response()->json(['message' => 'Logo enregistré.', 'parametres' => ParametresSite::tous()]);
    }

    public function supprimerLogo()
    {
        $this->supprimerFichiersLogo();
        ParametresSite::enregistrer(['logo_url' => null]);

        return response()->json(['message' => 'Logo supprimé.', 'parametres' => ParametresSite::tous()]);
    }

    public function logo()
    {
        $chemin = collect(Storage::disk(self::DISQUE)->files(self::DOSSIER_LOGO))->first();

        if (!$chemin) {
            return response()->json(['message' => 'Aucun logo.'], 404);
        }

        return Storage::disk(self::DISQUE)->response($chemin, null, [
            'Cache-Control'          => 'public, max-age=31536000, immutable', // l'URL change à chaque envoi
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function supprimerFichiersLogo(): void
    {
        Storage::disk(self::DISQUE)->delete(Storage::disk(self::DISQUE)->files(self::DOSSIER_LOGO));
    }

    public function envoyerPhoto(Request $request, string $emplacement)
    {
        // SVG exclu (peut contenir du JavaScript) ; 2 Mo suffisent pour une photo web
        $request->validate([
            'photo' => 'required|file|mimes:png,jpg,jpeg,webp|max:2048',
        ], [
            'photo.required' => 'Choisissez une photo.',
            'photo.mimes'    => 'La photo doit être une image JPG, PNG ou WebP.',
            'photo.max'      => 'La photo ne doit pas dépasser 2 Mo.',
        ]);

        $this->supprimerFichiersPhoto($emplacement);
        $fichier = $request->file('photo');
        \App\Support\Fichiers::enregistrer($fichier, self::DOSSIER_PHOTOS, self::DISQUE, $emplacement . '.' . $fichier->extension());

        // "?v=" change à chaque envoi : le navigateur ne garde pas l'ancienne photo en cache
        ParametresSite::enregistrer(['photo_' . $emplacement => '/parametres/photos/' . $emplacement . '?v=' . time()]);

        return response()->json(['message' => 'Photo enregistrée.', 'parametres' => ParametresSite::tous()]);
    }

    public function supprimerPhoto(string $emplacement)
    {
        $this->supprimerFichiersPhoto($emplacement);
        ParametresSite::enregistrer(['photo_' . $emplacement => null]);

        return response()->json(['message' => 'Photo d’origine rétablie.', 'parametres' => ParametresSite::tous()]);
    }

    public function photo(string $emplacement)
    {
        $chemin = $this->fichiersPhoto($emplacement)[0] ?? null;

        if (!$chemin) {
            return response()->json(['message' => 'Aucune photo.'], 404);
        }

        return Storage::disk(self::DISQUE)->response($chemin, null, [
            'Cache-Control'          => 'public, max-age=31536000, immutable', // l'URL change à chaque envoi
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Fichiers d'un emplacement (une seule photo, mais l'extension peut changer d'un envoi à l'autre). */
    private function fichiersPhoto(string $emplacement): array
    {
        return array_values(array_filter(
            Storage::disk(self::DISQUE)->files(self::DOSSIER_PHOTOS),
            fn (string $f) => str_starts_with(basename($f), $emplacement . '.')
        ));
    }

    private function supprimerFichiersPhoto(string $emplacement): void
    {
        Storage::disk(self::DISQUE)->delete($this->fichiersPhoto($emplacement));
    }
}
