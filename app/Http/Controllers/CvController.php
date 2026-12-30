<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use App\Support\ContenuCv;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Point 4 — générateur de CV.
 *  - GET  /cv           : sections enregistrées
 *  - PUT  /cv           : enregistre les sections et le modèle
 *  - POST /cv/apercu    : aperçu HTML d'un brouillon (rien n'est enregistré)
 *  - GET  /cv/pdf       : télécharge le CV en PDF
 *  - POST /cv/utiliser  : le PDF devient le CV du profil (réutilisé aux candidatures)
 * Le même modèle Blade sert à l'aperçu et au PDF : ce que voit le candidat
 * est exactement ce qui sera envoyé.
 */
class CvController extends Controller
{
    private const DISQUE_CV = 'local';

    public function show(Request $request)
    {
        $profil = $this->profil($request);
        if (!$profil) return $this->sansProfil();

        return response()->json([
            'experiences' => $profil->experiences ?? [],
            'formations' => $profil->formations ?? [],
            'langues' => $profil->langues ?? [],
            'liens' => (object) ($profil->liens ?? []),
            'cv_modele' => $profil->cv_modele ?? 'classique',
            'cv_genere_le' => $profil->cv_genere_le,
            'a_un_cv' => $profil->a_un_cv,
            'identite_complete' => (bool) ($profil->nom && $profil->prenom),
            'photo_cv' => (bool) $profil->photo_cv,
            'a_une_photo' => $profil->a_une_photo,
            'photo_possible' => $profil->photoPossibleSurCv(),
            'type_profil' => $profil->type_profil,
        ]);
    }

    public function update(Request $request)
    {
        $profil = $this->profil($request);
        if (!$profil) return $this->sansProfil();

        $valide = ContenuCv::nettoyer($request->validate(ContenuCv::regles(), ContenuCv::messages()));
        if (in_array($valide['cv_modele'], \App\Services\Plus::MODELES_CV, true) && !\App\Services\Plus::estPlus($request->user()->id)) {
            return response()->json(['message' => 'Ce modèle est compris dans Plus.', 'errors' => ['cv_modele' => ['Ce modèle est compris dans Plus.']]], 422);
        }
        $profil->update($valide);

        return response()->json(['message' => 'CV enregistré.']);
    }

    public function apercu(Request $request)
    {
        $profil = $this->profil($request);
        if (!$profil) return $this->sansProfil();

        $brouillon = ContenuCv::nettoyer($request->validate(ContenuCv::regles(), ContenuCv::messages()));
        $donnees = ContenuCv::pourModele($profil, $request->user(), $brouillon, true);

        return response(view('cv.' . $donnees['cv_modele'], $donnees)->render(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            // L'aperçu n'exécute rien et ne charge rien d'extérieur
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:",
        ]);
    }

    public function pdf(Request $request)
    {
        $profil = $this->profil($request);
        if (!$profil) return $this->sansProfil();
        if (!$profil->nom || !$profil->prenom) return $this->identiteIncomplete();

        return $this->fabriquer($profil, $request)->download($this->nomFichier($profil));
    }

    public function utiliser(Request $request)
    {
        $profil = $this->profil($request);
        if (!$profil) return $this->sansProfil();
        if (!$profil->nom || !$profil->prenom) return $this->identiteIncomplete();

        $chemin = 'cvs-profils/' . Str::uuid() . '.pdf';
        \App\Support\Fichiers::ecrire($chemin, $this->fabriquer($profil, $request)->output(), self::DISQUE_CV);

        $ancien = $profil->cv;
        $profil->update(['cv' => $chemin, 'cv_genere_le' => now()]);
        if ($ancien && $ancien !== $chemin) Storage::disk(self::DISQUE_CV)->delete($ancien);

        return response()->json([
            'message' => 'Ce CV sera proposé à chacune de vos candidatures.',
            'cv_genere_le' => $profil->cv_genere_le,
        ]);
    }

    private function fabriquer(Profile $profil, Request $request)
    {
        $donnees = ContenuCv::pourModele($profil, $request->user());

        return Pdf::loadView('cv.' . $donnees['cv_modele'], $donnees)
            ->setPaper('a4')
            // Aucune ressource extérieure ni PHP dans le modèle
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isFontSubsettingEnabled' => true]);
    }

    private function nomFichier(Profile $profil): string
    {
        return 'cv-' . Str::slug(trim(($profil->prenom ?? '') . ' ' . ($profil->nom ?? ''))) . '.pdf';
    }

    private function profil(Request $request): ?Profile
    {
        return Profile::where('user_id', $request->user()->id)->first();
    }

    private function sansProfil()
    {
        return response()->json(['message' => "Complétez d'abord votre profil."], 404);
    }

    private function identiteIncomplete()
    {
        return response()->json(['message' => 'Renseignez votre nom et votre prénom dans « Mon profil ».'], 422);
    }
}
