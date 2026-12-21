<?php

namespace App\Support;

use App\Models\Parametre;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lot Confiance : détection simple des offres qui demandent de l'argent.
 *
 * Une offre qui contient un de ces signaux n'est pas publiée tout de suite :
 * elle passe « en vérification » et l'admin décide. La liste est modifiable
 * par l'admin (Admin > Signalements) et n'est jamais envoyée au public.
 * La comparaison ignore les majuscules, les accents et les espaces en trop.
 */
class DetectionArnaque
{
    private const CLE = 'signaux_arnaque';

    /** Signaux par défaut (avant toute modification par l'admin) */
    public const DEFAUTS = [
        'frais de dossier',
        "frais d'inscription",
        'frais de traitement',
        'frais de formation',
        'frais de visa',
        'frais de recrutement',
        'dépôt de garantie',
        'caution à payer',
        'payer pour postuler',
        'paiement préalable',
        'argent facile',
        'revenu garanti',
        'gain rapide',
        'western union',
        'moneygram',
    ];

    /** Libellé du signal « numéro de paiement à côté d'une demande d'argent » */
    public const SIGNAL_NUMERO = 'numéro de paiement Mobile Money';

    /** Mots d'argent qui, près d'un numéro de téléphone, font penser à une demande de paiement */
    private const MOTS_ARGENT = ['orange money', 'mtn money', 'mobile money', 'momo', 'wave', 'payer', 'paiement',
                                 'verser', 'versement', 'envoyer', 'frais', 'transfert'];

    /** @return string[] */
    public static function signaux(): array
    {
        return Cache::rememberForever(self::CLE, function () {
            $valeur = Parametre::where('cle', self::CLE)->value('valeur');
            $liste = $valeur ? json_decode($valeur, true) : null;

            return is_array($liste) ? $liste : self::DEFAUTS;
        });
    }

    /** @param string[] $signaux */
    public static function enregistrer(array $signaux): void
    {
        $propres = array_values(array_unique(array_filter(array_map(fn ($s) => trim((string) $s), $signaux))));
        Parametre::updateOrCreate(['cle' => self::CLE], ['valeur' => json_encode($propres, JSON_UNESCAPED_UNICODE)]);
        Cache::forget(self::CLE);
    }

    /**
     * Signaux trouvés dans le texte (dans la forme de la liste, pour l'affichage admin).
     *
     * @return string[]
     */
    public static function trouver(string $texte): array
    {
        $propre = self::normaliser($texte);
        $trouves = [];

        foreach (self::signaux() as $signal) {
            $cherche = self::normaliser($signal);
            if ($cherche !== '' && str_contains($propre, $cherche)) {
                $trouves[] = $signal;
            }
        }

        if (self::numeroPresDeArgent($propre)) {
            $trouves[] = self::SIGNAL_NUMERO;
        }

        return array_values(array_unique($trouves));
    }

    /** Minuscules, sans accents, apostrophes et espaces uniformisés */
    public static function normaliser(string $texte): string
    {
        $texte = str_replace(['’', '‘', '`'], "'", $texte);
        $texte = Str::lower(Str::ascii($texte));

        return trim(preg_replace('/\s+/', ' ', $texte) ?? '');
    }

    /** Un numéro de téléphone (8 chiffres ou plus) à moins de 60 caractères d'un mot d'argent */
    private static function numeroPresDeArgent(string $texte): bool
    {
        if (!preg_match_all('/\+?\d[\d .-]{6,}\d/', $texte, $numeros, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        foreach ($numeros[0] as [$numero, $position]) {
            // Un montant (« 15 000 000 GNF ») n'est pas un numéro de téléphone
            $suite = substr($texte, $position + strlen($numero), 8);
            if (strlen(preg_replace('/\D/', '', $numero)) < 8 || preg_match('/^\s*(gnf|fcfa|cfa|xof|xaf|fg|francs?|eur|euros?|usd|\$|dollars?)\b/', $suite)) {
                continue;
            }
            $debut = max(0, $position - 60);
            $autour = substr($texte, $debut, ($position - $debut) + strlen($numero) + 60);
            foreach (self::MOTS_ARGENT as $mot) {
                if (preg_match('/\b' . preg_quote($mot, '/') . '/', $autour)) {
                    return true;
                }
            }
        }

        return false;
    }
}
