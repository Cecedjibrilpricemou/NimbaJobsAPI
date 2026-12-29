<?php

namespace App\Services;

use App\Models\Offre;
use App\Models\OffreImportee;
use App\Models\SourceOffre;
use App\Support\DetectionArnaque;
use App\Support\ProfilCandidat;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Collecte automatique (I1) : lit chaque nuit les flux RSS des sites officiels
 * choisis par l'admin et met les nouvelles annonces « à valider ».
 * Rien n'est publié sans l'admin ; rien n'est inventé : un champ absent reste vide.
 */
class CollecteOffres
{
    public const AGENT = 'NimbaJobsBot/1.0 (+https://nimbajobs.pariso.tech)';
    public const PAR_SOURCE = 50;
    public const PAR_NUIT = 300;
    public const LONGUEUR_RESUME = 300;
    public const JOURS_SANS_DATE = 30;

    /** Noms anglais des pays d'Afrique (ReliefWeb) -> nos noms */
    private const PAYS_ANGLAIS = [
        'south africa' => 'Afrique du Sud', 'algeria' => 'Algérie', 'angola' => 'Angola', 'benin' => 'Bénin',
        'botswana' => 'Botswana', 'burkina faso' => 'Burkina Faso', 'burundi' => 'Burundi', 'cabo verde' => 'Cabo Verde',
        'cape verde' => 'Cabo Verde', 'cameroon' => 'Cameroun', 'comoros' => 'Comores', 'congo' => 'Congo',
        "côte d'ivoire" => "Côte d'Ivoire", "cote d'ivoire" => "Côte d'Ivoire", 'ivory coast' => "Côte d'Ivoire",
        'djibouti' => 'Djibouti', 'egypt' => 'Égypte', 'eritrea' => 'Érythrée', 'eswatini' => 'Eswatini',
        'ethiopia' => 'Éthiopie', 'gabon' => 'Gabon', 'gambia' => 'Gambie', 'ghana' => 'Ghana', 'guinea' => 'Guinée',
        'equatorial guinea' => 'Guinée équatoriale', 'guinea-bissau' => 'Guinée-Bissau', 'kenya' => 'Kenya',
        'lesotho' => 'Lesotho', 'liberia' => 'Libéria', 'libya' => 'Libye', 'madagascar' => 'Madagascar',
        'malawi' => 'Malawi', 'mali' => 'Mali', 'morocco' => 'Maroc', 'mauritius' => 'Maurice', 'mauritania' => 'Mauritanie',
        'mozambique' => 'Mozambique', 'namibia' => 'Namibie', 'niger' => 'Niger', 'nigeria' => 'Nigeria', 'uganda' => 'Ouganda',
        'democratic republic of the congo' => 'RD Congo', 'central african republic' => 'République centrafricaine',
        'rwanda' => 'Rwanda', 'sao tome and principe' => 'Sao Tomé-et-Principe', 'senegal' => 'Sénégal',
        'seychelles' => 'Seychelles', 'sierra leone' => 'Sierra Leone', 'somalia' => 'Somalie', 'sudan' => 'Soudan',
        'south sudan' => 'Soudan du Sud', 'united republic of tanzania' => 'Tanzanie', 'tanzania' => 'Tanzanie',
        'chad' => 'Tchad', 'togo' => 'Togo', 'tunisia' => 'Tunisie', 'zambia' => 'Zambie', 'zimbabwe' => 'Zimbabwe',
    ];

    /**
     * Collecte toutes les sources actives (ou une seule). Retourne le nombre
     * de nouvelles annonces par source : [source_id => nombre].
     */
    public static function toutes(?int $sourceId = null): array
    {
        $resultats = [];
        $restant = self::PAR_NUIT;
        $dernierHote = null;

        // Les pages web passent par l'IA (CollecteIa), pas par ce lecteur de flux
        $sources = SourceOffre::where('active', true)->where('format', 'rss')->when($sourceId, fn ($q) => $q->whereKey($sourceId))->orderBy('id')->get();
        foreach ($sources as $source) {
            if ($restant <= 0) {
                break;
            }
            // Politesse : 2 secondes entre deux pages d'un même site
            $hote = parse_url($source->url, PHP_URL_HOST);
            if ($hote === $dernierHote && !app()->runningUnitTests()) {
                sleep(2);
            }
            $dernierHote = $hote;

            $nouvelles = self::source($source, min(self::PAR_SOURCE, $restant));
            $resultats[$source->id] = $nouvelles;
            $restant -= $nouvelles;
        }

        return $resultats;
    }

