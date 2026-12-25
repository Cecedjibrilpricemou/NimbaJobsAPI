<?php

namespace App\Services;

use App\Models\Candidature;
use App\Models\Etablissement;
use App\Models\Stage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lot 12 : espace Établissements. Chiffres sur les étudiants rattachés
 * (12 derniers mois), jamais de nom ; résultats masqués sous le seuil,
 * filières de moins de 3 personnes regroupées.
 */
class Etablissements
{
    public const SEUIL = 3;

    public static function nouveauCode(): string
    {
        do {
            $code = collect(range(1, 8))->map(fn () => '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'[random_int(0, 31)])->implode('');
        } while (Etablissement::where('code', $code)->exists());
        return $code;
    }

    public static function nouveauJeton(): string
    {
        return Str::random(40);
    }

    public static function espace(Etablissement $e): array
    {
        $ids = DB::table('profiles')->where('etablissement_id', $e->id)->pluck('user_id');
        $depuis = now()->subYear();
        $resultats = null;
        $filieres = [];

        if ($ids->count() >= self::SEUIL) {
            $cand = fn () => DB::table('candidatures')->whereIn('user_id', $ids)->where('created_at', '>=', $depuis);
            $places = fn () => DB::table('stages')->whereIn('etudiant_id', $ids)->where('statut', '!=', Stage::ANNULE)->where('created_at', '>=', $depuis);
            $resultats = [
                'avec_cv' => DB::table('profiles')->where('etablissement_id', $e->id)->whereNotNull('cv')->count(),
                'dans_cvtheque' => DB::table('profiles')->where('etablissement_id', $e->id)->where('cvtheque', true)->count(),
                'ont_candidate' => $cand()->distinct('user_id')->count('user_id'),
                'candidatures' => $cand()->count(),
                'entretiens' => $cand()->whereNotNull('date_entretien')->count(),
                'personnes_placees' => $places()->distinct('etudiant_id')->count('etudiant_id'),
                'par_nature' => $places()->selectRaw('nature as cle, count(*) as total')->groupBy('nature')->pluck('total', 'cle'),
                'experiences_verifiees' => DB::table('experiences_verifiees')->whereIn('user_id', $ids)->count(),
                'petits_boulots_termines' => $cand()->where('status', Candidature::STATUS_TERMINEE)->count(),
            ];
            $totaux = DB::table('profiles')->where('etablissement_id', $e->id)
                ->selectRaw("coalesce(nullif(trim(coalesce(filiere, domaine)), ''), 'Non précisée') as cle, count(*) as total")
                ->groupBy('cle')->orderByDesc('total')->pluck('total', 'cle');
            $filieres = self::regrouper($totaux, 'Autres filières');
        }

        return [
            'nom' => $e->nom,
            'type' => $e->type,
            'ville' => $e->ville,
            'code' => $e->code,
            'actif' => $e->actif,
            'etudiants' => $ids->count(),
            'seuil' => self::SEUIL,
            'resultats' => $resultats,
            'filieres' => $filieres,
            'genere_le' => now()->toIso8601String(),
        ];
    }

    private static function regrouper($totaux, string $autres): array
    {
        $lignes = [];
        $reste = 0;
        foreach ($totaux as $cle => $total) {
            if ($total >= self::SEUIL) {
                $lignes[] = ['libelle' => (string) $cle, 'total' => (int) $total];
            } else {
                $reste += (int) $total;
            }
        }
        if ($reste > 0) {
            $lignes[] = ['libelle' => $autres, 'total' => $reste];
        }
        return $lignes;
    }
}
