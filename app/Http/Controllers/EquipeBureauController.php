<?php

namespace App\Http\Controllers;

use App\Models\Absence;
use App\Models\BureauClient;
use App\Models\BureauDossier;
use App\Models\BureauTache;
use App\Models\Entreprise;
use App\Services\Bureau;
use App\Services\Historique;
use App\Services\Membres;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Lot 9 : absences de l'équipe et tableau du patron (charge de chacun, retards,
 * « score de dépendance » : quand trop de travail repose sur une seule personne).
 */
class EquipeBureauController extends Controller
{
    /** Absences en cours et à venir (et celles finies depuis moins de 30 jours) */
    public function absences()
    {
        $entreprise = Auth::user()->entreprise;
        $noms = $this->noms($entreprise);
        $absences = Absence::where('entreprise_id', $entreprise->id)->whereDate('au', '>=', today()->subDays(30))
            ->orderBy('du')->limit(300)->get();

        return response()->json([
            'absences' => $absences->map(fn ($a) => $this->resume($a, $noms))->values(),
            'motifs' => Absence::MOTIFS,
            'equipe' => Bureau::equipe($entreprise),
            'moi' => Auth::id(),
            // Déclarer pour une autre personne : propriétaire et droit « membres »
            'pour_tous' => $this->pourTous(),
        ]);
    }

