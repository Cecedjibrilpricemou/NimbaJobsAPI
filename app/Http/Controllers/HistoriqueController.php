<?php

namespace App\Http\Controllers;

use App\Models\Entreprise;
use App\Models\HistoriqueActivite;
use App\Services\Historique;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Lot 5.1 — page « Historique » de l'espace entreprise (lecture seule).
 * Lot 5.2 — limite selon la formule, export CSV, consultation et contrôle par l'admin.
 */
class HistoriqueController extends Controller
{
    public function index(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        return response()->json([...Historique::liste($entreprise, $this->filtres($request), Historique::limiteJours($entreprise)),
            'export_possible' => Historique::exportPossible($entreprise)]);
    }

    /** Export CSV (Pass) de la liste filtrée, un an au plus */
    public function exporter(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        if (!Historique::exportPossible($entreprise)) {
            return response()->json(['code' => 'pass_requis', 'message' => "L'export de l'historique est inclus dans le Pass Pro et le Pass Entreprise."], 403);
        }
        $filtres = $this->filtres($request);
        $au = Carbon::parse($filtres['au'] ?? now()->toDateString());
        $du = Carbon::parse($filtres['du'] ?? $au->copy()->subYear()->addDay()->toDateString());
        if ($du->diffInDays($au) + 1 > Historique::JOURS_EXPORT_MAX) {
            return response()->json(['message' => 'Un export couvre au plus un an : réduisez la période.', 'errors' => ['du' => ['Un export couvre au plus un an.']]], 422);
        }
        $filtres['du'] = $du->toDateString();
        $filtres['au'] = $au->toDateString();
        $nom = 'historique-' . $du->format('Ymd') . '-' . $au->format('Ymd') . '.csv';
        $requete = Historique::requete($entreprise, $filtres);

        return response()->streamDownload(function () use ($requete) {
            $sortie = fopen('php://output', 'w');
            fwrite($sortie, "\xEF\xBB\xBF"); // BOM : Excel lit les accents
            fputcsv($sortie, ['Date', 'Heure', 'Personne', 'Email', 'Rôle', 'Action', 'Objet', 'Détails'], ';');
            foreach ($requete->lazyByIdDesc(500) as $l) {
                /** @var HistoriqueActivite $l */
                fputcsv($sortie, array_map([self::class, 'cellule'], [
                    $l->cree_le->format('d/m/Y'), $l->cree_le->format('H:i'), $l->auteur_nom ?? '', $l->auteur_email ?? '', $l->auteur_role ?? '',
                    Historique::ACTIONS[$l->action][1] ?? $l->action, $l->objet ?? '', Historique::texteDetails($l->details),
                ]), ';');
            }
            fclose($sortie);
        }, $nom, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /* ----- Admin (fiche entreprise) ----- */

    public function admin(Request $request, string $userId)
    {
        return response()->json(Historique::liste($this->entreprise($userId), $this->filtres($request)));
    }

    public function verifier(string $userId)
    {
        return response()->json(Historique::verifier($this->entreprise($userId)));
    }

    private function entreprise(string $userId): Entreprise
    {
        return Entreprise::where('user_id', $userId)->firstOrFail();
    }

    private function filtres(Request $request): array
    {
        return $request->validate([
            'personne' => ['nullable', 'string', 'max:30'],
            'type' => ['nullable', Rule::in(array_keys(Historique::CATEGORIES))],
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:du'],
            'recherche' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ], ['au.after_or_equal' => 'La date de fin doit être après la date de début.']);
    }

    /** Évite qu'un tableur prenne une cellule pour une formule */
    private static function cellule(string $valeur): string
    {
        return $valeur !== '' && in_array($valeur[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $valeur : $valeur;
    }
}
