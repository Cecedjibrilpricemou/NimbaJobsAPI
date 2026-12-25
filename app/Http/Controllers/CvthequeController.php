<?php

namespace App\Http\Controllers;

use App\Mail\EmailSimple;
use App\Models\CvthequeContact;
use App\Models\Offre;
use App\Models\Profile;
use App\Services\Cvtheque;
use App\Services\Historique;
use App\Support\ParametresSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * Lot 11.1 : CVthèque.
 *  - Candidat : choisit d'y figurer (désactivé par défaut), voit qui l'a contacté.
 *  - Entreprise avec un pass : cherche des profils et les contacte par email.
 */
class CvthequeController extends Controller
{
    /* ----- Candidat ----- */

    public function moi()
    {
        $profil = Profile::where('user_id', Auth::id())->first();
        if (!$profil) {
            return response()->json(['message' => 'Complétez d\'abord votre profil.', 'profil_requis' => true], 404);
        }
        $contacts = CvthequeContact::with(['entreprise:id,nom_entreprise', 'offre:id,titre'])->where('user_id', Auth::id())
            ->where('created_at', '>=', now()->subDays(90))->latest()->limit(50)->get();

        return response()->json([
            'visible' => (bool) $profil->cvtheque,
            'depuis' => $profil->cvtheque_depuis?->toIso8601String(),
            'apercu' => Cvtheque::carte($this->avecExperiences(Profile::where('id', $profil->id))->first()),
            'contacts' => $contacts->map(fn ($c) => [
                'id' => $c->id,
                'entreprise' => $c->entreprise ? ['id' => $c->entreprise->id, 'nom' => $c->entreprise->nom_entreprise] : null,
                'offre' => $c->offre ? ['id' => $c->offre->id, 'titre' => $c->offre->titre] : null,
                'message' => $c->message,
                'le' => $c->created_at->toIso8601String(),
            ])->values(),
        ]);
    }

    public function reglage(Request $request)
    {
        $visible = $request->validate(['visible' => ['required', 'boolean']])['visible'];
        $profil = Profile::where('user_id', Auth::id())->first();
        if (!$profil) {
            return response()->json(['message' => 'Complétez d\'abord votre profil.', 'profil_requis' => true], 422);
        }
        if ($visible && !$profil->metier && !$profil->domaine && empty($profil->competences)) {
            return response()->json(['message' => 'Indiquez au moins votre métier, votre domaine ou vos compétences dans votre profil.'], 422);
        }
        $profil->forceFill(['cvtheque' => $visible, 'cvtheque_depuis' => $visible ? ($profil->cvtheque ? $profil->cvtheque_depuis : now()) : null])->save();

        return response()->json([
            'message' => $visible ? 'Votre profil est visible des entreprises abonnées.' : 'Votre profil n\'est plus dans la CVthèque.',
            'visible' => $visible,
        ]);
    }

    /* ----- Entreprise ----- */

