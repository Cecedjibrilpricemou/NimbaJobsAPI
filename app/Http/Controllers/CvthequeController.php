<?php

namespace App\Http\Controllers;

use App\Mail\EmailSimple;
use App\Models\CvthequeContact;
use App\Models\CvthequeTelechargement;
use App\Models\Offre;
use App\Models\Profile;
use App\Services\Cvtheque;
use App\Services\Historique;
use App\Support\ParametresSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Lot 11.1 : CVthèque.
 *  - Candidat : choisit d'y figurer (désactivé par défaut), voit qui l'a contacté.
 *  - Entreprise avec un pass : cherche des profils et les contacte par email.
 *  - Téléchargement des CV : seulement si le candidat l'autorise ; un par un, ou en ZIP
 *    pour les résultats d'une recherche par mot-clé (jamais toute la base).
 */
class CvthequeController extends Controller
{
    private const DISQUE_CV = 'local';

    /* ----- Candidat ----- */

    public function moi()
    {
        $profil = Profile::where('user_id', Auth::id())->first();
        if (!$profil) {
            return response()->json(['message' => 'Complétez d\'abord votre profil.', 'profil_requis' => true], 404);
        }
        $contacts = CvthequeContact::with(['entreprise:id,nom_entreprise', 'offre:id,titre'])->where('user_id', Auth::id())
            ->where('created_at', '>=', now()->subDays(90))->latest()->limit(50)->get();

        $telechargements = CvthequeTelechargement::with('entreprise:id,nom_entreprise')->where('user_id', Auth::id())
            ->where('created_at', '>=', now()->subDays(90))->latest()->limit(50)->get();

        return response()->json([
            'visible' => (bool) $profil->cvtheque,
            'depuis' => $profil->cvtheque_depuis?->toIso8601String(),
            'cv_telechargeable' => (bool) $profil->cvtheque_cv,
            'a_un_cv' => $profil->a_un_cv,
            'telechargements' => $telechargements->map(fn ($t) => [
                'id' => $t->id,
                'entreprise' => $t->entreprise ? ['id' => $t->entreprise->id, 'nom' => $t->entreprise->nom_entreprise] : null,
                'le' => $t->created_at->toIso8601String(),
            ])->values(),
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
        $donnees = $request->validate([
            'visible' => ['required_without:cv', 'boolean'],
            'cv' => ['required_without:visible', 'boolean'],
        ]);
        $profil = Profile::where('user_id', Auth::id())->first();
        if (!$profil) {
            return response()->json(['message' => 'Complétez d\'abord votre profil.', 'profil_requis' => true], 422);
        }

        if (array_key_exists('cv', $donnees)) {
            $cv = (bool) $donnees['cv'];
            if ($cv && !$profil->a_un_cv) {
                return response()->json(['message' => 'Enregistrez d\'abord votre CV (PDF) dans votre profil.', 'cv_requis' => true], 422);
            }
            $profil->forceFill(['cvtheque_cv' => $cv])->save();
            if (!array_key_exists('visible', $donnees)) {
                return response()->json([
                    'message' => $cv ? 'Les entreprises abonnées peuvent télécharger votre CV.' : 'Votre CV n\'est plus téléchargeable.',
                    'visible' => (bool) $profil->cvtheque,
                    'cv_telechargeable' => $cv,
                ]);
            }
        }

        $visible = (bool) $donnees['visible'];
        if ($visible && !$profil->metier && !$profil->domaine && empty($profil->competences)) {
            return response()->json(['message' => 'Indiquez au moins votre métier, votre domaine ou vos compétences dans votre profil.'], 422);
        }
        $profil->forceFill(['cvtheque' => $visible, 'cvtheque_depuis' => $visible ? ($profil->cvtheque ? $profil->cvtheque_depuis : now()) : null])->save();

        return response()->json([
            'message' => $visible ? 'Votre profil est visible des entreprises abonnées.' : 'Votre profil n\'est plus dans la CVthèque.',
            'visible' => $visible,
            'cv_telechargeable' => (bool) $profil->cvtheque_cv,
        ]);
    }

    /* ----- Entreprise ----- */

    public function chercher(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $filtres = $request->validate([...$this->reglesFiltres(), 'page' => ['nullable', 'integer', 'min:1', 'max:500']]);
        $base = $this->base();
        $quota = Cvtheque::quota($entreprise);

        if ($quota === 0) {
            return response()->json(['pass_requis' => true, 'total' => $base->count(), 'profils' => [],
                'message' => 'La CVthèque est comprise dans le Pass Pro et le Pass Entreprise.']);
        }

        $requete = $this->ordonner($this->filtrer($this->avecExperiences($base), $filtres));
        $avecMotCle = trim((string) ($filtres['q'] ?? '')) !== '';
        $cvDisponibles = $avecMotCle ? $this->avecCvTelechargeable($this->filtrer($this->base(), $filtres))->count() : null;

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
            'cv_disponibles' => $cvDisponibles,
            'telechargements_jour' => Cvtheque::telechargementsDuJour($entreprise),
            'plafond_jour' => Cvtheque::TELECHARGEMENTS_PAR_JOUR,
            'cv_par_zip' => Cvtheque::CV_PAR_ZIP,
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

    /** Télécharger le CV d'une personne (si elle l'a autorisé) */
    public function telechargerCv(int $userId)
    {
        $entreprise = Auth::user()->entreprise;
        if (Cvtheque::quota($entreprise) === 0) {
            return response()->json(['message' => 'La CVthèque est comprise dans le Pass Pro et le Pass Entreprise.', 'code' => 'pass_requis'], 403);
        }
        $profil = $this->avecCvTelechargeable($this->base())->where('profiles.user_id', $userId)->first();
        if (!$profil || !Storage::disk(self::DISQUE_CV)->exists($profil->cv)) {
            return response()->json(['message' => 'Ce CV n\'est pas téléchargeable.'], 404);
        }
        $noter = $this->noterTelechargements($entreprise, collect([$profil]), null);
        if (isset($noter['erreur'])) {
            return response()->json(['message' => $noter['erreur'], 'code' => 'plafond_atteint'], 422);
        }

        return Storage::disk(self::DISQUE_CV)->download($profil->cv, Cvtheque::nomFichier($profil) . '.pdf', ['Cache-Control' => 'no-store']);
    }

    /**
     * Télécharger en ZIP les CV d'une recherche par mot-clé (métier, compétence…),
     * avec les mêmes filtres que la recherche, moins les fiches décochées.
     */
    public function telechargerZip(Request $request)
    {
        $entreprise = Auth::user()->entreprise;
        $filtres = $request->validate([
            ...$this->reglesFiltres(),
            'q' => ['required', 'string', 'min:2', 'max:80'],
            'exclus' => ['nullable', 'array', 'max:500'],
            'exclus.*' => ['integer'],
        ], [
            'q.required' => 'Cherchez d\'abord un métier ou une compétence.',
            'q.min' => 'Cherchez d\'abord un métier ou une compétence.',
        ]);
        if (Cvtheque::quota($entreprise) === 0) {
            return response()->json(['message' => 'La CVthèque est comprise dans le Pass Pro et le Pass Entreprise.', 'code' => 'pass_requis'], 403);
        }

        $profils = $this->ordonner($this->avecCvTelechargeable($this->filtrer($this->avecExperiences($this->base()), $filtres)))
            ->when($filtres['exclus'] ?? [], fn ($q, $ids) => $q->whereNotIn('profiles.user_id', $ids))
            ->limit(Cvtheque::CV_PAR_ZIP)->get()
            ->filter(fn ($p) => Storage::disk(self::DISQUE_CV)->exists($p->cv))->values();
        if ($profils->isEmpty()) {
            return response()->json(['message' => 'Aucun CV téléchargeable pour cette recherche.'], 404);
        }

        $noter = $this->noterTelechargements($entreprise, $profils, trim($filtres['q']));
        if (isset($noter['erreur'])) {
            return response()->json(['message' => $noter['erreur'], 'code' => 'plafond_atteint'], 422);
        }

        $zip = new \ZipArchive();
        $chemin = tempnam(sys_get_temp_dir(), 'cvtheque');
        if ($chemin === false || $zip->open($chemin, \ZipArchive::OVERWRITE) !== true) {
            return response()->json(['message' => 'Le fichier ZIP n\'a pas pu être préparé. Réessayez.'], 500);
        }
        $noms = [];
        foreach ($noter['profils'] as $p) {
            $nom = Cvtheque::nomFichier($p);
            $n = ($noms[$nom] ?? 0) + 1;
            $noms[$nom] = $n;
            $zip->addFromString(($n > 1 ? "{$nom} ({$n})" : $nom) . '.pdf', (string) Storage::disk(self::DISQUE_CV)->get($p->cv));
        }
        $zip->close();

        $fichier = 'CV - ' . Cvtheque::nettoyerNom($filtres['q'], 'recherche') . '.zip';

        return response()->download($chemin, $fichier, ['Content-Type' => 'application/zip', 'Cache-Control' => 'no-store',
            'X-Nombre-Cv' => (string) count($noter['profils'])])->deleteFileAfterSend();
    }

    private function reglesFiltres(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:80'],
            'ville' => ['nullable', 'string', 'max:80'],
            'pays' => ['nullable', 'string', 'max:80'],
            'type_profil' => ['nullable', Rule::in(Profile::TYPES)],
            'verifie' => ['nullable', 'boolean'],
            'cv' => ['nullable', 'boolean'],
        ];
    }

    /** Profils présents dans la CVthèque (candidats non bloqués) */
    private function base()
    {
        return Profile::query()->where('profiles.cvtheque', true)
            ->whereHas('user', fn ($u) => $u->where('role', 'etudiant')->whereNull('bloque_le'));
    }

    private function avecCvTelechargeable($requete)
    {
        return $requete->where('profiles.cvtheque_cv', true)->whereNotNull('profiles.cv')->where('profiles.cv', '!=', '');
    }

    /** Filtres de recherche (sans tri : la même requête sert au comptage) */
    private function filtrer($requete, array $filtres)
    {
        $echapper = fn (string $t) => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($t)) . '%';
        return $requete
            ->when($filtres['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('metier', 'ilike', $echapper($t))
                ->orWhere('domaine', 'ilike', $echapper($t))->orWhere('filiere', 'ilike', $echapper($t))
                ->orWhere('presentation_courte', 'ilike', $echapper($t))->orWhereRaw('CAST(competences AS TEXT) ILIKE ?', [$echapper($t)])))
            ->when($filtres['ville'] ?? null, fn ($q, $v) => $q->where('ville', 'ilike', $echapper($v)))
            ->when($filtres['pays'] ?? null, fn ($q, $v) => $q->where('pays', $v))
            ->when($filtres['type_profil'] ?? null, fn ($q, $v) => $q->where('type_profil', $v))
            ->when($filtres['verifie'] ?? false, fn ($q) => $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('experiences_verifiees')
                ->whereColumn('experiences_verifiees.user_id', 'profiles.user_id')->where('masquee', false)))
            ->when($filtres['cv'] ?? false, fn ($q) => $this->avecCvTelechargeable($q));
    }

