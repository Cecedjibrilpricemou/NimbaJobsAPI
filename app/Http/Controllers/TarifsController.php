<?php

namespace App\Http\Controllers;

use App\Services\Premium;

/** Lot « Nos formules » : tarifs et avantages pour le site public (sans numéros de paiement) */
class TarifsController extends Controller
{
    public function __invoke()
    {
        return response()->json(Premium::tarifsPublics());
    }
}
