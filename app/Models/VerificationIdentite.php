<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Lot A3.1 : pièce d'identité d'un particulier, vérifiée une fois par l'admin
 * avant son premier petit boulot. Les chemins des fichiers ne sont jamais
 * renvoyés : la pièce s'ouvre seulement par la route réservée à l'admin.
 */
class VerificationIdentite extends Model
{
    public const EN_ATTENTE = 'en_attente';
    public const VERIFIEE = 'verifiee';
    public const REFUSEE = 'refusee';

    public const TYPES = [
        'cni' => "Carte d'identité",
        'passeport' => 'Passeport',
        'carte_consulaire' => 'Carte consulaire',
        'permis' => 'Permis de conduire',
    ];

    /** Disque privé (storage/app/private), jamais servi par une URL publique */
    public const DISQUE = 'local';

    protected $table = 'verifications_identite';

    protected $fillable = ['user_id', 'type_piece', 'recto', 'verso', 'statut', 'motif', 'decide_par', 'decide_le', 'soumis_le'];

    protected $hidden = ['recto', 'verso'];

    protected $appends = ['a_recto', 'a_verso'];

    protected function casts(): array
    {
        return ['decide_le' => 'datetime', 'soumis_le' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getARectoAttribute(): bool
    {
        return $this->recto !== null;
    }

    public function getAVersoAttribute(): bool
    {
        return $this->verso !== null;
    }

    /** Supprime les fichiers du disque (la décision reste en base) */
    public function supprimerFichiers(): void
    {
        Storage::disk(self::DISQUE)->delete(array_filter([$this->recto, $this->verso]));
        $this->forceFill(['recto' => null, 'verso' => null])->save();
    }

    public static function estVerifiee(?User $user): bool
    {
        return $user !== null && self::where('user_id', $user->id)->where('statut', self::VERIFIEE)->exists();
    }
}
