<?php

namespace App\Support;

/**
 * Texte lisible d'une page web, pour l'IA : sans scripts, menus ni pieds de page.
 * Chaque lien https est remplacé par « texte [L12] » et listé à part : l'IA
 * répond avec un numéro, jamais avec une adresse (elle ne peut pas en inventer).
 */
class TextePage
{
    public const LONGUEUR_MAX = 40000;
    public const LIENS_MAX = 300;

    /** @return array{texte: string, liens: array<int, string>, tronque: bool} */
    public static function depuisHtml(string $html, string $adresse): array
    {
        $doc = new \DOMDocument();
        $precedent = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($precedent);

        foreach (['script', 'style', 'noscript', 'svg', 'iframe', 'form', 'nav', 'footer', 'header', 'template'] as $balise) {
            $elements = iterator_to_array($doc->getElementsByTagName($balise));
            foreach ($elements as $element) {
                $element->parentNode?->removeChild($element);
            }
        }

        $liens = [];
        foreach (iterator_to_array($doc->getElementsByTagName('a')) as $a) {
            $url = self::absolue(trim($a->getAttribute('href')), $adresse);
            if (!$url || count($liens) >= self::LIENS_MAX) {
                continue;
            }
            $numero = array_search($url, $liens, true);
            if ($numero === false) {
                $numero = count($liens) + 1;
                $liens[$numero] = $url;
            }
            $a->appendChild($doc->createTextNode(" [L{$numero}]"));
        }

        foreach (['br', 'p', 'li', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'tr', 'section', 'article'] as $balise) {
            foreach (iterator_to_array($doc->getElementsByTagName($balise)) as $element) {
                $element->appendChild($doc->createTextNode("\n"));
            }
        }

        $corps = $doc->getElementsByTagName('body')->item(0) ?? $doc->documentElement;
        $texte = html_entity_decode((string) $corps?->textContent, ENT_QUOTES | ENT_HTML5);
        $texte = trim(preg_replace(['/[ \t\x{00A0}]+/u', '/\s*\n\s*/u'], [' ', "\n"], $texte));

        $tronque = mb_strlen($texte) > self::LONGUEUR_MAX;

        return ['texte' => $tronque ? mb_substr($texte, 0, self::LONGUEUR_MAX) : $texte, 'liens' => $liens, 'tronque' => $tronque];
    }

    /** Adresse absolue en https, ou null (mailto:, javascript:, http:, ancre…) */
    public static function absolue(string $href, string $base): ?string
    {
        if ($href === '' || str_starts_with($href, '#')) {
            return null;
        }
        $href = preg_replace('/#.*$/', '', $href);
        $b = parse_url($base);
        if (!$b || empty($b['host'])) {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            $url = $href;
        } elseif (str_starts_with($href, '//')) {
            $url = 'https:' . $href;
        } elseif (str_starts_with($href, '/')) {
            $url = "https://{$b['host']}{$href}";
        } else {
            $dossier = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
            $url = "https://{$b['host']}" . ($dossier ?: '/') . $href;
        }

        // Nettoie « ./ » et « dossier/../ »
        $url = preg_replace('#/\./#', '/', $url);
        while (preg_match('#/[^/]+/\.\./#', $url)) {
            $url = preg_replace('#/[^/]+/\.\./#', '/', $url, 1);
        }

        return str_starts_with($url, 'https://') && mb_strlen($url) <= 500 ? $url : null;
    }
}
