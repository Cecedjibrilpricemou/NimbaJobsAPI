<?php

namespace App\Http\Controllers;

use App\Models\Passeport;
use App\Services\Passeports;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Lot 7.2 : passeport de compétences (réglages du candidat, page publique, QR, PDF A5) */
class PasseportController extends Controller
{
    public function show(Request $request)
    {
        return response()->json($this->etat(Passeports::pour($request->user())));
    }

    public function update(Request $request)
    {
        $donnees = $request->validate([
            'actif' => 'sometimes|boolean',
            'blocs' => 'sometimes|array',
            'blocs.*' => ['string', Rule::in(array_keys(Passeport::BLOCS))],
            'nom_complet' => 'sometimes|boolean',
            'telephone' => 'sometimes|boolean',
        ]);
        if (array_key_exists('blocs', $donnees)) {
            // Ordre fixe, sans doublon
            $donnees['blocs'] = array_values(array_intersect(array_keys(Passeport::BLOCS), $donnees['blocs']));
        }

        $passeport = Passeports::pour($request->user());
        $passeport->update($donnees);

        return response()->json(['message' => $passeport->actif
            ? 'Passeport enregistré : la page publique est en ligne.'
            : 'Passeport enregistré : la page publique est désactivée.'] + $this->etat($passeport->fresh()));
    }

    /** Nouveau lien : l'ancien ne fonctionne plus */
    public function nouveauLien(Request $request)
    {
        $passeport = Passeports::pour($request->user());
        $passeport->update(['code' => Passeport::nouveauCode()]);

        return response()->json(['message' => 'Nouveau lien créé : l\'ancien lien et l\'ancien QR code ne fonctionnent plus.']
            + $this->etat($passeport->fresh()));
    }

    /** PDF A5 à imprimer, avec le QR code */
    public function pdf(Request $request)
    {
        $passeport = Passeports::pour($request->user());
        if (!$passeport->actif) {
            return response()->json(['message' => 'Activez d\'abord votre passeport public.'], 422);
        }
        $passeport->load('user.profile');
        $contenu = Passeports::contenu($passeport);

        return Pdf::loadView('passeport.pdf', [
            'contenu' => $contenu,
            'url' => $passeport->url(),
            'qr' => 'data:image/svg+xml;base64,' . base64_encode(Passeports::qrSvg($passeport->url(), 117)),
        ])->setPaper('a5')
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'isFontSubsettingEnabled' => true])
            ->download('passeport-' . Str::slug($contenu['nom']) . '.pdf');
    }

    /** Page publique : jamais indexée */
    public function publique(string $code)
    {
        $passeport = Passeports::public($code);
        if (!$passeport) {
            return response()->json(['message' => 'Ce passeport n\'existe pas ou n\'est plus public.'], 404)
                ->header('X-Robots-Tag', 'noindex, nofollow');
        }

        return response()->json(['passeport' => Passeports::contenu($passeport)])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store');
    }

    private function etat(Passeport $passeport): array
    {
        $passeport->loadMissing('user.profile');

        return [
            'passeport' => [
                'actif' => $passeport->actif,
                'code' => $passeport->code,
                'url' => $passeport->url(),
                'blocs' => $passeport->blocs ?? [],
                'nom_complet' => $passeport->nom_complet,
                'telephone' => $passeport->telephone,
            ],
            'blocs_disponibles' => Passeport::BLOCS,
            'apercu' => Passeports::contenu($passeport),
            'qr_svg' => Passeports::qrSvg($passeport->url(), 200),
        ];
    }
}
