<?php

namespace App\Http\Controllers;

use App\Models\Entreprise;
use App\Models\Offre;
use Illuminate\Support\Facades\Cache;

/**
 * Point 2 (référencement) — plan du site pour les moteurs de recherche.
 * Le serveur du front le sert sur /sitemap.xml. Seules les pages publiques
 * y figurent : offres encore ouvertes et entreprises validées.
 */
class SitemapController extends Controller
{
    private const MAX_URLS = 5000;

    public function __invoke()
    {
        $xml = Cache::remember('sitemap.xml', now()->addHour(), fn () => $this->construire());

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    private function construire(): string
    {
        $front = config('app.front_url');
        $urls = [
            ['loc' => $front . '/', 'freq' => 'daily', 'prio' => '1.0', 'maj' => null],
            // Liste publique des offres (filtres et pages : adresses à paramètres, non listées)
            ['loc' => $front . '/offres', 'freq' => 'daily', 'prio' => '0.9', 'maj' => null],
            ['loc' => $front . '/tarifs', 'freq' => 'monthly', 'prio' => '0.6', 'maj' => null],
            ['loc' => $front . '/conditions', 'freq' => 'yearly', 'prio' => '0.2', 'maj' => null],
            ['loc' => $front . '/confidentialite', 'freq' => 'yearly', 'prio' => '0.2', 'maj' => null],
        ];

        $offres = Offre::visibles()
            ->latest('updated_at')
            ->limit(self::MAX_URLS)
            ->get(['id', 'date_debut', 'date_fin', 'duree', 'statut', 'updated_at']);

        foreach ($offres as $offre) {
            if ($offre->calculerStatut() === Offre::STATUT_EXPIRE) {
                continue;
            }
            $urls[] = ['loc' => "{$front}/offres/{$offre->id}", 'freq' => 'weekly', 'prio' => '0.8', 'maj' => $offre->updated_at];
        }

        Entreprise::where('statut', 'valider')
            ->limit(self::MAX_URLS)
            ->get(['id', 'updated_at'])
            ->each(function ($e) use (&$urls, $front) {
                $urls[] = ['loc' => "{$front}/entreprises/{$e->id}", 'freq' => 'weekly', 'prio' => '0.5', 'maj' => $e->updated_at];
            });

        $lignes = ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'];
        foreach ($urls as $u) {
            $lignes[] = '  <url><loc>' . htmlspecialchars($u['loc'], ENT_XML1) . '</loc>'
                . ($u['maj'] ? '<lastmod>' . $u['maj']->toDateString() . '</lastmod>' : '')
                . "<changefreq>{$u['freq']}</changefreq><priority>{$u['prio']}</priority></url>";
        }
        $lignes[] = '</urlset>';

        return implode("\n", $lignes) . "\n";
    }
}
