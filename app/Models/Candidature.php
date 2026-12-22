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
    public const STATUTS = [
        self::STATUS_EN_ATTENTE, self::STATUS_VUE, self::STATUS_ENTRETIEN,
        self::STATUS_ACCEPTEE, self::STATUS_REFUSEE, self::STATUS_ANNULEE,
        self::STATUS_RETENUE, self::STATUS_TERMINEE,
    ];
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
    ];

    protected function casts(): array
    {
        return ['date_entretien' => 'datetime', 'vue_le' => 'datetime', 'annulee_le' => 'datetime',
                'retenue_le' => 'datetime', 'terminee_le' => 'datetime'];
    }

    /** Champs calculés ajoutés au JSON : le CV est-il un vrai fichier PDF ? une lettre est-elle jointe ? */
    protected $appends = ['cv_est_fichier', 'a_lettre_fichier'];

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
