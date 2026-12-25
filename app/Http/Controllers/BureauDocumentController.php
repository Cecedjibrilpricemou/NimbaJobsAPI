<?php

namespace App\Http\Controllers;

use App\Models\BureauDocument;
use App\Models\BureauDossier;
use App\Models\BureauLienDepot;
use App\Models\Entreprise;
use App\Services\Bureau;
use App\Services\BureauDocuments;
use App\Services\Historique;
use App\Services\Membres;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lot 8.2 « NimbaJobs Bureau » : documents privés d'un dossier, versions, corbeille
 * et lien de dépôt pour le client. Aucun fichier n'a d'adresse publique.
 */
class BureauDocumentController extends Controller
{
    /** Documents d'un dossier (hors corbeille), espace utilisé et lien client en cours */
    public function index(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $dossier = $this->dossier($entreprise, $id);
        if (!$dossier) return $this->introuvable('Dossier introuvable.');

        $documents = BureauDocument::with('versions')->where('dossier_id', $dossier->id)->whereNull('corbeille_le')
            ->orderByDesc('updated_at')->get();
        $lien = BureauLienDepot::where('dossier_id', $dossier->id)->whereNull('desactive_le')->where('expire_le', '>', now())
            ->latest('id')->first();
        $noms = $this->noms($entreprise);

        return response()->json([
            'documents' => $documents->map(fn ($d) => BureauDocuments::resume($d, $noms))->values(),
            'stockage' => Bureau::stockage($entreprise),
            'lien_depot' => $lien ? ['expire_le' => $lien->expire_le->toIso8601String(), 'depots' => $lien->depots,
                'max' => BureauLienDepot::MAX_DEPOTS] : null,
            'proprietaire' => Membres::droits(Auth::user())['proprietaire'],
        ]);
    }

    public function store(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $dossier = $this->dossier($entreprise, $id);
        if (!$dossier) return $this->introuvable('Dossier introuvable.');
        if ($dossier->statut === BureauDossier::ARCHIVE) {
            return response()->json(['message' => 'Ce dossier est archivé : rouvrez-le pour ajouter des documents.'], 422);
        }
        $request->validate(BureauDocuments::regles(), BureauDocuments::messages());
        $fichier = $request->file('fichier');
        if ($refus = Bureau::refusStockage($entreprise, (int) $fichier->getSize())) {
            return response()->json(['message' => $refus, 'stockage_plein' => true] + Bureau::stockage($entreprise), 422);
        }

        [$document, $version] = BureauDocuments::ajouter($entreprise, $dossier, $fichier, Auth::user());
        Historique::noter($entreprise, 'bureau_document_ajoute', $document->nom,
            ['dossier' => $dossier->libelle(), 'version' => $version->numero]);

        return response()->json([
            'message' => $version->numero > 1 ? "Nouvelle version enregistrée (version {$version->numero})." : 'Document ajouté.',
            'document' => BureauDocuments::resume($document->load('versions'), $this->noms($entreprise)),
            'stockage' => Bureau::stockage($entreprise),
        ], 201);
    }

