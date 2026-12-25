<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 7.2 : passeport de compétences public */
class Passeport extends Model
{
    /** Blocs que la personne peut afficher (jamais l'âge, le genre, l'email ni l'adresse) */
    public const BLOCS = [
        'metier' => 'Métier et présentation',
        'experiences' => 'Expériences vérifiées',
        'competences' => 'Compétences',
        'langues' => 'Langues',
        'disponibilite' => 'Disponibilité',
        'ville' => 'Ville',
    ];

    public const BLOCS_PAR_DEFAUT = ['metier', 'experiences', 'competences'];

    /** Sans 0/O ni 1/I/L pour se lire et se recopier facilement */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id'];

    protected function casts(): array
    {
        return ['actif' => 'boolean', 'nom_complet' => 'boolean', 'telephone' => 'boolean', 'blocs' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function nouveauCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        } while (self::where('code', $code)->exists());

        return $code;
    }

    public function url(): string
    {
        return rtrim((string) config('app.front_url'), '/') . '/passeport/' . $this->code;
    }

    public function montre(string $bloc): bool
    {
        return in_array($bloc, $this->blocs ?? [], true);
    }
}