    public function chercher(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $filtres = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'ville' => ['nullable', 'string', 'max:80'],
            'pays' => ['nullable', 'string', 'max:80'],
            'type_profil' => ['nullable', Rule::in(Profile::TYPES)],
            'verifie' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $base = Profile::query()->where('profiles.cvtheque', true)
            ->whereHas('user', fn ($u) => $u->where('role', 'etudiant')->whereNull('bloque_le'));
        $quota = Cvtheque::quota($entreprise);

        if ($quota === 0) {
            return response()->json(['pass_requis' => true, 'total' => $base->count(), 'profils' => [],
                'message' => 'La CVthèque est comprise dans le Pass Pro et le Pass Entreprise.']);
        }

        $echapper = fn (string $t) => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($t)) . '%';
        $requete = $this->avecExperiences($base)
            ->when($filtres['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('metier', 'ilike', $echapper($t))
                ->orWhere('domaine', 'ilike', $echapper($t))->orWhere('filiere', 'ilike', $echapper($t))
                ->orWhere('presentation_courte', 'ilike', $echapper($t))->orWhereRaw('CAST(competences AS TEXT) ILIKE ?', [$echapper($t)])))
            ->when($filtres['ville'] ?? null, fn ($q, $v) => $q->where('ville', 'ilike', $echapper($v)))
            ->when($filtres['pays'] ?? null, fn ($q, $v) => $q->where('pays', $v))
            ->when($filtres['type_profil'] ?? null, fn ($q, $v) => $q->where('type_profil', $v))
            ->when($filtres['verifie'] ?? false, fn ($q) => $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('experiences_verifiees')
                ->whereColumn('experiences_verifiees.user_id', 'profiles.user_id')->where('masquee', false)))
            ->orderByDesc('experiences_verifiees_count')->orderByDesc('profiles.updated_at');

        $page = $requete->paginate(Cvtheque::PAR_PAGE, ['*'], 'page', $filtres['page'] ?? 1);
        \App\Services\Plus::compterApparitions($page->getCollection()->pluck('user_id')->all());
        $contactes = CvthequeContact::where('entreprise_id', $entreprise->id)->whereIn('user_id', $page->getCollection()->pluck('user_id'))
            ->where('created_at', '>=', now()->subDays(Cvtheque::JOURS_ENTRE_CONTACTS))
            ->selectRaw('user_id, max(created_at) as le')->groupBy('user_id')->pluck('le', 'user_id');

        return response()->json([
            'pass_requis' => false,
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'profils' => $page->getCollection()->map(fn ($p) => Cvtheque::carte($p,
                isset($contactes[$p->user_id]) ? \Illuminate\Support\Carbon::parse($contactes[$p->user_id])->toIso8601String() : null))->values(),
            'quota' => $quota,
            'contacts_utilises' => Cvtheque::contactsUtilises($entreprise),
            'offres' => Offre::where('entreprise_id', $entreprise->id)->where('type', '!=', Offre::TYPE_PETIT_BOULOT)
                ->whereDate('date_fin', '>=', today())->orderByDesc('created_at')->limit(30)->get(['id', 'titre']),
        ]);
    }

    public function contacter(Request $request, int $userId)
    {
        $entreprise = Auth::user()->entreprise;
        $donnees = $request->validate([
            'message' => ['required', 'string', 'min:' . Cvtheque::MESSAGE_MIN, 'max:' . Cvtheque::MESSAGE_MAX],
            'offre_id' => ['nullable', 'integer'],
        ], [
            'message.required' => 'Écrivez un message à la personne.',
            'message.min' => 'Votre message est trop court (' . Cvtheque::MESSAGE_MIN . ' caractères au moins).',
        ]);
        $quota = Cvtheque::quota($entreprise);
        if ($quota === 0) {
            return response()->json(['message' => 'La CVthèque est comprise dans le Pass Pro et le Pass Entreprise.', 'code' => 'pass_requis'], 403);
        }
        $profil = Profile::with('user:id,email,role,bloque_le')->where('user_id', $userId)->where('cvtheque', true)->first();
        if (!$profil || $profil->user?->role !== 'etudiant' || $profil->user->bloque_le !== null) {
            return response()->json(['message' => 'Ce profil n\'est plus dans la CVthèque.'], 404);
        }
        $offre = null;
        if (!empty($donnees['offre_id'])) {
            $offre = Offre::where('entreprise_id', $entreprise->id)->find($donnees['offre_id']);
            if (!$offre) {
                throw \Illuminate\Validation\ValidationException::withMessages(['offre_id' => 'Choisissez une de vos offres.']);
            }
        }

        $resultat = DB::transaction(function () use ($entreprise, $profil, $donnees, $offre, $quota) {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(8011, ?)', [$entreprise->id]);
            }
            if (Cvtheque::contactsUtilises($entreprise) >= $quota) {
                return ['erreur' => "Vous avez utilisé vos {$quota} contacts des 30 derniers jours.", 'code' => 'quota_atteint'];
            }
            $recent = CvthequeContact::where('entreprise_id', $entreprise->id)->where('user_id', $profil->user_id)
                ->where('created_at', '>=', now()->subDays(Cvtheque::JOURS_ENTRE_CONTACTS))->exists();
            if ($recent) {
                return ['erreur' => 'Vous avez déjà contacté cette personne il y a moins de ' . Cvtheque::JOURS_ENTRE_CONTACTS . ' jours.', 'code' => 'deja_contacte'];
            }
            $contact = new CvthequeContact(['user_id' => $profil->user_id, 'offre_id' => $offre?->id, 'message' => trim($donnees['message'])]);
            $contact->entreprise_id = $entreprise->id;
            $contact->cree_par = Auth::id();
            $contact->save();
            return ['contact' => $contact];
        });
        if (isset($resultat['erreur'])) {
            return response()->json(['message' => $resultat['erreur'], 'code' => $resultat['code']], 422);
        }

        $front = rtrim((string) config('app.front_url'), '/');
        $lignes = ["{$entreprise->nom_entreprise} a trouvé votre profil dans la CVthèque et vous écrit :", '« ' . trim($donnees['message']) . ' »'];
        if ($offre) $lignes[] = "Offre concernée : {$offre->titre}";
        $lignes[] = 'Pour répondre, écrivez à : ' . ($entreprise->user?->email ?? '');
        $lignes[] = 'Vous ne voulez plus être contacté ? Retirez votre profil de la CVthèque depuis votre espace.';
        try {
            Mail::to($profil->user->email)->send(new EmailSimple(
                "{$entreprise->nom_entreprise} aimerait vous contacter", 'Bonjour ' . ($profil->prenom ?: ''), 'Une entreprise s\'intéresse à votre profil',
                $lignes, ParametresSite::tous()['nom_plateforme'] ?? config('app.name'), 'Espace candidat',
                $offre ? 'Voir l\'offre' : 'Voir l\'entreprise', $offre ? "{$front}/offres/{$offre->id}" : "{$front}/entreprises/{$entreprise->id}",
            ));
        } catch (\Throwable $e) {
            report($e);
        }
        Historique::noter($entreprise, 'cvtheque_contact', Cvtheque::nomCourt($profil), $offre ? ['offre' => $offre->titre] : []);

        return response()->json(['message' => 'Message envoyé par email.', 'contacts_utilises' => Cvtheque::contactsUtilises($entreprise),
            'deja_contacte_le' => $resultat['contact']->created_at->toIso8601String()], 201);
    }

    /** Nombre d'expériences vérifiées visibles (badge « Vérifié par NimbaJobs ») */
    private function avecExperiences($requete)
    {
        return $requete->select('profiles.*')->selectSub(
            DB::table('experiences_verifiees')->selectRaw('count(*)')->whereColumn('experiences_verifiees.user_id', 'profiles.user_id')->where('masquee', false),
            'experiences_verifiees_count'
        );
    }
}