    /** Lit une source et enregistre ses nouvelles annonces (au plus $limite) */
    public static function source(SourceOffre $source, int $limite = self::PAR_SOURCE): int
    {
        try {
            if (!self::autoriseParRobots($source->url)) {
                throw new \RuntimeException('Le site interdit la collecte de cette page (robots.txt).');
            }
            $reponse = Http::withUserAgent(self::AGENT)->timeout(20)->accept('application/rss+xml, application/xml, text/xml')->get($source->url);
            if (!$reponse->successful()) {
                throw new \RuntimeException("Le site a répondu {$reponse->status()}.");
            }
            $annonces = self::lireFlux($reponse->body());
        } catch (\Throwable $e) {
            $source->forceFill(['collectee_le' => now(), 'dernieres_nouvelles' => 0,
                'derniere_erreur' => mb_substr($e instanceof \RuntimeException ? $e->getMessage() : 'Lecture impossible du flux.', 0, 300)])->save();

            return 0;
        }

        $nouvelles = 0;
        foreach ($annonces as $annonce) {
            if ($nouvelles >= $limite) {
                break;
            }
            if (self::enregistrer($source, $annonce)) {
                $nouvelles++;
            }
        }

        $source->forceFill(['collectee_le' => now(), 'dernieres_nouvelles' => $nouvelles, 'derniere_erreur' => null])->save();

        return $nouvelles;
    }

    /**
     * Annonces d'un flux RSS 2.0 ou Atom : titre, lien, texte.
     * Pour ReliefWeb, le texte commence par « Country », « Organization » et « Closing date ».
     *
     * @return array<int, array{titre: string, lien: string, texte: string, pays: ?string, organisme: ?string, date_limite: ?string}>
     */
    public static function lireFlux(string $xml): array
    {
        $precedent = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($precedent);
        if ($doc === false || !in_array(strtolower($doc->getName()), ['rss', 'feed', 'rdf'], true)) {
            throw new \RuntimeException("Ce n'est pas un flux RSS lisible.");
        }

        // RSS 2.0 : channel/item ; RSS 1.0 (RDF) : item à la racine ; Atom : entry
        $elements = isset($doc->channel->item) ? $doc->channel->item : (isset($doc->item) ? $doc->item : ($doc->entry ?? []));
        $annonces = [];
        foreach ($elements as $item) {
            $lien = trim((string) ($item->link['href'] ?? '') ?: (string) $item->link);
            $titre = trim(html_entity_decode((string) $item->title, ENT_QUOTES | ENT_HTML5));
            if ($titre === '' || !Str::startsWith($lien, 'https://')) {
                continue;
            }
            $html = html_entity_decode((string) ($item->description ?? $item->summary ?? $item->content ?? ''), ENT_QUOTES | ENT_HTML5);

            $annonces[] = [
                'titre' => mb_substr($titre, 0, 255),
                'lien' => mb_substr($lien, 0, 500),
                'pays' => self::balise($html, 'country', 'Country'),
                'organisme' => self::balise($html, 'source', 'Organization'),
                'date_limite' => self::dateDepuis(self::balise($html, 'closing', 'Closing date')),
                'texte' => self::texte(preg_replace('#<div class="(tag|date)[^"]*"[^>]*>.*?</div>#s', '', $html)),
            ];
        }

        return $annonces;
    }

    /** Enregistre une annonce si elle est nouvelle, encore ouverte et en Afrique. Retourne true si enregistrée. */
    private static function enregistrer(SourceOffre $source, array $annonce): bool
    {
        return self::ajouterFiche($source, [
            'titre' => $annonce['titre'],
            'lien' => $annonce['lien'],
            'organisme' => $annonce['organisme'],
            'type' => self::type($annonce['titre'], $source->type_offre),
            'pays' => self::pays($annonce['pays']) ?? $source->pays,
            'date_limite' => $annonce['date_limite'],
            'resume' => self::resume($annonce['texte']),
            'controle' => $annonce['texte'],
            // Pas en français : traduite et résumée par l'IA (si la source le demande)
            'traduire' => $source->traduire && !self::enFrancais($annonce['titre'] . ' ' . $annonce['texte']),
        ]);
    }

    /** Détection simple par les petits mots les plus courants de chaque langue */
    public static function enFrancais(string $texte): bool
    {
        $mots = array_count_values(preg_split('/[^\p{L}]+/u', mb_strtolower($texte), -1, PREG_SPLIT_NO_EMPTY));
        $compte = fn (array $liste) => array_sum(array_map(fn ($m) => $mots[$m] ?? 0, $liste));

        return $compte(['le', 'la', 'les', 'des', 'du', 'une', 'et', 'pour', 'dans', 'est', 'sur', 'avec', 'aux', 'au'])
            >= $compte(['the', 'and', 'of', 'to', 'for', 'with', 'in', 'is', 'on', 'are', 'will', 'be', 'you', 'this']);
    }

