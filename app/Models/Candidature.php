<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Candidature extends Model
{
    /*
     * Statuts possibles. La colonne s'appelle "status" (et non "statut") :
     * l'ancien code mélangeait les deux noms, donc certaines mises à jour
     * étaient silencieusement ignorées et le compteur "validées" restait à 0
     * (il cherchait en plus la valeur mal orthographiée "aceptee").
     */
    public const STATUS_EN_ATTENTE = 'en_attente'; // reçue, pas encore consultée
    public const STATUS_VUE        = 'vue';        // consultée par l'entreprise
    public const STATUS_ENTRETIEN  = 'entretien';  // entretien programmé
    public const STATUS_ACCEPTEE   = 'acceptee';
    public const STATUS_REFUSEE    = 'refusee';
    public const STATUS_ANNULEE    = 'annulee';    // acceptation annulée par l'entreprise (motif obligatoire)
    // Lot A3.3 : petits boulots (pas d'entretien : on retient directement)
    public const STATUS_RETENUE    = 'retenue';    // retenue pour la mission : les numéros sont partagés
    public const STATUS_TERMINEE   = 'terminee';   // mission terminée
    // Lot 2.1 : candidatures closes sans réponse de l'entreprise (réponse automatique de la plateforme)
    public const STATUS_CLOTUREE   = 'cloturee';
    public const STATUTS = [
        self::STATUS_EN_ATTENTE, self::STATUS_VUE, self::STATUS_ENTRETIEN,
        self::STATUS_ACCEPTEE, self::STATUS_REFUSEE, self::STATUS_ANNULEE,
        self::STATUS_RETENUE, self::STATUS_TERMINEE, self::STATUS_CLOTUREE,
    ];
    /** Lot 2.1 : statuts qui sont une vraie réponse de l'entreprise (ou de la personne qui publie) */
    public const STATUTS_REPONSE = [
        self::STATUS_ENTRETIEN, self::STATUS_ACCEPTEE, self::STATUS_REFUSEE, self::STATUS_RETENUE,
    ];
    /** Lot 2.1 : au-delà de ce nombre de jours sans réponse, l'entreprise est alertée */
    public const JOURS_ALERTE = 10;
    /** Lot A3.3 : qui a annulé une personne retenue */
    public const ANNULEE_PAR_PUBLIEUR = 'publieur';
    public const ANNULEE_PAR_CANDIDAT = 'candidat';
    /** Statuts où la candidature est encore "en cours" côté candidat */
    public const STATUTS_EN_COURS = [self::STATUS_EN_ATTENTE, self::STATUS_VUE, self::STATUS_ENTRETIEN];

    protected $fillable = [
        'user_id',
        'offre_id',
        'status',
        'lettre_motivation',
        'lettre_fichier', // lettre jointe en PDF (storage/app/private/lettres), à la place ou en plus du texte
        'cv', // chemin du PDF dans storage/app/private/cvs (ou ancien texte)
        'message_entreprise', // message de l'entreprise au candidat (motif, consignes...)
        'date_entretien',
        'lieu_entretien',
        'vue_le',
        'annulee_le',       // date de l'annulation de l'acceptation
        'motif_annulation', // motif donné par l'entreprise, envoyé au candidat
        'retenue_le',  // lot A3.3 : retenue pour un petit boulot
        'terminee_le', // lot A3.3 : mission terminée
        'annulee_par', // lot A3.3 : publieur | candidat
        'repondue_le',  // lot 2.1 : première vraie réponse (remplie automatiquement)
        'reponse_auto', // lot 2.1 : réponse automatique de la plateforme (statut « cloturee »)
        // Lot 6.2 : mode et durée de l'entretien, réponse de la personne candidate
        'mode_entretien', 'lien_entretien', 'duree_entretien',
        'entretien_reponse', 'entretien_reponse_le', 'entretien_reponse_message',
    ];

    protected function casts(): array
    {
        return ['date_entretien' => 'datetime', 'vue_le' => 'datetime', 'annulee_le' => 'datetime',
                'retenue_le' => 'datetime', 'terminee_le' => 'datetime', 'repondue_le' => 'datetime',
                'reponse_auto' => 'boolean',
                'duree_entretien' => 'integer', 'entretien_reponse_le' => 'datetime', 'entretien_rappel_le' => 'datetime',
                'visio_candidat_le' => 'datetime', 'visio_recruteur_le' => 'datetime', 'visio_fin_le' => 'datetime', 'visio_historise_le' => 'datetime'];
    }

    /**
     * Lot 2.1 : la date de la première vraie réponse est notée d'elle-même,
     * quel que soit l'écran qui change le statut (entreprise, admin, petits boulots).
     */
    protected static function booted(): void
    {
        static::saving(function (Candidature $c) {
            if ($c->isDirty('status') && !$c->repondue_le && !$c->reponse_auto
                && in_array($c->status, self::STATUTS_REPONSE, true)) {
                $c->repondue_le = now();
            }
        });
    }

    /** Lot 2.1 : nombre de jours sans réponse (null si l'entreprise a répondu) */
    public function getEnAttenteDepuisAttribute(): ?int
    {
        if (!in_array($this->status, self::STATUTS_EN_COURS, true) || $this->status === self::STATUS_ENTRETIEN
            || !$this->created_at) {
            return null;
        }
        return (int) $this->created_at->diffInDays(now());
    }

    /** Champs calculés ajoutés au JSON : le CV est-il un vrai fichier PDF ? une lettre est-elle jointe ? */
    protected $appends = ['cv_est_fichier', 'a_lettre_fichier', 'en_attente_depuis'];

    /** Le chemin du fichier n'est jamais renvoyé : la lettre se télécharge par sa route protégée */
    protected $hidden = ['lettre_fichier'];

    public function getALettreFichierAttribute(): bool
    {
        return !empty($this->attributes['lettre_fichier'] ?? null);
    }

    /**
     * Pas d'acceptation sans entretien : un entretien doit avoir été programmé
     * et son heure doit être passée.
     */
    public function entretienPasse(): bool
    {
        return $this->date_entretien !== null && $this->date_entretien->lte(now());
    }

    public function offre(): BelongsTo
    {
        return $this->belongsTo(Offre::class);
    }

    /** Point 5 : dossier de stage ouvert à l'acceptation (stage / alternance) */
    public function stage(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Stage::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Lot 6.1 : nom montré à l'entreprise (« Candidature n°12 » si le CV est anonyme) */
    public function nomPourEntreprise(): string
    {
        if (\App\Services\Anonymat::estAnonyme($this)) {
            return \App\Services\Anonymat::libelle($this);
        }
        $profil = $this->user?->profile;
        return trim(($profil->prenom ?? '') . ' ' . ($profil->nom ?? '')) ?: ($this->user?->email ?? 'Candidat');
    }

    /** Lot 6.1 : notes internes de l'équipe */
    public function notes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(NoteCandidature::class);
    }

    /**
     * Supprime du disque les PDF d'une liste de candidatures.
     *
     * Nécessaire car la suppression d'un utilisateur ou d'une offre supprime
     * les candidatures EN BASE par cascade (onDelete('cascade')), sans passer
     * par Laravel : les fichiers PDF resteraient orphelins sur le disque.
     */
    public static function supprimerFichiersCv(iterable $candidatures): void
    {
        foreach ($candidatures as $candidature) {
            if ($candidature->cv_est_fichier) {
                Storage::disk('local')->delete($candidature->cv);
            }
            if ($candidature->getAttributes()['lettre_fichier'] ?? null) {
                Storage::disk('local')->delete($candidature->getAttributes()['lettre_fichier']);
            }
        }
    }

    public function getCvEstFichierAttribute(): bool
    {
        return is_string($this->cv) && str_starts_with($this->cv, 'cvs/');
    }
}
