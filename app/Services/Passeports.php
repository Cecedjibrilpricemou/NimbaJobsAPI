<?php

namespace App\Services;

use App\Models\Offre;
use App\Models\Passeport;
use App\Models\Stage;
use App\Models\User;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Lot 7.2 : passeport de compétences public.
 * Jamais l'âge, le genre, l'email ni l'adresse ; le téléphone seulement si la personne le choisit.
 */
class Passeports
{
    public static function pour(User $user): Passeport
    {
        return Passeport::firstOrCreate(['user_id' => $user->id], [
            'code' => Passeport::nouveauCode(),
            'blocs' => Passeport::BLOCS_PAR_DEFAUT,
            'actif' => false,
            'nom_complet' => false,
            'telephone' => false,
        ]);
    }

    /** Passeport visible publiquement (actif, compte candidat non bloqué) */
    public static function public(string $code): ?Passeport
    {
        $passeport = Passeport::with('user.profile')->where('code', strtoupper($code))->where('actif', true)->first();
        $user = $passeport?->user;

        return $user && $user->role === 'etudiant' && $user->bloque_le === null && $user->profile ? $passeport : null;
    }

    /** Contenu de la page publique (aussi utilisé pour l'aperçu et le PDF) */
    public static function contenu(Passeport $passeport): array
    {
        $user = $passeport->user;
        $profil = $user->profile;
        $nom = $passeport->nom_complet
            ? trim(($profil?->prenom ?? '') . ' ' . ($profil?->nom ?? ''))
            : Offre::nomCourt($profil?->prenom, $profil?->nom);

        $contenu = ['nom' => $nom ?: 'Candidat', 'mis_a_jour_le' => $passeport->updated_at?->toDateString()];

        if ($passeport->montre('metier')) {
            $contenu['metier'] = $profil?->metier ?: ($profil?->poste ?: null);
            $contenu['annees_experience'] = $profil?->annees_experience;
            $contenu['presentation'] = $profil?->presentation_courte ?: null;
        }
        if ($passeport->montre('ville')) {
            $contenu['ville'] = $profil?->ville ?: null;
        }
        if ($passeport->montre('disponibilite')) {
            $contenu['disponibilite'] = $profil?->disponibilite ?: null;
        }
        if ($passeport->montre('langues')) {
            $contenu['langues'] = collect((array) ($profil?->langues ?? []))
                ->filter(fn ($l) => is_array($l) && !empty($l['langue']))
                ->map(fn ($l) => ['langue' => (string) $l['langue'], 'niveau' => $l['niveau'] ?? null])->values()->all();
        }
        if ($passeport->montre('competences')) {
            $contenu['competences'] = ExperiencesVerifiees::proposees($user);
        }
        if ($passeport->montre('experiences')) {
            $contenu['experiences'] = $user->experiencesVerifiees()->where('masquee', false)->get()
                ->map(fn ($e) => [
                    'source' => $e->source,
                    'type' => $e->type,
                    'titre' => $e->titre,
                    'structure' => $e->structure,
                    'debut' => $e->debut?->toDateString(),
                    'fin' => $e->fin?->toDateString(),
                    'competences' => $e->competences ?? [],
                    'recommande' => $e->recommande,
                    // Code imprimé sur l'attestation : vérifiable sur /verifier/{code}
                    'code_attestation' => $e->source === 'stage' ? Stage::formaterCode($e->attestation_code) : null,
                ])->all();
        }
        if ($passeport->telephone && $profil?->telephone) {
            $contenu['telephone'] = $profil->telephone;
        }

        return $contenu;
    }

    /**
     * QR code SVG du lien public (sans extension GD). Les modules sont dessinés en
     * coordonnées finales : le moteur PDF ne met pas les SVG à l'échelle.
     */
    public static function qrSvg(string $url, int $taille = 300): string
    {
        $matrice = (new QRCode(new QROptions(['eccLevel' => 'M', 'addQuietzone' => true])))
            ->addByteSegment($url)->getQRMatrix()->getBooleanMatrix();
        $n = count($matrice);
        $module = $taille / $n;
        $chemin = '';
        foreach ($matrice as $y => $ligne) {
            foreach ($ligne as $x => $fonce) {
                if ($fonce) {
                    $chemin .= sprintf('M%s %sh%sv%sh-%sz', round($x * $module, 2), round($y * $module, 2),
                        round($module, 2), round($module, 2), round($module, 2));
                }
            }
        }

        return sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%1$d" viewBox="0 0 %1$d %1$d" role="img" aria-label="QR code">'
            . '<rect width="%1$d" height="%1$d" fill="#fff"/><path fill="#000" shape-rendering="crispEdges" d="%2$s"/></svg>', $taille, $chemin);
    }
}
