<?php

namespace App\Http\Controllers;

use App\Models\Entreprise;
use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Support\ProfilCandidat;

class ProfileController extends Controller
{
    private const DISQUE_CV = 'local';

    /**
     * Règles du profil : identité et coordonnées (communes à tous), puis
     * informations propres au type (voir App\Support\ProfilCandidat).
     * $creation : profil complété pour la première fois -> tout est exigé.
     */
    private function reglesProfil(bool $creation, string $type, bool $typeChange = false): array
    {
        $req = $creation ? 'required' : 'sometimes';

        return [
            'type_profil'   => ['sometimes', Rule::in(Profile::TYPES)],
            ...ProfilCandidat::reglesIdentite($creation),
            'ville'         => 'sometimes|nullable|string|max:100',
            'competences'   => 'sometimes|nullable|array|max:20',
            'competences.*' => 'nullable|string|max:40', // les cases vides sont ignorées au nettoyage
            'disponibilite' => 'sometimes|nullable|string|max:100',
            'presentation'  => 'sometimes|nullable|string|max:1500',
            // Lot 7.1 : profil court « métier » (sans CV)
            'metier'              => 'sometimes|nullable|string|max:80',
            'annees_experience'   => 'sometimes|nullable|integer|between:0,60',
            'quartier'            => 'sometimes|nullable|string|max:100',
            'presentation_courte' => 'sometimes|nullable|string|max:300',
            'alertes_email' => 'sometimes|boolean',
            // Un changement de type exige les informations du nouveau type
            ...ProfilCandidat::regles($type, $creation || $typeChange),
        ];
    }

    /** Valide la requête selon le type (envoyé, ou celui du profil existant). */
    private function valider(Request $request, ?Profile $profil, bool $creation)
    {
        $actuel = $profil?->type_profil ?? 'etudiant';
        $type = in_array($request->input('type_profil'), Profile::TYPES, true) ? $request->input('type_profil') : $actuel;
        $regles = $this->reglesProfil($creation, $type, $type !== $actuel);
        // Changement de type : le pays déjà renseigné n'a pas à être renvoyé
        if (!$creation && $profil?->pays) {
            $regles['pays'] = ['sometimes', 'required', 'string', Rule::in(ProfilCandidat::PAYS)];
        }
        $validator = Validator::make($request->all(), $regles, ProfilCandidat::messages());
        return [$validator, $type];
    }

    /** Données à enregistrer : champs validés, et champs d'un autre type vidés. */
    private function donnees(array $valides, string $type): array
    {
        $donnees = $this->nettoyerCompetences($valides);
        foreach (ProfilCandidat::champsHorsType($type) as $champ) {
            $donnees[$champ] = null;
        }
        return $donnees;
    }

    /**
     * Suggestions d'universités et d'écoles déjà saisies par les membres
     * (plateforme panafricaine : pas de liste figée). Public, limité.
     */
    public function suggestionsEtablissements(Request $request)
    {
        $donnees = $request->validate([
            'q' => 'required|string|min:2|max:60',
            'pays' => ['nullable', 'string', Rule::in(ProfilCandidat::PAYS)],
        ]);
        $terme = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($donnees['q'])) . '%';

        $noms = Profile::query()
            ->whereNotNull('etablissement')
            ->where('etablissement', 'ilike', $terme)
            ->when($donnees['pays'] ?? null, fn ($q, $pays) => $q->where('pays', $pays))
            ->selectRaw('etablissement, count(*) as nb')
            ->groupBy('etablissement')
            ->orderByDesc('nb')
            ->limit(8)
            ->pluck('etablissement');

