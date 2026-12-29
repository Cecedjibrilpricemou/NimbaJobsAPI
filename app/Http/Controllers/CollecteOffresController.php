<?php

namespace App\Http\Controllers;

use App\Models\Offre;
use App\Models\OffreImportee;
use App\Models\SourceOffre;
use App\Services\CollecteIa;
use App\Services\CollecteOffres;
use App\Services\QualiteCollecte;
use App\Support\Pays;
use App\Support\ProfilCandidat;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Admin : sources officielles suivies et annonces collectées « à valider » */
class CollecteOffresController extends Controller
{
    /** Sites de recherche d'emploi : leurs conditions interdisent de reprendre leurs annonces */
    private const SITES_REFUSES = ['linkedin.com', 'indeed.com', 'glassdoor.com', 'monster.com', 'jobberman.com',
        'emploi.gn', 'guinee-emploi.com', 'emploi.ci', 'emploisenegal.com', 'goafricaonline.com', 'opportunitydesk.org',
        'opportunitiesforafricans.com', 'afterschoolafrica.com', 'scholars4dev.com'];

    public function sources()
    {
        $sources = SourceOffre::withCount([
            'importees as a_valider' => fn ($q) => $q->where('statut', OffreImportee::A_VALIDER),
            'importees as publiees' => fn ($q) => $q->where('statut', OffreImportee::PUBLIEE),
        ])->orderBy('nom')->get();
        // I3 : chiffres des 30 derniers jours et alerte qualité
        $stats = QualiteCollecte::statistiques();
        $sources->each(fn ($s) => $s->setAttribute('stats', $stats[$s->id] ?? null));

        return response()->json(['sources' => $sources]);
    }

    public function creerSource(Request $request)
    {
        $source = SourceOffre::create($this->validerSource($request));

        return response()->json(['message' => 'Source ajoutée.', 'source' => $source], 201);
    }

    public function modifierSource(Request $request, int $id)
    {
        $source = SourceOffre::findOrFail($id);
        $source->update($this->validerSource($request, $source));

        return response()->json(['message' => 'Source enregistrée.', 'source' => $source]);
    }

    public function supprimerSource(int $id)
    {
        // Les offres déjà publiées restent en ligne (lien vers la source effacé)
        SourceOffre::findOrFail($id)->delete();

        return response()->json(['message' => 'Source supprimée. Les offres déjà publiées restent en ligne.']);
    }

    public function collecter(int $id)
    {
        $source = SourceOffre::findOrFail($id);
        if (!$source->active) {
            return response()->json(['message' => 'Cette source est en pause.'], 422);
        }
        if ($source->format === 'page') {
            $envoyees = app(CollecteIa::class)->envoyerPages($source->id, forcer: true);
            $source->refresh();
            if (!$envoyees) {
                return response()->json(['message' => $source->derniere_erreur ?: 'Une lecture de cette page est déjà en cours.', 'source' => $source], 422);
            }

            return response()->json(['message' => 'Lecture lancée : les annonces arrivent dans quelques minutes.', 'nouvelles' => 0, 'source' => $source]);
        }
        $nouvelles = CollecteOffres::source($source);
        app(CollecteIa::class)->envoyerTraductions($source->id);
        $source->refresh();

        if ($source->derniere_erreur) {
            return response()->json(['message' => $source->derniere_erreur, 'source' => $source], 422);
        }

        return response()->json([
            'message' => $nouvelles ? "{$nouvelles} nouvelle(s) annonce(s) à valider." : 'Aucune nouvelle annonce.',
            'nouvelles' => $nouvelles,
            'source' => $source,
        ]);
    }

    /** Lecture par l'IA : clé présente, modèle, limites et dépenses du mois */
    public function etatIa(CollecteIa $ia)
    {
        return response()->json($ia->etat());
    }

    public function reglerIa(Request $request, CollecteIa $ia)
    {
        $donnees = $request->validate([
            'modele' => ['required', Rule::in(array_keys(CollecteIa::MODELES))],
            'limite_jour' => 'required|integer|min:0|max:500',
            'budget_mois' => 'required|numeric|min:0|max:1000',
            'resume_email' => 'sometimes|boolean',
        ], [
            'limite_jour.max' => '500 lectures par jour au maximum.',
            'budget_mois.max' => '1000 $ par mois au maximum.',
        ]);
        CollecteIa::enregistrerReglages($donnees);
        if (array_key_exists('resume_email', $donnees)) {
            QualiteCollecte::activerResume((bool) $donnees['resume_email']);
        }

        return response()->json(['message' => 'Réglages enregistrés.', ...$ia->etat()]);
    }

    public function annonces(Request $request)
    {
        $statut = $request->query('statut', OffreImportee::A_VALIDER);
        if (!in_array($statut, [OffreImportee::A_VALIDER, OffreImportee::PUBLIEE, OffreImportee::REJETEE], true)) {
            $statut = OffreImportee::A_VALIDER;
        }

        $annonces = OffreImportee::with('source:id,nom')->where('statut', $statut)
            ->orderByRaw('signaux IS NULL')->latest('id')->paginate(20);

        return response()->json($annonces);
    }

