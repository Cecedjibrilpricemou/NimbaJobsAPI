<?php

namespace App\Services;

use App\Models\Candidature;
use App\Models\Offre;
use App\Models\Profile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Offres recommandées à un candidat, avec les raisons affichées
 * ("Votre domaine", "Dans votre pays", "Télétravail"…).
 * Même calcul pour le tableau de bord et pour les alertes par email.
 *
 * Score simple et explicable :
 *  - type d'offre adapté au profil (étudiant -> stage, alternance…) : +2
 *  - même domaine que le profil : +4
 *  - mots du parcours retrouvés dans l'offre (filière, métier, compétences) : +3 chacun (3 max)
 *  - même pays : +3 ; télétravail : +2
 *  - offre publiée il y a moins de 7 jours : +1
 * Une offre n'est proposée que si elle correspond au parcours (domaine ou
 * mots-clés) quand le profil en a, sinon au moins au pays.
 * Exclues : offres expirées, déjà postulées, entreprises non validées.
 */
class Recommandations
{
    public const SCORE_MIN = 4;

    /** Score minimal pour une alerte email (plus exigeant que le tableau de bord) */
    public const SCORE_ALERTE = 6;

    private const TYPES_PAR_PROFIL = [
        'etudiant' => ['stage', 'alternance'],
        'diplome' => ['emploi', 'stage', 'alternance'],
        'professionnel' => ['emploi', 'freelance'],
    ];

    /**
     * @param \Illuminate\Support\Carbon|null $publieesDepuis  seulement les offres publiées après cette date (alertes)
     * @return Collection<int, array{offre: Offre, score: float, raisons: string[]}>
     */
    public static function pour(Profile $profil, int $limite = 6, $publieesDepuis = null, float $scoreMin = self::SCORE_MIN): Collection
    {
        $dejaPostulees = Candidature::where('user_id', $profil->user_id)->pluck('offre_id')->all();

        $offres = Offre::with('entreprise:id,nom_entreprise,logo')
            ->whereHas('entreprise', fn ($q) => $q->where('statut', 'valider'))
            ->whereNotIn('id', $dejaPostulees)
            ->whereDate('date_fin', '>=', now()->toDateString())
            ->when($publieesDepuis, fn ($q) => $q->where('created_at', '>', $publieesDepuis))
            ->latest()
            ->limit(300) // les plus récentes suffisent pour un classement
            ->get();

        $types = self::TYPES_PAR_PROFIL[$profil->type_profil ?? 'etudiant'] ?? self::TYPES_PAR_PROFIL['etudiant'];
        $domaine = self::normaliser($profil->domaine);
        $motsCles = collect([$profil->filiere, $profil->poste, ...($profil->competences ?? [])])
            ->flatMap(fn ($t) => self::mots($t))->unique()->values();

        return $offres
            ->map(function (Offre $offre) use ($profil, $types, $domaine, $motsCles) {
                $score = 0.0;
                $raisons = [];
                $texte = self::normaliser("{$offre->titre} {$offre->description} {$offre->domaine}");

                if (in_array($offre->type ?? 'stage', $types, true)) {
                    $score += 2;
                }
                $memeDomaine = $domaine !== '' && $domaine === self::normaliser($offre->domaine);
                if ($memeDomaine) {
                    $score += 4;
                    $raisons[] = 'Votre domaine';
                }
                // Début de mot : "genie" ne doit pas correspondre à "ingenieur"
                $trouves = $motsCles->filter(fn ($m) => preg_match('/(^|[^a-z0-9])' . preg_quote($m, '/') . '/', $texte))->count();
                if ($trouves) {
                    $score += 3 * min($trouves, 3);
                    if (!$memeDomaine) {
                        $raisons[] = 'Correspond à votre parcours';
                    }
                }
                $memePays = $profil->pays && $offre->pays === $profil->pays;
                if ($offre->mode_travail === 'teletravail') {
                    $score += 2;
                    $raisons[] = 'Télétravail';
                } elseif ($memePays) {
                    $score += 3;
                    $raisons[] = 'Dans votre pays';
                }
                if ($offre->created_at && $offre->created_at->gt(now()->subDays(7))) {
                    $score += 1;
                    $raisons[] = 'Nouvelle';
                }

                $aUnParcours = $domaine !== '' || $motsCles->isNotEmpty();
                $pertinente = $aUnParcours ? ($memeDomaine || $trouves > 0) : ($memePays || $offre->mode_travail === 'teletravail');

                return ['offre' => $offre->rafraichirStatut(), 'score' => $pertinente ? $score : 0, 'raisons' => $raisons];
            })
            ->filter(fn ($r) => $r['score'] >= $scoreMin)
            ->sortByDesc('score')
            ->take($limite)
            ->values();
    }

    /** Minuscules sans accents : "Comptabilité" = "comptabilite" */
    public static function normaliser(?string $texte): string
    {
        return Str::lower(Str::ascii(trim((string) $texte)));
    }

    /** Mots significatifs d'un intitulé ("Génie informatique" -> ["genie", "informatique"]) */
    private static function mots(?string $texte): array
    {
        $vides = ['de', 'des', 'du', 'la', 'le', 'les', 'et', 'en', 'pour', 'avec', 'sur', 'aux'];
        return collect(preg_split('/[^a-z0-9+#]+/', self::normaliser($texte)) ?: [])
            ->filter(fn ($m) => strlen($m) >= 3 && !in_array($m, $vides, true))
            ->values()->all();
    }
}
