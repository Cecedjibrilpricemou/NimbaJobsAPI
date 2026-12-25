<?php

namespace App\Http\Controllers;

use App\Mail\EmailSimple;
use App\Models\BureauDossier;
use App\Models\BureauLienDepot;
use App\Models\User;
use App\Services\Bureau;
use App\Services\BureauDocuments;
use App\Services\Historique;
use App\Support\ParametresSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * Lot 8.2 « NimbaJobs Bureau » : le client dépose des documents avec le lien reçu (sans compte).
 * Il ne voit jamais les documents du dossier, seulement ce qu'il vient d'envoyer.
 */
class DepotClientController extends Controller
{
    public function show(string $jeton)
    {
        $lien = $this->lien($jeton);
        if (!$lien) return $this->invalide();
        $client = $lien->dossier->client;

        return response()->json([
            'entreprise' => $lien->entreprise->nom_entreprise,
            'client' => $client?->nom,
            'expire_le' => $lien->expire_le->toIso8601String(),
            'restants' => max(0, BureauLienDepot::MAX_DEPOTS - $lien->depots),
            'formats' => 'PDF, JPG, PNG, Word, Excel',
            'taille_max_mo' => intdiv(BureauDocuments::TAILLE_MAX_KO, 1024),
        ]);
    }

    public function deposer(Request $request, string $jeton)
    {
        $lien = $this->lien($jeton);
        if (!$lien) return $this->invalide();
        if ($lien->depots >= BureauLienDepot::MAX_DEPOTS) {
            return response()->json(['message' => 'Vous avez déjà envoyé le nombre maximal de fichiers avec ce lien. Demandez un nouveau lien.'], 422);
        }
        $request->validate(BureauDocuments::regles(), BureauDocuments::messages());
        $fichier = $request->file('fichier');
        $entreprise = $lien->entreprise;
        if (Bureau::refusStockage($entreprise, (int) $fichier->getSize())) {
            return response()->json(['message' => 'L\'espace de stockage de cette entreprise est plein. Prévenez-la pour qu\'elle libère de la place.'], 422);
        }

        [$document] = BureauDocuments::ajouter($entreprise, $lien->dossier, $fichier, null, true);
        $lien->increment('depots');
        Historique::noter($entreprise, 'bureau_document_depose_client', $document->nom,
            ['dossier' => $lien->dossier->libelle()], null, true);
        $this->prevenir($lien, $document->nom);

        return response()->json([
            'message' => 'Fichier envoyé.',
            'fichier' => ['nom' => $document->nom, 'taille' => (int) $fichier->getSize()],
            'restants' => max(0, BureauLienDepot::MAX_DEPOTS - $lien->depots),
        ], 201);
    }

    private function lien(string $jeton): ?BureauLienDepot
    {
        $lien = BureauLienDepot::with(['dossier.client', 'entreprise'])->where('jeton_hash', hash('sha256', $jeton))->first();
        if (!$lien || !$lien->actif() || !$lien->dossier || !$lien->entreprise) return null;
        if ($lien->dossier->statut === BureauDossier::ARCHIVE || $lien->entreprise->statut !== 'valider') return null;
        return $lien;
    }

    /** Un email au responsable du dossier (sinon au propriétaire), au plus un par heure et par lien */
    private function prevenir(BureauLienDepot $lien, string $nom): void
    {
        if (!Cache::add("bureau-depot-email:{$lien->id}", 1, now()->addHour())) return;
        $dossier = $lien->dossier;
        $email = ($dossier->responsable_id ? User::find($dossier->responsable_id)?->email : null) ?? $lien->entreprise->user?->email;
        if (!$email) return;
        $qui = $dossier->client?->nom ?? 'Votre client';
        try {
            Mail::to($email)->send(new EmailSimple(
                "Nouveau document dans le dossier #{$dossier->numero}",
                'Bonjour', 'Un client a déposé un document',
                ["{$qui} a déposé « {$nom} » dans le dossier {$dossier->libelle()}.",
                 'Les fichiers envoyés dans l\'heure qui suit sont aussi dans le dossier.'],
                ParametresSite::tous()['nom_plateforme'] ?? config('app.name'), 'Espace professionnel',
                'Voir le dossier', rtrim((string) config('app.front_url'), '/') . "/entreprisedashboard/bureau/dossiers/{$dossier->id}",
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function invalide()
    {
        return response()->json(['message' => 'Ce lien n\'est plus valable. Demandez un nouveau lien à l\'entreprise.'], 404);
    }
}
