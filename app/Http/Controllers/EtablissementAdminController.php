<?php

namespace App\Http\Controllers;

use App\Models\Etablissement;
use App\Services\Etablissements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Lot 12 : l'admin crée les établissements, leur code (étudiants) et leur lien d'espace */
class EtablissementAdminController extends Controller
{
    public function index()
    {
        $lignes = Etablissement::withCount('profils as etudiants')->orderBy('nom')->limit(500)->get()
            ->each(fn ($e) => $e->makeVisible('jeton_espace'));
        return response()->json(['lignes' => $lignes]);
    }

    public function store(Request $request)
    {
        $e = Etablissement::create([...$request->validate($this->regles(true)),
            'code' => Etablissements::nouveauCode(), 'jeton_espace' => Etablissements::nouveauJeton(), 'actif' => true, 'cree_par' => Auth::id()]);
        return response()->json(['message' => "Établissement créé. Code à donner aux étudiants : {$e->code}.",
            'etablissement' => $e->makeVisible('jeton_espace')], 201);
    }

    public function update(Request $request, string $id)
    {
        $e = Etablissement::findOrFail($id);
        $e->update($request->validate($this->regles(false)));
        return response()->json(['message' => 'Établissement modifié.', 'etablissement' => $e->makeVisible('jeton_espace')]);
    }

    /** Nouveau lien d'espace : l'ancien ne fonctionne plus */
    public function nouveauLien(string $id)
    {
        $e = Etablissement::findOrFail($id);
        $e->update(['jeton_espace' => Etablissements::nouveauJeton()]);
        return response()->json(['message' => "Nouveau lien créé. L'ancien ne fonctionne plus.", 'etablissement' => $e->makeVisible('jeton_espace')]);
    }

    private function regles(bool $creation): array
    {
        $r = $creation ? 'required' : 'sometimes';
        return [
            'nom' => [$r, 'string', 'min:2', 'max:150'],
            'type' => [$r, Rule::in(Etablissement::TYPES)],
            'ville' => ['nullable', 'string', 'max:80'],
            'pays' => ['nullable', 'string', 'max:80'],
            'email_contact' => ['nullable', 'email', 'max:190'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }
}