    /** Téléchargement d'une version (la dernière par défaut) */
    public function telecharger(Request $request, int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $document = BureauDocument::where('entreprise_id', $entreprise->id)->find($id);
        if (!$document) return $this->introuvable();
        $numero = $request->integer('version');
        $version = $numero > 0 ? $document->versions()->where('numero', $numero)->first() : $document->versions()->first();
        if (!$version || !Storage::disk(BureauDocuments::DISQUE)->exists($version->chemin)) {
            return $this->introuvable('Fichier introuvable.');
        }
        return Storage::disk(BureauDocuments::DISQUE)->download($version->chemin, $document->nom, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function mettreALaCorbeille(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $document = BureauDocument::with('dossier')->where('entreprise_id', $entreprise->id)->whereNull('corbeille_le')->find($id);
        if (!$document) return $this->introuvable();
        $document->update(['corbeille_le' => now(), 'corbeille_par' => Auth::id()]);
        Historique::noter($entreprise, 'bureau_document_corbeille', $document->nom, ['dossier' => $document->dossier->libelle()]);
        return response()->json(['message' => 'Document mis à la corbeille.']);
    }

    public function restaurer(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $document = BureauDocument::with('dossier')->where('entreprise_id', $entreprise->id)->whereNotNull('corbeille_le')->find($id);
        if (!$document) return $this->introuvable();
        $document->update(['corbeille_le' => null, 'corbeille_par' => null]);
        Historique::noter($entreprise, 'bureau_document_restaure', $document->nom, ['dossier' => $document->dossier->libelle()]);
        return response()->json(['message' => 'Document remis dans son dossier.']);
    }

    /** Suppression définitive : propriétaire seulement, depuis la corbeille */
    public function destroy(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        if (!Membres::droits(Auth::user())['proprietaire']) {
            return response()->json(['message' => 'Seul le propriétaire du compte peut supprimer un document pour de bon.'], 403);
        }
        $document = BureauDocument::with('dossier')->where('entreprise_id', $entreprise->id)->whereNotNull('corbeille_le')->find($id);
        if (!$document) return $this->introuvable();
        $nom = $document->nom;
        $dossier = $document->dossier->libelle();
        BureauDocuments::supprimer($document);
        Historique::noter($entreprise, 'bureau_document_supprime', $nom, ['dossier' => $dossier]);
        return response()->json(['message' => 'Document supprimé pour de bon.', 'stockage' => Bureau::stockage($entreprise)]);
    }

    /** Corbeille de l'entreprise (tous les dossiers) */
    public function corbeille()
    {
        $entreprise = Auth::user()->entreprise;
        $noms = $this->noms($entreprise);
        $documents = BureauDocument::with(['versions', 'dossier:id,numero,titre'])->where('entreprise_id', $entreprise->id)
            ->whereNotNull('corbeille_le')->orderByDesc('corbeille_le')->limit(500)->get();

        return response()->json([
            'documents' => $documents->map(fn ($d) => BureauDocuments::resume($d, $noms) + [
                'dossier' => ['id' => $d->dossier->id, 'libelle' => $d->dossier->libelle()],
                'mis_par' => $d->corbeille_par ? ($noms[$d->corbeille_par] ?? 'Ancien membre') : null,
                'taille_totale' => (int) $d->versions->sum('taille'),
            ])->values(),
            'stockage' => Bureau::stockage($entreprise),
            'proprietaire' => Membres::droits(Auth::user())['proprietaire'],
        ]);
    }

    /** Nouveau lien de dépôt pour le client (l'ancien est désactivé). Le lien n'est montré qu'une fois. */
    public function creerLien(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $dossier = $this->dossier($entreprise, $id);
        if (!$dossier) return $this->introuvable('Dossier introuvable.');
        if ($dossier->statut === BureauDossier::ARCHIVE) {
            return response()->json(['message' => 'Ce dossier est archivé : rouvrez-le pour demander des documents.'], 422);
        }
        BureauLienDepot::where('dossier_id', $dossier->id)->whereNull('desactive_le')->update(['desactive_le' => now()]);
        $jeton = Str::random(48);
        $lien = BureauLienDepot::create([
            'entreprise_id' => $entreprise->id, 'dossier_id' => $dossier->id, 'jeton_hash' => hash('sha256', $jeton),
            'expire_le' => now()->addDays(BureauLienDepot::JOURS), 'cree_par' => Auth::id(),
        ]);
        Historique::noter($entreprise, 'bureau_lien_depot_cree', $dossier->libelle(), ['expire_le' => $lien->expire_le->format('d/m/Y')]);

        return response()->json([
            'message' => 'Lien créé. Envoyez-le à votre client : il est valable 7 jours.',
            'url' => rtrim((string) config('app.front_url'), '/') . '/depot/' . $jeton,
            'lien_depot' => ['expire_le' => $lien->expire_le->toIso8601String(), 'depots' => 0, 'max' => BureauLienDepot::MAX_DEPOTS],
        ], 201);
    }

    public function desactiverLien(int $id)
    {
        $entreprise = Auth::user()->entreprise;
        $dossier = $this->dossier($entreprise, $id);
        if (!$dossier) return $this->introuvable('Dossier introuvable.');
        $nb = BureauLienDepot::where('dossier_id', $dossier->id)->whereNull('desactive_le')->update(['desactive_le' => now()]);
        if ($nb) {
            Historique::noter($entreprise, 'bureau_lien_depot_desactive', $dossier->libelle());
        }
        return response()->json(['message' => 'Lien désactivé : le client ne peut plus déposer de documents.']);
    }

    private function dossier(Entreprise $entreprise, int $id): ?BureauDossier
    {
        return BureauDossier::where('entreprise_id', $entreprise->id)->find($id);
    }

    /** Noms de l'équipe par identifiant */
    private function noms(Entreprise $entreprise): array
    {
        return collect(Bureau::equipe($entreprise))->pluck('nom', 'id')->all();
    }

    private function introuvable(string $message = 'Document introuvable.')
    {
        return response()->json(['message' => $message], 404);
    }
}
