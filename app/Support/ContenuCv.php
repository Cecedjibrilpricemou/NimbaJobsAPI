<?php

namespace App\Support;

use App\Models\Profile;
use App\Models\User;

/**
 * Point 4 — règles des sections du CV et données passées aux modèles.
 * Ni genre, ni date de naissance : un CV sans critère de discrimination,
 * comme les profils montrés aux recruteurs. La photo n'y figure que si un
 * candidat « Professionnel » l'a choisi (case décochée par défaut).
 */
class ContenuCv
{
    public const MODELES = ['classique', 'moderne', 'elegant']; // lot 11.2 : « elegant » réservé à Plus
    public const NIVEAUX_LANGUE = ['Notions', 'Intermédiaire', 'Courant', 'Bilingue', 'Langue maternelle'];

    private const MOIS = '/^\d{4}-(0[1-9]|1[0-2])$/';
    private const LIEN = 'nullable|string|max:255|url:https,http';

    public static function regles(): array
    {
        return [
            'experiences' => 'present|array|max:15',
            'experiences.*.poste' => 'required|string|max:150',
            'experiences.*.structure' => 'required|string|max:150',
            'experiences.*.lieu' => 'nullable|string|max:100',
            'experiences.*.debut' => ['required', 'string', 'regex:' . self::MOIS],
            'experiences.*.fin' => ['nullable', 'string', 'regex:' . self::MOIS],
            'experiences.*.en_cours' => 'boolean',
            'experiences.*.description' => 'nullable|string|max:1000',

            'formations' => 'present|array|max:10',
            'formations.*.diplome' => 'required|string|max:150',
            'formations.*.etablissement' => 'required|string|max:150',
            'formations.*.debut' => 'nullable|integer|min:1960|max:2100',
            'formations.*.fin' => 'nullable|integer|min:1960|max:2100',
            'formations.*.details' => 'nullable|string|max:300',

            'langues' => 'present|array|max:8',
            'langues.*.langue' => 'required|string|max:50',
            'langues.*.niveau' => 'required|in:' . implode(',', self::NIVEAUX_LANGUE),

            'liens' => 'present|array',
            'liens.linkedin' => self::LIEN,
            'liens.github' => self::LIEN,
            'liens.portfolio' => self::LIEN,

            'cv_modele' => 'required|in:' . implode(',', self::MODELES),
            'photo_cv' => 'sometimes|boolean',
        ];
    }

    public static function messages(): array
    {
        return [
            'experiences.max' => '15 expériences au maximum.',
            'experiences.*.poste.required' => "Indiquez l'intitulé du poste.",
            'experiences.*.structure.required' => "Indiquez l'entreprise ou l'organisation.",
            'experiences.*.debut.required' => 'Indiquez le mois de début.',
            'experiences.*.debut.regex' => 'Date de début invalide.',
            'experiences.*.fin.regex' => 'Date de fin invalide.',
            'formations.max' => '10 formations au maximum.',
            'formations.*.diplome.required' => 'Indiquez le diplôme ou la formation.',
            'formations.*.etablissement.required' => "Indiquez l'établissement.",
            'langues.*.langue.required' => 'Indiquez la langue.',
            'langues.*.niveau.in' => 'Niveau de langue invalide.',
            'liens.*.url' => 'Le lien doit commencer par https://',
            'cv_modele.in' => 'Modèle de CV inconnu.',
        ];
    }

    /** Ne garde que les champs attendus (rien d'autre n'est stocké) */
    public static function nettoyer(array $valide): array
    {
        $garder = fn (array $liste, array $champs) => array_values(array_map(
            fn ($e) => array_intersect_key($e, array_flip($champs)), $liste
        ));

        $experiences = $garder($valide['experiences'] ?? [], ['poste', 'structure', 'lieu', 'debut', 'fin', 'en_cours', 'description']);
        foreach ($experiences as &$e) {
            $e['en_cours'] = (bool) ($e['en_cours'] ?? false);
            if ($e['en_cours']) $e['fin'] = null;
        }

        return [
            'experiences' => $experiences,
            'formations' => $garder($valide['formations'] ?? [], ['diplome', 'etablissement', 'debut', 'fin', 'details']),
            'langues' => $garder($valide['langues'] ?? [], ['langue', 'niveau']),
            'liens' => array_filter(array_intersect_key($valide['liens'] ?? [], array_flip(['linkedin', 'github', 'portfolio']))),
            'cv_modele' => $valide['cv_modele'],
            // Absente de la requête : le choix enregistré ne change pas
            ...(array_key_exists('photo_cv', $valide) ? ['photo_cv' => (bool) $valide['photo_cv']] : []),
        ];
    }

    /** Données envoyées au modèle Blade (profil + sections, éventuellement un brouillon non enregistré) */
    public static function pourModele(Profile $profil, User $user, ?array $brouillon = null, bool $apercu = false): array
    {
        $sections = $brouillon ?? [
            'experiences' => $profil->experiences ?? [],
            'formations' => $profil->formations ?? [],
            'langues' => $profil->langues ?? [],
            'liens' => $profil->liens ?? [],
            'cv_modele' => $profil->cv_modele ?? 'classique',
        ];
        // Lot 11.2 : modèle Plus visible en aperçu ; sans Plus, le PDF revient au modèle classique
        if (!$apercu && in_array($sections['cv_modele'], \App\Services\Plus::MODELES_CV, true) && !\App\Services\Plus::estPlus($user->id)) {
            $sections['cv_modele'] = 'classique';
        }

        // Expériences et formations : les plus récentes d'abord
        usort($sections['experiences'], fn ($a, $b) => strcmp(($b['en_cours'] ?? false) ? '9999' : ($b['fin'] ?? $b['debut']), ($a['en_cours'] ?? false) ? '9999' : ($a['fin'] ?? $a['debut'])));
        usort($sections['formations'], fn ($a, $b) => ($b['fin'] ?? $b['debut'] ?? 0) <=> ($a['fin'] ?? $a['debut'] ?? 0));

        $titre = match ($profil->type_profil) {
            'professionnel' => $profil->poste ?: $profil->domaine,
            'diplome' => trim(($profil->niveau_etude ? $profil->niveau_etude . ' — ' : '') . ($profil->domaine ?? '')),
            default => trim(($profil->filiere ?? '') . ($profil->niveau_etude ? ' · ' . $profil->niveau_etude : '')),
        };

        // Photo : « Professionnel » seulement, et seulement si le candidat l'a cochée
        $photoCv = (bool) ($sections['photo_cv'] ?? $profil->photo_cv);
        unset($sections['photo_cv']);

        return [
            'photo' => $photoCv && $profil->photoPossibleSurCv() ? $profil->photoEnDataUri() : null,
            'nom' => trim(($profil->prenom ?? '') . ' ' . mb_strtoupper($profil->nom ?? '')),
            'titre' => $titre ?: null,
            'email' => $user->email,
            'telephone' => $profil->telephone,
            'lieu' => implode(', ', array_filter([$profil->ville, $profil->pays])),
            'presentation' => $profil->presentation,
            'competences' => $profil->competences ?? [],
            'disponibilite' => $profil->disponibilite,
            ...$sections,
        ];
    }

    /** "2024-03" -> "mars 2024" */
    public static function mois(?string $valeur): string
    {
        if (!$valeur || !preg_match(self::MOIS, $valeur)) return '';
        [$a, $m] = explode('-', $valeur);
        $noms = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
        return $noms[(int) $m - 1] . ' ' . $a;
    }
}
