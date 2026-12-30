<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Profil du candidat (étudiant, jeune diplômé ou professionnel).
 * Priorité 2 : ville, compétences, disponibilité, présentation et CV
 * enregistré une fois (réutilisable à chaque candidature).
 */
class Profile extends Model
{
    public const TYPES = ['etudiant', 'diplome', 'professionnel'];

    protected $guarded = ['id'];

    /** Les chemins internes du CV, de la lettre type et de la photo ne sont jamais exposés : on indique seulement s'ils existent */
    protected $hidden = ['cv', 'lettre', 'photo'];

    /**
     * Jamais montrés aux entreprises : le genre et l'âge sont les premiers
     * critères de discrimination à l'embauche. Visibles par le candidat et l'admin.
     */
    public const MASQUES_RECRUTEUR = ['sexe', 'date_naissance'];
    protected $appends = ['a_un_cv', 'a_une_lettre', 'a_une_photo'];

    protected function casts(): array
    {
        return [
            'competences' => 'array', 'date_naissance' => 'date:Y-m-d', 'alertes_email' => 'boolean', 'alertes_envoyees_le' => 'datetime',
            // Point 4 : contenu du CV généré
            'experiences' => 'array', 'formations' => 'array', 'langues' => 'array', 'liens' => 'array', 'cv_genere_le' => 'datetime',
            // Lot 11.1 : présent dans la CVthèque (choix du candidat)
            'cvtheque' => 'boolean', 'cvtheque_depuis' => 'datetime', 'cvtheque_cv' => 'boolean',
            // Lot 12 : établissement choisi par le candidat (avec le code de l'établissement)
            'etablissement_depuis' => 'datetime',
            // Photo du profil : mise sur le CV au choix d'un candidat « Professionnel »
            'photo_cv' => 'boolean',
        ];
    }

    /** Retire genre et date de naissance des profils joints à des candidatures (vue entreprise). */
    public static function masquerPourRecruteur(iterable $candidatures): void
    {
        foreach ($candidatures as $candidature) {
            $candidature->user?->profile?->makeHidden(self::MASQUES_RECRUTEUR);
        }
        // Lot 6.1 : offre en « CV anonyme », identité cachée jusqu'à l'entretien
        \App\Services\Anonymat::appliquer($candidatures);
        // Lot 7.1 : expériences vérifiées non masquées
        \App\Services\ExperiencesVerifiees::pourRecruteur($candidatures);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getAUnCvAttribute(): bool
    {
        return !empty($this->cv);
    }

    /** CVthèque : les entreprises abonnées peuvent télécharger ce CV (profil visible, accord donné, CV enregistré) */
    public function cvTelechargeable(): bool
    {
        return $this->cvtheque && $this->cvtheque_cv && !empty($this->cv);
    }

    public function getAUneLettreAttribute(): bool
    {
        return !empty($this->lettre);
    }

    public function getAUnePhotoAttribute(): bool
    {
        return !empty($this->photo);
    }

    /** Seul le type « Professionnel » peut mettre sa photo sur son CV */
    public function photoPossibleSurCv(): bool
    {
        return $this->type_profil === 'professionnel' && !empty($this->photo);
    }

    /** Photo en data URI (CV, export), ou null si absente */
    public function photoEnDataUri(): ?string
    {
        if (empty($this->photo)) return null;
        $octets = \Illuminate\Support\Facades\Storage::disk('local')->get($this->photo);
        return $octets ? 'data:image/jpeg;base64,' . base64_encode($octets) : null;
    }
}