    /** Annonce déjà importée (ou déjà publiée) à partir de ce lien */
    public static function dejaConnue(string $lien): bool
    {
        return OffreImportee::where('cle', hash('sha256', self::normaliserLien($lien)))->exists()
            || Offre::where('lien_candidature', $lien)->exists();
    }

    /**
     * Met une fiche « à valider » si elle est nouvelle et encore ouverte.
     * « controle » : texte complet lu, pour la détection des arnaques.
     * Retourne true si la fiche est enregistrée.
     */
    public static function ajouterFiche(SourceOffre $source, array $fiche): bool
    {
        if (self::dejaConnue($fiche['lien'])) {
            return false;
        }

        // Date limite passée : l'annonce ne sert plus à personne
        if (!empty($fiche['date_limite']) && Carbon::parse($fiche['date_limite'])->lt(today())) {
            return false;
        }

        $titre = mb_substr($fiche['titre'], 0, 255);
        $organisme = !empty($fiche['organisme']) ? mb_substr($fiche['organisme'], 0, 150) : null;
        $dateLimite = $fiche['date_limite'] ?? null;
        $doublon = OffreImportee::where('titre', $titre)->where('organisme', $organisme)->where('date_limite', $dateLimite)->exists()
            || ($organisme && Offre::whereNull('entreprise_id')->where('titre', $titre)->where('organisme', $organisme)->exists());
        if ($doublon) {
            return false;
        }

        $annonce = OffreImportee::create([
            'source_offre_id' => $source->id,
            'cle' => hash('sha256', self::normaliserLien($fiche['lien'])),
            'lien' => $fiche['lien'],
            'titre' => $titre,
            'organisme' => $organisme,
            'type' => $fiche['type'],
            'pays' => $fiche['pays'] ?? null,
            'location' => isset($fiche['location']) ? mb_substr($fiche['location'], 0, 255) : null,
            'date_limite' => $dateLimite,
            'resume' => $fiche['resume'] ?? null,
            'couverture' => $fiche['couverture'] ?? null,
            'traduction' => !empty($fiche['traduire']) ? OffreImportee::TRADUCTION_A_FAIRE : null,
            'texte_source' => !empty($fiche['traduire']) ? mb_substr($fiche['controle'] ?? '', 0, 20000) : null,
            'signaux' => DetectionArnaque::trouver($titre . "\n" . ($fiche['resume'] ?? '') . "\n" . ($fiche['controle'] ?? '')) ?: null,
        ]);
        // Source de confiance : publiée tout de suite si l'annonce est complète et sûre
        $annonce->setRelation('source', $source);
        QualiteCollecte::publierSiConfiance($annonce);

        return true;
    }

    /**
     * Publie une annonce validée par l'admin : une offre externe (on postule sur
     * le site de l'organisme), rattachée à sa source.
     */
    public static function publier(OffreImportee $importee, array $champs): Offre
    {
        $type = $champs['type'];
        $fin = !empty($champs['date_limite']) ? Carbon::parse($champs['date_limite']) : today()->addDays(self::JOURS_SANS_DATE);
        $jours = (int) today()->diffInDays($fin);
        $source = $importee->source;

        $offre = Offre::create([
            'titre' => $champs['titre'],
            'organisme' => $champs['organisme'],
            'type' => $type,
            'domaine' => $champs['domaine'] ?? null,
            'description' => rtrim($champs['resume']) . "\n\nAnnonce reprise de {$source->nom}. Lisez l'annonce complète et postulez sur le site de l'organisme.",
            'lien_candidature' => $importee->lien,
            'pays' => $champs['pays'],
            'location' => $champs['location'] ?? null,
            'mode_travail' => 'sur_site',
            'couverture' => $type === 'bourse' ? ($importee->couverture ?: null) : null,
            'remuneration' => $type === 'bourse' ? null : 'a_negocier',
            'duree' => 'À préciser',
            'date_debut' => today()->toDateString(),
            'date_fin' => $fin->toDateString(),
            // La date de début est aujourd'hui : sans ça, les candidatures seraient closes dès demain
            'date_limite_candidature' => $fin->toDateString(),
        ]);
        $offre->forceFill(['source_offre_id' => $source->id])->save();
        $offre->dateverify();

        $importee->forceFill(['statut' => OffreImportee::PUBLIEE, 'offre_id' => $offre->id, 'decide_le' => now(),
            'titre' => $champs['titre'], 'organisme' => $champs['organisme'], 'type' => $type, 'pays' => $champs['pays'],
            'location' => $champs['location'] ?? null, 'date_limite' => $champs['date_limite'] ?? null, 'resume' => $champs['resume']])->save();

        return $offre;
    }