        return response()->json(['etablissements' => $noms]);
    }

    /** Nettoie la liste des compétences (espaces, doublons, vides). */
    private function nettoyerCompetences(array $donnees): array
    {
        if (array_key_exists('competences', $donnees) && is_array($donnees['competences'])) {
            $donnees['competences'] = array_values(array_unique(array_filter(
                array_map(fn ($c) => trim((string) $c), $donnees['competences'])
            )));
        }
        return $donnees;
    }

    /**
     * Affiche le profil de l'utilisateur connecté.
     */
    public function index()
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['message' => 'Utilisateur non authentifié.'], 401);
        }

        $profile = Profile::where('user_id', $user->id)->first();

        if (!$profile) {
            return response()->json(['message' => 'Vous n\'avez pas encore de profil.'], 404);
        }

        return response()->json($profile, 200);
    }

    /**
     * Crée le profil de l'utilisateur connecté.
     */
    public function store(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['message' => 'Utilisateur non authentifié.'], 401);
        }

        // Correction lot 2 : un profil VIDE est créé à l'inscription, donc ce
        // contrôle renvoyait TOUJOURS 409. On bloque seulement si le profil
        // est déjà rempli ; sinon on complète le profil vide existant.
        $existant = Profile::where('user_id', $user->id)->first();
        if ($existant && $existant->nom) {
            return response()->json(['message' => 'Vous avez déjà un profil.'], 409);
        }

        [$validator, $type] = $this->valider($request, $existant, true);

        if ($validator->fails()) {
            return response()->json(['erreurs' => $validator->errors()], 422);
        }

        // Création du profil (ou complétion du profil créé à l'inscription)
        $profile = Profile::updateOrCreate(
            ['user_id' => $user->id],
            $this->donnees($validator->validated(), $type)
        );

        return response()->json(['message' => 'Profil créé avec succès.', 'profile' => $profile], 201);
    }

    /**
     * Affiche le profil de l'utilisateur connecté.
     */
  public function getparametre()
{
    $user = Auth::user();

    $entreprise = $user->entreprise;

    if (!$entreprise) {
        return response()->json(['message' => 'Aucun paramètre entreprise trouvé.'], 404);
    }

    // Lot 4 : on joint l'email du compte (affiché dans les paramètres, non modifiable ici)
    return response()->json([...$entreprise->toArray(), 'email' => $user->email], 200);
}


    /**
     * Met à jour le profil de l'utilisateur connecté.
     */
    public function update(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['message' => 'Utilisateur non authentifié.'], 401);
        }

        $profile = Profile::where('user_id', $user->id)->first();
        if (!$profile) {
            return response()->json(['message' => 'Vous n\'avez pas encore de profil.'], 404);
        }

        [$validator, $type] = $this->valider($request, $profile, false);

        if ($validator->fails()) {
            return response()->json(['erreurs' => $validator->errors()], 422);
        }

        $profile->update($this->donnees($validator->validated(), $type));

        return response()->json(['message' => 'Profil mis à jour avec succès.', 'profile' => $profile], 200);
    }

    /**
     * Supprime le profil de l'utilisateur connecté.
     */
    public function destroy()
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['message' => 'Utilisateur non authentifié.'], 401);
        }

        $profile = Profile::where('user_id', $user->id)->first();
        if (!$profile) {
            return response()->json(['message' => 'Vous n\'avez pas de profil à supprimer.'], 404);
        }

        $profile->delete();

        return response()->json(['message' => 'Profil supprimé avec succès.'], 200);
    }
    /* ---------------- Priorité 2 : CV enregistré dans le profil ---------------- */

    /** Enregistre (ou remplace) le CV du profil : PDF, 2 Mo max. */
    public function envoyerCv(Request $request)
    {
        $request->validate(
            ['cv' => 'required|file|mimes:pdf|max:2048'],
            ['cv.required' => 'Choisissez un fichier PDF.', 'cv.mimes' => 'Le CV doit être un fichier PDF.',
             'cv.file' => 'Le CV doit être un fichier PDF.', 'cv.max' => 'Le CV ne doit pas dépasser 2 Mo.']
        );

        $profile = Profile::firstOrCreate(['user_id' => Auth::id()]);
        $ancien = $profile->cv;

        $profile->update(['cv' => \App\Support\Fichiers::enregistrer($request->file('cv'), 'cvs-profils', self::DISQUE_CV)]);

        // L'ancien fichier n'est plus utile (les candidatures gardent leur propre copie)
        if ($ancien) {
            Storage::disk(self::DISQUE_CV)->delete($ancien);
        }

        return response()->json(['message' => 'CV enregistré dans votre profil.', 'profile' => $profile->fresh()], 200);
    }

    /** Télécharge son propre CV de profil. */
    public function telechargerCv()
    {
        $profile = Profile::where('user_id', Auth::id())->first();

        if (!$profile?->cv || !Storage::disk(self::DISQUE_CV)->exists($profile->cv)) {
            return response()->json(['message' => 'Aucun CV enregistré.'], 404);
        }

        return Storage::disk(self::DISQUE_CV)->download($profile->cv, 'mon-cv.pdf');
    }

    /** Retire le CV du profil. */
    public function supprimerCv()
    {
        $profile = Profile::where('user_id', Auth::id())->first();

        if ($profile?->cv) {
            Storage::disk(self::DISQUE_CV)->delete($profile->cv);
            $profile->update(['cv' => null]);
        }

        return response()->json(['message' => 'CV retiré de votre profil.'], 200);
    }

    /* ---------------- Photo du profil (privée ; sur le CV au choix d'un « Professionnel ») ---------------- */

    /**
     * Enregistre (ou remplace) la photo : JPEG carré de 200 à 2000 px, 2 Mo max.
     * La page l'allège et la recadre avant l'envoi (ce qui retire aussi les métadonnées).
     */
    public function envoyerPhoto(Request $request)
    {
        $request->validate(
            ['photo' => 'required|file|mimes:jpg,jpeg|mimetypes:image/jpeg|max:2048|dimensions:min_width=200,max_width=2000,ratio=1'],
            ['photo.required' => 'Choisissez une photo.', 'photo.file' => 'Choisissez une photo.',
             'photo.mimes' => 'La photo doit être une image JPG.', 'photo.mimetypes' => 'La photo doit être une image JPG.',
             'photo.max' => 'La photo ne doit pas dépasser 2 Mo.',
             'photo.dimensions' => 'La photo doit être carrée et mesurer au moins 200 × 200 pixels.']
        );

        $profile = Profile::firstOrCreate(['user_id' => Auth::id()]);
        $ancien = $profile->photo;
        $profile->update(['photo' => \App\Support\Fichiers::enregistrer($request->file('photo'), 'photos-profils', self::DISQUE_CV)]);
        if ($ancien) {
            Storage::disk(self::DISQUE_CV)->delete($ancien);
        }

        return response()->json(['message' => 'Photo enregistrée dans votre profil.', 'profile' => $profile->fresh()], 200);
    }

    /** Sa propre photo (jamais d'adresse publique). */
    public function lirePhoto()
    {
        $profile = Profile::where('user_id', Auth::id())->first();
        if (!$profile?->photo || !Storage::disk(self::DISQUE_CV)->exists($profile->photo)) {
            return response()->json(['message' => 'Aucune photo enregistrée.'], 404);
        }

        return Storage::disk(self::DISQUE_CV)->response($profile->photo, 'photo.jpg', [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Retire la photo du profil (et donc du CV). */
    public function supprimerPhoto()
    {
        $profile = Profile::where('user_id', Auth::id())->first();
        if ($profile?->photo) {
            Storage::disk(self::DISQUE_CV)->delete($profile->photo);
            $profile->update(['photo' => null, 'photo_cv' => false]);
        }

        return response()->json(['message' => 'Photo retirée de votre profil.'], 200);
    }

    /* ---------------- Lettre de motivation type enregistrée dans le profil ---------------- */

    /** Enregistre (ou remplace) la lettre type : PDF, 2 Mo max. */
    public function envoyerLettre(Request $request)
    {
        $request->validate(
            ['lettre' => 'required|file|mimes:pdf|max:2048'],
            ['lettre.required' => 'Choisissez un fichier PDF.', 'lettre.mimes' => 'La lettre doit être un fichier PDF.',
             'lettre.file' => 'La lettre doit être un fichier PDF.', 'lettre.max' => 'La lettre ne doit pas dépasser 2 Mo.']
        );

        $profile = Profile::firstOrCreate(['user_id' => Auth::id()]);
        $ancien = $profile->lettre;

        $profile->update(['lettre' => \App\Support\Fichiers::enregistrer($request->file('lettre'), 'lettres-profils', self::DISQUE_CV)]);

        // Les candidatures gardent leur propre copie
        if ($ancien) {
            Storage::disk(self::DISQUE_CV)->delete($ancien);
        }

        return response()->json(['message' => 'Lettre enregistrée dans votre profil.', 'profile' => $profile->fresh()], 200);
    }

    /** Télécharge sa propre lettre type. */
    public function telechargerLettre()
    {
        $profile = Profile::where('user_id', Auth::id())->first();

        if (!$profile?->lettre || !Storage::disk(self::DISQUE_CV)->exists($profile->lettre)) {
            return response()->json(['message' => 'Aucune lettre enregistrée.'], 404);
        }

        return Storage::disk(self::DISQUE_CV)->download($profile->lettre, 'ma-lettre-de-motivation.pdf');
    }

    /** Retire la lettre type du profil. */
    public function supprimerLettre()
    {
        $profile = Profile::where('user_id', Auth::id())->first();

        if ($profile?->lettre) {
            Storage::disk(self::DISQUE_CV)->delete($profile->lettre);
            $profile->update(['lettre' => null]);
        }

        return response()->json(['message' => 'Lettre retirée de votre profil.'], 200);
    }

public function updateParametreEntreprise(Request $request)
{
    $entreprise = Auth::user()->entreprise;

    if (!$entreprise) {
        return response()->json(['message' => 'Aucune entreprise associée à cet utilisateur.'], 404);
    }

    /*
     * Lot 4 : l'entreprise peut aussi modifier son nom, son secteur, son
     * contact et sa localisation (le formulaire les affichait mais l'API les
     * ignorait). Tous les champs sont facultatifs : seuls ceux envoyés sont
     * modifiés (avant, un champ absent était remis à vide).
     */
    $validator = Validator::make($request->all(), [
        'nom_entreprise'   => 'sometimes|required|string|max:255',
        'secteur_activite' => 'sometimes|required|string|max:255',
        'contact'          => 'sometimes|required|string|max:255|unique:entreprises,contact,' . $entreprise->id,
        'localisation'     => 'nullable|string|max:255',
        'description'      => 'nullable|string|max:1000',
        'facebook'         => 'nullable|url|max:255',
        'linkedin'         => 'nullable|url|max:255',
        'instagram'        => 'nullable|url|max:255',
        'logo'             => 'nullable|url|max:255',
        'favicon'          => 'nullable|url|max:255',
    ], [
        'contact.unique' => 'Ce contact est déjà utilisé par une autre entreprise.',
        '*.url'          => 'Ce lien doit être une adresse web valide (https://...).',
    ]);

    if ($validator->fails()) {
        return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
    }

    $entreprise->update($validator->validated());

    return response()->json(['message' => 'Paramètres entreprise mis à jour avec succès.', 'entreprise' => $entreprise], 200);
}
}