    /** Ordre d'affichage : expériences vérifiées d'abord, puis profils mis à jour récemment */
    private function ordonner($requete)
    {
        return $requete->orderByDesc('experiences_verifiees_count')->orderByDesc('profiles.updated_at');
    }

    /**
     * Note les téléchargements sous le plafond du jour (verrou par entreprise).
     * Renvoie ['profils' => ...] (ceux qui tiennent dans le plafond) ou ['erreur' => ...].
     */
    private function noterTelechargements($entreprise, $profils, ?string $recherche): array
    {
        $resultat = DB::transaction(function () use ($entreprise, $profils, $recherche) {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(8012, ?)', [$entreprise->id]);
            }
            $restant = Cvtheque::TELECHARGEMENTS_PAR_JOUR - Cvtheque::telechargementsDuJour($entreprise);
            if ($restant <= 0) {
                return ['erreur' => 'Vous avez atteint la limite de ' . Cvtheque::TELECHARGEMENTS_PAR_JOUR . ' CV téléchargés aujourd\'hui. Réessayez demain.'];
            }
            $retenus = $profils->take($restant)->values();
            foreach ($retenus as $p) {
                $ligne = new CvthequeTelechargement(['user_id' => $p->user_id, 'recherche' => $recherche ? mb_substr($recherche, 0, 80) : null]);
                $ligne->entreprise_id = $entreprise->id;
                $ligne->cree_par = Auth::id();
                $ligne->save();
            }
            return ['profils' => $retenus];
        });
        if (isset($resultat['profils'])) {
            $n = $resultat['profils']->count();
            Historique::noter($entreprise, 'cvtheque_telechargement', $n === 1 ? Cvtheque::nomCourt($resultat['profils'][0]) : "{$n} CV",
                $recherche ? ['recherche' => $recherche] : []);
        }
        return $resultat;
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
