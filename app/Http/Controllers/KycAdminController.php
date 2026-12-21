<?php

namespace App\Http\Controllers;

use App\Models\Entreprise;
use App\Services\LienDossier;
use App\Services\NotificationEntreprise;
use App\Support\Kyc;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Back-office : examen du dossier KYC d'une entreprise.
 * Les routes reçoivent l'id du COMPTE (users.id), comme validerentreprise.
 */
class KycAdminController extends Controller
{
    private function entreprise($userId): Entreprise
    {
        return Entreprise::where('user_id', $userId)->firstOrFail();
    }

    public function show($userId)
    {
        return response()->json(DossierEntrepriseController::presenter($this->entreprise($userId), pourAdmin: true));
    }

    public function telecharger($userId, string $type)
    {
        return DossierEntrepriseController::reponseFichier($this->entreprise($userId), $type);
    }

    /** Pièce conforme ou non conforme, avec un commentaire (montré à l'entreprise). */
    public function verifierDocument(Request $request, $userId, string $type)
    {
        $e = $this->entreprise($userId);
        $donnees = $request->validate([
            'statut' => 'required|in:conforme,non_conforme',
            'commentaire' => 'required_if:statut,non_conforme|nullable|string|max:500',
        ], ['commentaire.required_if' => 'Expliquez ce qui ne va pas : l\'entreprise verra ce commentaire.']);

        $document = $e->documents()->where('type', $type)->firstOrFail();
        $document->update([
            'statut' => $donnees['statut'],
            'commentaire' => $donnees['commentaire'] ?? null,
            'verifie_par' => Auth::id(),
            'verifie_le' => now(),
        ]);
        $e->tracer($donnees['statut'] === 'conforme' ? 'document_conforme' : 'document_non_conforme',
            Kyc::TYPES_DOCUMENTS[$type] . (!empty($donnees['commentaire']) ? ' — ' . $donnees['commentaire'] : ''));

        return response()->json(['message' => 'Pièce vérifiée.', 'document' => $document->fresh()]);
    }

    /** Demande de compléments : l'entreprise reçoit la liste précise des corrections. */
    public function demanderComplements(Request $request, $userId)
    {
        $e = $this->entreprise($userId);
        $donnees = $request->validate(['message' => 'nullable|string|max:1000']);

        if ($e->statut !== 'en_cours') {
            return response()->json(['message' => 'Seul un dossier en cours d\'examen peut faire l\'objet d\'une demande de compléments.'], 409);
        }

        $aCorriger = $this->piecesACorriger($e);
        if (!$aCorriger && empty($donnees['message'])) {
            return response()->json(['message' => 'Indiquez ce qui manque : marquez une pièce « non conforme » ou écrivez un message.'], 422);
        }

        $e->update(['statut' => 'a_completer', 'motif_decision' => $donnees['message'] ?? null,
                    'decide_par' => Auth::id(), 'decide_le' => now()]);
        $e->tracer('complements_demandes', $donnees['message'] ?? null);
        // L'entreprise ne peut pas se connecter : elle reçoit un lien personnel (7 jours) vers son dossier
        $envoye = NotificationEntreprise::envoyer($e, 'a_completer', $donnees['message'] ?? null, $aCorriger, LienDossier::creer($e));

        return response()->json([
            'message' => $envoye ? "Compléments demandés : l'entreprise a reçu la liste et un lien pour compléter son dossier (valable 7 jours)." : "Compléments demandés, mais l'email n'a pas pu être envoyé.",
            'email_envoye' => $envoye,
        ]);
    }

    /** Pièces obligatoires manquantes ou non conformes, avec le commentaire de l'admin. */
    public static function piecesACorriger(Entreprise $e): array
    {
        $documents = $e->documents()->get()->keyBy('type');
        $liste = [];
        foreach (Kyc::piecesObligatoires($e) as $type) {
            if (!$documents->has($type)) {
                $liste[] = Kyc::TYPES_DOCUMENTS[$type] . ' : pièce manquante';
            }
        }
        foreach ($documents as $type => $doc) {
            if ($doc->statut === 'non_conforme') {
                $liste[] = Kyc::TYPES_DOCUMENTS[$type] . ($doc->commentaire ? ' : ' . $doc->commentaire : ' : non conforme');
            }
        }
        return $liste;
    }

    /** Toutes les pièces obligatoires sont présentes ET conformes (condition de validation). */
    public static function piecesValidees(Entreprise $e): bool
    {
        $documents = $e->documents()->get()->keyBy('type');
        foreach (Kyc::piecesObligatoires($e) as $type) {
            if ($documents->get($type)?->statut !== 'conforme') {
                return false;
            }
        }
        return true;
    }
}