    public function declarer(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $donnees = $request->validate([
            'user_id' => ['sometimes', 'integer'],
            'du' => ['required', 'date', 'after_or_equal:' . today()->subDays(7)->toDateString()],
            'au' => ['required', 'date', 'after_or_equal:du', 'before_or_equal:' . today()->addYear()->toDateString()],
            'motif' => ['required', Rule::in(array_keys(Absence::MOTIFS))],
            'note' => ['nullable', 'string', 'max:200'],
            'remplacant_id' => ['nullable', 'integer'],
        ], [
            'du.required' => 'Indiquez le premier jour d\'absence.',
            'du.after_or_equal' => 'Le premier jour ne peut pas être plus ancien qu\'une semaine.',
            'au.required' => 'Indiquez le dernier jour d\'absence.',
            'au.after_or_equal' => 'Le dernier jour doit être après le premier.',
            'au.before_or_equal' => 'Une absence se déclare au plus un an à l\'avance.',
        ]);
        $userId = (int) ($donnees['user_id'] ?? Auth::id());
        if ($userId !== Auth::id() && !$this->pourTous()) {
            return response()->json(['message' => 'Vous ne pouvez déclarer que vos propres absences.'], 403);
        }
        if (!Bureau::estDeLEquipe($entreprise, $userId)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['user_id' => 'Choisissez une personne de votre équipe.']);
        }
        $remplacant = $donnees['remplacant_id'] ?? null;
        if ($remplacant !== null && ($remplacant === $userId || !Bureau::estDeLEquipe($entreprise, $remplacant))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['remplacant_id' => 'Choisissez une autre personne de votre équipe.']);
        }
        $chevauche = Absence::where('entreprise_id', $entreprise->id)->where('user_id', $userId)
            ->whereDate('du', '<=', $donnees['au'])->whereDate('au', '>=', $donnees['du'])->exists();
        if ($chevauche) {
            throw \Illuminate\Validation\ValidationException::withMessages(['du' => 'Une absence est déjà déclarée sur ces dates.']);
        }

        $absence = new Absence(['user_id' => $userId, 'du' => $donnees['du'], 'au' => $donnees['au'], 'motif' => $donnees['motif'],
            'note' => $donnees['note'] ?? null, 'remplacant_id' => $remplacant]);
        $absence->entreprise_id = $entreprise->id;
        $absence->cree_par = Auth::id();
        $absence->save();
        $noms = $this->noms($entreprise);
        Historique::noter($entreprise, 'absence_declaree', $noms[$userId] ?? '', [
            'du' => $absence->du->format('d/m/Y'), 'au' => $absence->au->format('d/m/Y'),
        ] + ($remplacant ? ['remplacant' => $noms[$remplacant] ?? ''] : []));

        return response()->json(['message' => 'Absence enregistrée.', 'absence' => $this->resume($absence, $noms)], 201);
    }

    public function annuler(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $absence = Absence::where('entreprise_id', $entreprise->id)->find($id);
        if (!$absence) return response()->json(['message' => 'Absence introuvable.'], 404);
        if ($absence->user_id !== Auth::id() && !$this->pourTous()) {
            return response()->json(['message' => 'Vous ne pouvez annuler que vos propres absences.'], 403);
        }
        $nom = $this->noms($entreprise)[$absence->user_id] ?? '';
        $details = ['du' => $absence->du->format('d/m/Y'), 'au' => $absence->au->format('d/m/Y')];
        $absence->delete();
        Historique::noter($entreprise, 'absence_annulee', $nom, $details);
        return response()->json(['message' => 'Absence annulée.']);
    }

    /** Tableau du patron : charge de chacun, retards, dépendance */
    public function tableau()
    {
        $entreprise = Auth::user()->entreprise;
        $equipe = Bureau::equipe($entreprise);
        $dossiers = BureauDossier::where('entreprise_id', $entreprise->id)->whereIn('statut', BureauDossier::EN_COURS)
            ->get(['id', 'client_id', 'responsable_id', 'echeance']);
        $taches = BureauTache::where('entreprise_id', $entreprise->id)->whereNull('fait_le')->get(['id', 'assigne_id', 'echeance']);
        $absences = Absence::where('entreprise_id', $entreprise->id)->whereDate('au', '>=', today())
            ->whereDate('du', '<=', today()->addDays(14))->orderBy('du')->get();
        $retard = fn ($x) => $x->echeance !== null && $x->echeance->lt(today());

        // Clients suivis par une seule personne : tous leurs dossiers en cours ont le même responsable
        $parClient = $dossiers->whereNotNull('client_id')->groupBy('client_id');
        $seul = [];
        foreach ($parClient as $liste) {
            $resp = $liste->pluck('responsable_id')->unique();
            if ($resp->count() === 1 && $resp->first() !== null) {
                $seul[$resp->first()] = ($seul[$resp->first()] ?? 0) + 1;
            }
        }

        $total = $dossiers->count() + $taches->count();
        $personnes = [];
        foreach ($equipe as $p) {
            $d = $dossiers->where('responsable_id', $p['id']);
            $t = $taches->where('assigne_id', $p['id']);
            $abs = $absences->firstWhere('user_id', $p['id']);
            $charge = $d->count() + $t->count();
            $personnes[] = [
                'id' => $p['id'], 'nom' => $p['nom'], 'role' => $p['role'],
                'dossiers_en_cours' => $d->count(), 'dossiers_en_retard' => $d->filter($retard)->count(),
                'taches_a_faire' => $t->count(), 'taches_en_retard' => $t->filter($retard)->count(),
                'clients_seul' => $seul[$p['id']] ?? 0,
                'part' => $total > 0 ? (int) round($charge * 100 / $total) : 0,
                'absence' => $abs ? ['du' => $abs->du->toDateString(), 'au' => $abs->au->toDateString(),
                    'remplacant' => $abs->remplacant_id ? (collect($equipe)->firstWhere('id', $abs->remplacant_id)['nom'] ?? null) : null] : null,
            ];
        }
        usort($personnes, fn ($a, $b) => $b['part'] <=> $a['part']);

        return response()->json([
            'totaux' => [
                'dossiers_en_cours' => $dossiers->count(), 'dossiers_en_retard' => $dossiers->filter($retard)->count(),
                'dossiers_sans_responsable' => $dossiers->whereNull('responsable_id')->count(),
                'taches_a_faire' => $taches->count(), 'taches_en_retard' => $taches->filter($retard)->count(),
                'taches_sans_personne' => $taches->whereNull('assigne_id')->count(),
                'clients' => BureauClient::where('entreprise_id', $entreprise->id)->count(),
                'absents_aujourdhui' => $absences->filter(fn ($a) => $a->du->lte(today()))->count(),
            ],
            'personnes' => $personnes,
            'dependance' => self::dependance($personnes, $total, count($equipe)),
        ]);
    }

    /**
     * Score de dépendance (0 à 100) : part du travail en cours portée par la personne la plus chargée.
     * Faible sous 40, moyen jusqu'à 60, fort au-delà. Rien à dire avec moins de 5 éléments ou une seule personne.
     */
    public static function dependance(array $personnes, int $total, int $taille): array
    {
        if ($taille < 2) {
            return ['score' => null, 'niveau' => 'seul', 'personne' => null, 'clients_seul' => 0];
        }
        if ($total < 5) {
            return ['score' => null, 'niveau' => 'peu', 'personne' => null, 'clients_seul' => 0];
        }
        $max = $personnes[0];
        $niveau = $max['part'] > 60 ? 'fort' : ($max['part'] >= 40 ? 'moyen' : 'faible');
        return ['score' => $max['part'], 'niveau' => $niveau, 'personne' => ['id' => $max['id'], 'nom' => $max['nom']],
            'clients_seul' => $max['clients_seul']];
    }

    private function resume(Absence $a, array $noms): array
    {
        return [
            'id' => $a->id,
            'personne' => ['id' => $a->user_id, 'nom' => $noms[$a->user_id] ?? 'Ancien membre'],
            'du' => $a->du->toDateString(),
            'au' => $a->au->toDateString(),
            'motif' => $a->motif,
            'note' => $a->note,
            'remplacant' => $a->remplacant_id ? ['id' => $a->remplacant_id, 'nom' => $noms[$a->remplacant_id] ?? 'Ancien membre'] : null,
            'en_cours' => $a->du->lte(today()) && $a->au->gte(today()),
            'passee' => $a->au->lt(today()),
        ];
    }

    private function pourTous(): bool
    {
        $droits = Membres::droits(Auth::user());
        return $droits['proprietaire'] || in_array('membres', $droits['permissions'], true);
    }

    private function noms(Entreprise $entreprise): array
    {
        return collect(Bureau::equipe($entreprise))->pluck('nom', 'id')->all();
    }
}