    /** Règles robots.txt du site (User-agent * ou NimbaJobsBot), gardées un jour */
    public static function autoriseParRobots(string $url): bool
    {
        $parties = parse_url($url);
        $origine = ($parties['scheme'] ?? 'https') . '://' . ($parties['host'] ?? '');
        $chemin = ($parties['path'] ?? '/') . (isset($parties['query']) ? '?' . $parties['query'] : '');

        $interdits = Cache::remember('robots:' . sha1($origine), now()->addDay(), function () use ($origine) {
            try {
                $reponse = Http::withUserAgent(self::AGENT)->timeout(10)->get($origine . '/robots.txt');
            } catch (\Throwable) {
                return [];
            }

            return $reponse->successful() ? self::interditsRobots($reponse->body()) : [];
        });

        foreach ($interdits as $prefixe) {
            $motif = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($prefixe, '#')) . '#';
            if (preg_match($motif, $chemin)) {
                return false;
            }
        }

        return true;
    }

    /** Préfixes « Disallow » qui s'appliquent à NimbaJobsBot */
    public static function interditsRobots(string $contenu): array
    {
        $groupes = [];
        $agents = [];
        $dansRegles = false;
        foreach (preg_split('/\R/', $contenu) as $ligne) {
            $ligne = trim(preg_replace('/#.*/', '', $ligne));
            if (!str_contains($ligne, ':')) {
                continue;
            }
            [$champ, $valeur] = array_map('trim', explode(':', $ligne, 2));
            $champ = strtolower($champ);
            if ($champ === 'user-agent') {
                if ($dansRegles) {
                    $agents = [];
                    $dansRegles = false;
                }
                $agents[] = strtolower($valeur);
            } elseif ($champ === 'disallow') {
                $dansRegles = true;
                foreach ($agents as $agent) {
                    if ($valeur !== '') {
                        $groupes[$agent][] = $valeur;
                    } else {
                        $groupes[$agent] ??= [];
                    }
                }
            } else {
                $dansRegles = true;
            }
        }

        // Un groupe à notre nom remplace le groupe « * »
        return $groupes['nimbajobsbot'] ?? $groupes['*'] ?? [];
    }

    private static function balise(string $html, string $classe, string $libelle): ?string
    {
        if (preg_match('#<div class="[^"]*\b' . $classe . '\b[^"]*"[^>]*>\s*' . preg_quote($libelle, '#') . '\s*:\s*(.*?)</div>#si', $html, $m)) {
            $valeur = trim(strip_tags($m[1]));

            return $valeur !== '' ? $valeur : null;
        }

        return null;
    }

    private static function dateDepuis(?string $texte): ?string
    {
        if (!$texte) {
            return null;
        }
        try {
            return Carbon::parse($texte)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function texte(string $html): string
    {
        $texte = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/li|/h\d)[^>]*>#i', "\n", $html)), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace(['/[ \t\x{00A0}]+/u', '/\n\s*\n+/'], [' ', "\n"], $texte));
    }

    /** Court extrait (pas de copie de l'annonce entière) coupé sur un mot */
    private static function resume(string $texte): ?string
    {
        $texte = trim(preg_replace('/\s+/u', ' ', $texte));
        if ($texte === '') {
            return null;
        }
        if (mb_strlen($texte) <= self::LONGUEUR_RESUME) {
            return $texte;
        }
        $coupe = mb_substr($texte, 0, self::LONGUEUR_RESUME);
        $espace = mb_strrpos($coupe, ' ');

        return rtrim(mb_substr($coupe, 0, $espace ?: self::LONGUEUR_RESUME), " ,;:.") . '…';
    }

    /** Premier pays d'Afrique reconnu (« Guinea, Sierra Leone » -> Guinée) */
    public static function pays(?string $texte): ?string
    {
        foreach (preg_split('/\s*,\s*/', (string) $texte) as $nom) {
            $nom = trim($nom);
            if (in_array($nom, ProfilCandidat::PAYS, true)) {
                return $nom;
            }
            $traduit = self::PAYS_ANGLAIS[mb_strtolower($nom)] ?? null;
            if ($traduit) {
                return $traduit;
            }
        }

        return null;
    }

    private static function type(string $titre, string $parDefaut): string
    {
        if (preg_match('/\b(stage|stagiaire|intern|internship)\b/iu', $titre)) {
            return 'stage';
        }
        if (preg_match('/\b(consultant|consultancy|consultance|consultante)\b/iu', $titre)) {
            return 'freelance';
        }

        return in_array($parDefaut, Offre::TYPES, true) ? $parDefaut : 'emploi';
    }

    private static function normaliserLien(string $lien): string
    {
        // On garde la requête (?id=…) : seul le fragment (#…) ne change pas l'annonce
        return rtrim(preg_replace('/#.*$/', '', $lien), '/');
    }
}
