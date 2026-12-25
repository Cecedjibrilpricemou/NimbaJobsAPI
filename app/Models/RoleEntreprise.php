<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot 4.2 : rôle personnalisé d'une entreprise (permissions cochées) */
class RoleEntreprise extends Model
{
    public const PREFIXE = 'perso-';

    protected $table = 'roles_entreprise';

    protected $fillable = ['entreprise_id', 'nom', 'permissions', 'cree_par', 'modifie_par'];

    protected function casts(): array
    {
        return ['permissions' => 'array'];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    /** Valeur enregistrée dans membres.role */
    public function valeur(): string
    {
        return self::PREFIXE . $this->id;
    }
}
