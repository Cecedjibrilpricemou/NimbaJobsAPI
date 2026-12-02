{{-- Point 5 bis — fiche de mission (freelance), validée par le client et le / la prestataire --}}
@php
  $date = fn ($d) => $d ? $d->locale('fr')->isoFormat('D MMMM YYYY') : '…';
  $montant = $stage->gratification ? number_format((float) $stage->gratification, 0, ',', ' ') . ' ' . $stage->devise : null;
  $validee = $stage->valide_entreprise_le && $stage->valide_etudiant_le;
  $entreprise = $stage->entreprise;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Fiche de mission — {{ $stagiaire }}</title>
@include('stages._styles')
</head>
<body>
  @unless($validee)<div class="projet">PROJET</div>@endunless

  <h1>FICHE DE MISSION</h1>
  <p class="sous-titre">{{ $stage->offre->titre }} · Mission freelance · Dossier n° {{ $stage->id }}</p>

  <table class="parties"><tr>
    <td>
      <div class="partie">Le client</div>
      <div class="nom">{{ $entreprise->nom_entreprise }}</div>
      @if($entreprise->localisation)<div>{{ $entreprise->localisation }}</div>@endif
    </td>
    <td>
      <div class="partie">Le / la prestataire</div>
      <div class="nom">{{ $stagiaire }}</div>
      <div>{{ $stage->etudiant->email }}</div>
      @if($profil?->telephone)<div>{{ $profil->telephone }}</div>@endif
    </td>
  </tr></table>

  <h2>1. Mission et livrables</h2>
  <p>{!! nl2br(e($stage->missions ?? '…')) !!}</p>

  <h2>2. Calendrier</h2>
  <table class="infos">
    <tr><td class="l">Début</td><td>{{ $date($stage->date_debut) }}</td></tr>
    <tr><td class="l">Livraison au plus tard</td><td>{{ $date($stage->date_fin) }}</td></tr>
    @if($stage->lieu)<tr><td class="l">Lieu</td><td>{{ $stage->lieu }}</td></tr>@endif
  </table>

  <h2>3. Prix</h2>
  <p>{{ $montant ? "Le prix convenu pour la mission est de {$montant}, payable selon les modalités convenues entre les parties." : "Le prix et ses modalités de paiement sont convenus directement entre les parties." }}</p>

  <h2>4. Interlocuteur côté client</h2>
  <p>{{ $stage->tuteur_nom ?? '…' }}@if($stage->tuteur_fonction), {{ $stage->tuteur_fonction }}@endif @if($stage->tuteur_email)· {{ $stage->tuteur_email }}@endif @if($stage->tuteur_telephone)· {{ $stage->tuteur_telephone }}@endif</p>

  <h2>5. Engagements</h2>
  <p>Le / la prestataire réalise la mission en toute indépendance et livre les éléments décrits à l'article 1 dans les délais. Le client fournit les informations nécessaires et règle le prix convenu. Les deux parties gardent confidentielles les informations échangées.</p>

  <h2>6. Validation</h2>
  <p>La fiche est validée électroniquement par chaque partie sur la plateforme ; la date et l'heure de chaque validation sont enregistrées ci-dessous.</p>

  @include('stages._validations', ['libelleEntreprise' => 'Pour le client', 'libellePersonne' => 'Le / la prestataire'])

  <p class="note">Fiche proposée par la plateforme. Elle ne remplace pas un contrat de prestation ni la législation du pays concerné. Document généré le {{ now()->locale('fr')->isoFormat('D MMMM YYYY') }}.</p>
</body>
</html>
