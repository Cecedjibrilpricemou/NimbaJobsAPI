<?php

namespace App\Models;
use Tymon\JWTAuth\Contracts\JWTSubject;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;
     /**
     * Get the identifier that will be stored in the subject claim of the JWT.
     *
     * @return mixed
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     *
     * @return array
     */
    public function getJWTCustomClaims()
    {
        return [];
    }

    
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'password',
        'role'
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // Application d'authentification : jamais renvoyés au navigateur
        'totp_secret',
        'totp_secret_attente',
        'totp_dernier_pas',
        'codes_secours',
        // Connexion Google : seul « relié ou non » est montré
        'google_id',
    ];

    protected $appends = ['google_relie'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'cgu_acceptees_le' => 'datetime',
            'bloque_le' => 'datetime',
            'password' => 'hashed',
            'totp_secret' => 'encrypted',
            'totp_secret_attente' => 'encrypted',
            'totp_active_le' => 'datetime',
            'codes_secours' => 'array',
            'mot_de_passe_choisi' => 'boolean',
        ];
    }

    /** Un nouveau mot de passe (oubli, changement, admin) est un mot de passe choisi. */
    protected static function booted(): void
    {
        static::updating(function (User $user) {
            if ($user->isDirty('password') && !$user->isDirty('mot_de_passe_choisi')) {
                $user->mot_de_passe_choisi = true;
            }
        });
    }

    /** Compte relié à Google (l'identifiant lui-même n'est jamais renvoyé). */
    public function getGoogleRelieAttribute(): bool
    {
        return $this->google_id !== null;
    }
    /**
 * Relation avec le profil étudiant.
 */


/**
 * Relation avec le profil entreprise.
 */

 
public function entreprise()
{
    return $this->hasOne(Entreprise::class);
}

/**
 * Lot 4.1 : un membre invité n'est pas propriétaire de l'entreprise ;
 * « $user->entreprise » renvoie alors l'entreprise dont il est membre actif.
 * Un membre retiré n'a plus d'entreprise : son accès est coupé.
 */
public function getEntrepriseAttribute()
{
    $propre = $this->getRelationValue('entreprise');
    if ($propre || $this->role !== 'entreprise') {
        return $propre;
    }
    return $this->membreActif()?->entreprise;
}

/** Lot 4.1 : fiche de membre (null pour un propriétaire ou un candidat) */
public function membre()
{
    return $this->hasOne(Membre::class);
}

public function membreActif(): ?Membre
{
    $membre = $this->membre;
    return $membre && $membre->statut === Membre::ACTIF ? $membre : null;
}
// profile
public function profile()
{
    return $this->hasOne(Profile::class);
}

/** Lot A3.1 : pièce d'identité vérifiée par l'admin (particulier qui publie des petits boulots) */
public function verificationIdentite()
{
    return $this->hasOne(VerificationIdentite::class);
}

/** Lot A3.2 : petits boulots publiés par ce particulier */
public function petitsBoulots()
{
    return $this->hasMany(Offre::class, 'user_id');
}

/** Lot A3.2 : compte candidat bloqué par l'admin */
public function estBloque(): bool
{
    return $this->bloque_le !== null;
}

/**
 * Candidatures envoyées par l'utilisateur (étudiant).
 * NB lot 2 : l'ancienne relation "offres()" (belongsToMany) a été retirée :
 * elle pointait vers une table pivot qui n'existe pas. Pour une entreprise,
 * utiliser $user->entreprise->offres.
 */
public function candidatures()
{
    return $this->hasMany(Candidature::class);
}

/** Lot 7.1 : expériences vérifiées (fin de dossier ou de petit boulot) */
public function experiencesVerifiees()
{
    return $this->hasMany(ExperienceVerifiee::class)->orderByDesc('fin')->orderByDesc('id');
}


}
