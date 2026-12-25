<?php

namespace App\Http\Controllers;

use App\Services\Historique;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Lot 5.1 — page « Historique » de l'espace entreprise (lecture seule) */
class HistoriqueController extends Controller
{
    public function index(Request $request)
    {
        $filtres = $request->validate([
            'personne' => ['nullable', 'string', 'max:30'],
            'type' => ['nullable', Rule::in(array_keys(Historique::CATEGORIES))],
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:du'],
            'recherche' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ], ['au.after_or_equal' => 'La date de fin doit être après la date de début.']);
        return response()->json(Historique::liste(Auth::user()->entreprise, $filtres));
    }
}
