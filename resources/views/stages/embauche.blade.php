{{-- Point 5 bis — confirmation d'embauche (récapitulatif validé par l'entreprise et le / la salarié(e)) --}}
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
<title>Confirmation d'embauche — {{ $stagiaire }}</title>
@include('stages._styles')
</head>
<body>
  @unless($validee)<div class="projet">PROJET</div>@endunless

  <h1>CONFIRMATION D'EMBAUCHE</h1>
  <p class="sous-titre">{{ $stage->offre->titre }} · {{ $stage->type_contrat ?? 'Contrat' }} · Dossier n° {{ $stage->id }}</p>

  <table class="parties"><tr>
    <td>
      <div class="partie">L'employeur</div>
      <div class="nom">{{ $entreprise->nom_entreprise }}</div>
      @if($entreprise->localisation)<div>{{ $entreprise->localisation }}</div>@endif
      @if($entreprise->secteur_activite)<div>Secteur : {{ $entreprise->secteur_activite }}</div>@endif
    </td>
    <td>
      <div class="partie">Le / la salarié(e)</div>
      <div class="nom">{{ $stagiaire }}</div>
      <div>{{ $stage->etudiant->email }}</div>
      @if($profil?->telephone)<div>{{ $profil->telephone }}</div>@endif
    </td>
  </tr></table>

  <p>Par la présente, l'employeur confirme l'embauche du / de la salarié(e) aux conditions suivantes, que les deux parties acceptent :</p>

  <table class="infos">
    <tr><td class="l">Poste</td><td>{{ $stage->offre->titre }}</td></tr>
    <tr><td class="l">Type de contrat</td><td>{{ $stage->type_contrat ?? '…' }}</td></tr>
    <tr><td class="l">Prise de poste</td><td>{{ $date($stage->date_debut) }}</td></tr>
    @if($stage->date_fin)<tr><td class="l">Fin du contrat</td><td>{{ $date($stage->date_fin) }}</td></tr>@endif
    <tr><td class="l">Lieu de travail</td><td>{{ $stage->lieu ?? '…' }}</td></tr>
    <tr><td class="l">Horaires</td><td>{{ $stage->horaires ?: 'Horaires de l’entreprise' }}</td></tr>
    <tr><td class="l">Rémunération</td><td>{{ $montant ? "{$montant} brut par mois" : 'Selon le contrat de travail' }}</td></tr>
    <tr><td class="l">Responsable</td><td>{{ $stage->tuteur_nom ?? '…' }}@if($stage->tuteur_fonction), {{ $stage->tuteur_fonction }}@endif @if($stage->tuteur_email)· {{ $stage->tuteur_email }}@endif</td></tr>
  </table>

  <h2>Description du poste</h2>
  <p>{!! nl2br(e($stage->missions ?? '…')) !!}</p>

  <h2>Contrat de travail</h2>
  <p>Ce document confirme l'accord des parties sur les conditions principales de l'embauche. Le contrat de travail est établi par l'employeur conformément à la législation du travail du pays concerné et précise notamment la période d'essai, la durée du travail et les avantages éventuels.</p>

  <h2>Validation</h2>
  <p>Le document est validé électroniquement par chaque partie sur la plateforme ; la date et l'heure de chaque validation sont enregistrées ci-dessous.</p>

  @include('stages._validations', ['libelleEntreprise' => "Pour l'employeur", 'libellePersonne' => 'Le / la salarié(e)'])

  <p class="note">Récapitulatif proposé par la plateforme. Il ne remplace ni le contrat de travail ni la législation du pays concerné. Document généré le {{ now()->locale('fr')->isoFormat('D MMMM YYYY') }}.</p>
</body>
</html>