    public function publier(Request $request, int $id)
    {
        $importee = OffreImportee::with('source')->where('statut', OffreImportee::A_VALIDER)->findOrFail($id);

        $type = $request->input('type');
        $champs = $request->validate([
            'titre' => 'required|string|max:255',
            'organisme' => 'required|string|max:150',
            'type' => ['required', Rule::in(Offre::TYPES)],
            'pays' => ['required', Rule::in($type === 'bourse' ? Pays::monde() : ProfilCandidat::PAYS)],
            'location' => 'nullable|string|max:255',
            'domaine' => 'nullable|string|max:100',
            'date_limite' => 'nullable|date|after_or_equal:today',
            'resume' => 'required|string|max:3000',
        ], [
            'pays.in' => 'Choisissez un pays de la liste.',
            'organisme.required' => "Indiquez l'organisme qui recrute.",
            'resume.required' => 'Écrivez un court résumé de l\'annonce.',
            'date_limite.after_or_equal' => 'La date limite est déjà passée.',
        ]);

        if (Offre::whereNull('entreprise_id')->where('titre', $champs['titre'])->where('organisme', trim($champs['organisme']))->exists()) {
            return response()->json(['message' => 'Une offre avec ce titre existe déjà pour cet organisme.'], 409);
        }

        $offre = CollecteOffres::publier($importee, [...$champs, 'organisme' => trim($champs['organisme'])]);

        return response()->json(['message' => 'Offre publiée.', 'offre_id' => $offre->id]);
    }

    /** « Retirer » une annonce publiée (souvent publiée automatiquement) */
    public function retirer(int $id)
    {
        $importee = OffreImportee::with('offre')->where('statut', OffreImportee::PUBLIEE)->findOrFail($id);
        QualiteCollecte::retirer($importee);

        return response()->json(['message' => "Offre retirée du site. L'annonce ne sera pas réimportée."]);
    }

    /** Offres reprises retirées : lien mort ou retrait par l'admin */
    public function retirees()
    {
        $offres = Offre::with('source:id,nom')->whereNotNull('source_offre_id')->whereNotNull('retrait_collecte')
            ->where('moderation', Offre::MODERATION_RETIREE)->latest('moderation_decide_le')->paginate(20);
        $offres->getCollection()->transform(fn (Offre $o) => [
            'id' => $o->id, 'titre' => $o->titre, 'organisme' => $o->organisme, 'type' => $o->type, 'pays' => $o->pays,
            'lien' => $o->lien_candidature, 'raison' => $o->retrait_collecte, 'retiree_le' => $o->moderation_decide_le,
            'source' => $o->source ? ['id' => $o->source->id, 'nom' => $o->source->nom] : null,
        ]);

        return response()->json($offres);
    }

    public function remettre(int $id)
    {
        $offre = Offre::whereNotNull('source_offre_id')->whereNotNull('retrait_collecte')
            ->where('moderation', Offre::MODERATION_RETIREE)->findOrFail($id);
        QualiteCollecte::remettreEnLigne($offre);

        return response()->json(['message' => 'Offre remise en ligne.']);
    }

    public function rejeter(int $id)
    {
        $importee = OffreImportee::where('statut', OffreImportee::A_VALIDER)->findOrFail($id);
        $importee->forceFill(['statut' => OffreImportee::REJETEE, 'decide_le' => now()])->save();

        return response()->json(['message' => 'Annonce rejetée. Elle ne sera pas réimportée.']);
    }

    private function validerSource(Request $request, ?SourceOffre $source = null): array
    {
        $type = $request->input('type_offre');
        $donnees = $request->validate([
            'nom' => 'required|string|max:120',
            'url' => ['required', 'string', 'max:500', 'url:https', Rule::unique('sources_offres', 'url')->ignore($source?->id)],
            'format' => ['sometimes', Rule::in(SourceOffre::FORMATS)],
            'type_offre' => ['required', Rule::in(Offre::TYPES)],
            'pays' => ['nullable', Rule::in($type === 'bourse' ? Pays::monde() : ProfilCandidat::PAYS)],
            'active' => 'sometimes|boolean',
            'traduire' => 'sometimes|boolean',
            'publier_auto' => 'sometimes|boolean',
        ], [
            'url.url' => "L'adresse doit commencer par https://.",
            'url.unique' => 'Cette source existe déjà.',
            'pays.in' => 'Choisissez un pays de la liste.',
        ]);

        $hote = Str::lower((string) parse_url($donnees['url'], PHP_URL_HOST));
        foreach (self::SITES_REFUSES as $refuse) {
            if ($hote === $refuse || Str::endsWith($hote, '.' . $refuse)) {
                abort(response()->json(['message' => "Ce site ne permet pas de reprendre ses annonces. Ajoutez plutôt le site de l'organisme lui-même.",
                    'errors' => ['url' => ['Site non autorisé.']]], 422));
            }
        }
        if ($hote === 'localhost' || filter_var($hote, FILTER_VALIDATE_IP)) {
            abort(response()->json(['message' => "Indiquez l'adresse d'un site public.", 'errors' => ['url' => ['Adresse non autorisée.']]], 422));
        }

        return $donnees;
    }
}
