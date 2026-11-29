<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un paramètre du site (clé / valeur). Voir App\Support\ParametresSite. */
class Parametre extends Model
{
    protected $fillable = ['cle', 'valeur'];
}
