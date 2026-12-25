<?php

namespace App\Services;

use App\Models\Candidature;
use App\Models\ExperienceVerifiee;
use App\Models\Offre;
use App\Models\Stage;

/**
 * Lot 7.1 : expériences vérifiées et compétences confirmées.
 *
 * - Fin de stage, d'emploi ou de mission : l'entreprise (vérifiée) coche
 *   jusqu'à 5 compétences et peut en écrire une.
 * - Petit boulot terminé : la personne qui a publié (identité vérifiée, ou
 *   entreprise vérifiée) coche jusqu'à 3 compétences et dit si elle recommande.
 * La personne candidate ne peut pas modifier une expérience vérifiée, seulement la masquer.
 */
class ExperiencesVerifiees
{
    public const LONGUEUR_COMPETENCE = 40;

    /** Règles de validation des compétences confirmées */
    public static function regles(int $max): array
    {
        return [
            'competences' => "sometimes|nullable|array|max:{$max}",
            'competences.*' => 'nullable|string|max:' . self::LONGUEUR_COMPETENCE,
        ];
    }

    public static function messages(int $max): array
    {
        return [
            'competences.max' => "Cochez au plus {$max} compétences.",
            'competences.*.max' => 'Une compétence fait au plus ' . self::LONGUEUR_COMPETENCE . ' caractères.',
        ];
    }

    /** Nettoyage : sans doublon (casse ignorée), sans case vide, dans la limite */
    public static function nettoyer(?array $competences, int $max): array
    {
        $propres = [];
        foreach ($competences ?? [] as $c) {
            $c = trim(preg_replace('/\s+/u', ' ', (string) $c));
            if ($c !== '' && !in_array(mb_strtolower($c), array_map('mb_strtolower', $propres), true)) {
                $propres[] = mb_substr($c, 0, self::LONGUEUR_COMPETENCE);
            }
        }
        return array_slice($propres, 0, $max);
    }

    /** Compétences proposées à cocher : celles que la personne a déclarées dans son profil */
    public static function proposees(?\App\Models\User $candidat): array
    {
        return array_values(array_filter((array) ($candidat?->profile?->competences ?? []), fn ($c) => is_string($c) && trim($c) !== ''));
    }

    /** Fin d'un dossier (stage, alternance, emploi, mission) évalué par une entreprise vérifiée */
    public static function depuisStage(Stage $stage, array $competences = []): ?ExperienceVerifiee
    {
        $stage->loadMissing(['offre', 'entreprise']);
        if ($stage->statut !== Stage::EVALUE || !$stage->etudiant_id || $stage->entreprise?->statut !== 'valider') {
            return null;
        }
        $competences = self::nettoyer($competences, ExperienceVerifiee::MAX_COMPETENCES);
        $experience = ExperienceVerifiee::updateOrCreate(
            ['source' => ExperienceVerifiee::SOURCE_STAGE, 'source_id' => $stage->id],
            [
                'user_id' => $stage->etudiant_id,
                'type' => $stage->offre?->type ?? 'stage',
                'titre' => $stage->offre?->titre ?? 'Expérience',
                'structure' => $stage->entreprise->nom_entreprise,
                'entreprise_id' => $stage->entreprise_id,
                'debut' => $stage->date_debut,
                'fin' => $stage->date_fin_effective ?? $stage->date_fin,
                'competences' => $competences ?: null,
                'recommande' => isset($stage->evaluation['recommande']) ? (bool) $stage->evaluation['recommande'] : null,
                'attestation_code' => $stage->attestation_code,
                'confirme_le' => $competences ? now() : null,
            ],
        );
        if ($competences) self::noter($stage->entreprise, $stage->etudiant?->profile, $stage->offre?->titre, $competences);
        return $experience;
    }

    /** Petit boulot terminé, confirmé par une personne vérifiée ou une entreprise vérifiée */
    public static function depuisPetitBoulot(Candidature $c, array $competences = [], ?bool $recommande = null): ?ExperienceVerifiee
    {
        $c->loadMissing(['offre.entreprise', 'user.profile']);
        $offre = $c->offre;
        if (!$offre?->estPetitBoulot() || $c->status !== Candidature::STATUS_TERMINEE) return null;
        // Un particulier ne publie qu'après la vérification de sa pièce ; une entreprise doit être vérifiée
        $verifie = $offre->user_id && !$offre->entreprise_id ? true : $offre->entreprise?->statut === 'valider';
        if (!$verifie) return null;

        $competences = self::nettoyer($competences, ExperienceVerifiee::MAX_COMPETENCES_PETIT_BOULOT);
        $experience = ExperienceVerifiee::updateOrCreate(
            ['source' => ExperienceVerifiee::SOURCE_PETIT_BOULOT, 'source_id' => $c->id],
            [
                'user_id' => $c->user_id,
                'type' => Offre::TYPE_PETIT_BOULOT,
                'titre' => $offre->titre,
                'structure' => $offre->nomRecruteur() ?: 'Particulier',
                'entreprise_id' => $offre->entreprise_id,
                'debut' => ($offre->debut_le ?? $c->retenue_le)?->toDateString(),
                'fin' => ($c->terminee_le ?? now())->toDateString(),
                'competences' => $competences ?: null,
                'recommande' => $recommande,
                'confirme_le' => $competences || $recommande !== null ? now() : null,
            ],
        );
        if ($competences && $offre->entreprise) self::noter($offre->entreprise, $c->user?->profile, $offre->titre, $competences);
        return $experience;
    }

    /** Les dossiers déjà terminés deviennent des expériences vérifiées (sans compétences cochées) */
    public static function rattraper(): int
    {
        $n = 0;
        Stage::with(['offre', 'entreprise'])->where('statut', Stage::EVALUE)->orderBy('id')
            ->chunkById(200, function ($stages) use (&$n) {
                foreach ($stages as $s) {
                    if (!ExperienceVerifiee::where('source', ExperienceVerifiee::SOURCE_STAGE)->where('source_id', $s->id)->exists()
                        && self::depuisStage($s)) $n++;
                }
            });
        Candidature::with(['offre.entreprise', 'user.profile'])->where('status', Candidature::STATUS_TERMINEE)
            ->whereHas('offre', fn ($q) => $q->where('type', Offre::TYPE_PETIT_BOULOT))->orderBy('id')
            ->chunkById(200, function ($liste) use (&$n) {
                foreach ($liste as $c) {
                    if (!ExperienceVerifiee::where('source', ExperienceVerifiee::SOURCE_PETIT_BOULOT)->where('source_id', $c->id)->exists()
                        && self::depuisPetitBoulot($c)) $n++;
                }
            });
        return $n;
    }

    /** Pour le recruteur : expériences vérifiées non masquées des personnes candidates */
    public static function pourRecruteur(iterable $candidatures): void
    {
        $users = collect($candidatures)->map(fn ($c) => $c->user)->filter()->unique('id');
        if ($users->isEmpty()) return;
        \Illuminate\Database\Eloquent\Collection::make($users->values()->all())
            ->load(['experiencesVerifiees' => fn ($q) => $q->where('masquee', false)]);
    }

    private static function noter($entreprise, $profil, ?string $titre, array $competences): void
    {
        $nom = trim(($profil?->prenom ?? '') . ' ' . ($profil?->nom ?? '')) ?: 'Personne candidate';
        Historique::noter($entreprise, 'competences_confirmees', $nom . ($titre ? " — {$titre}" : ''), ['competences' => implode(', ', $competences)]);
    }
}
