Bonjour {{ $prenom }},

{{ count($offres) > 1 ? count($offres) . ' nouvelles offres correspondent à votre profil' : 'Une nouvelle offre correspond à votre profil' }} :

@foreach ($offres as $o)
- {{ $o['titre'] }} ({{ $o['type'] }}) — {{ $o['entreprise'] }}, {{ $o['lieu'] }}
  {{ $o['lien'] }}
@endforeach

Toutes les offres : {{ $lienToutesOffres }}

Ne plus recevoir ces alertes : {{ $lienDesinscription }}
