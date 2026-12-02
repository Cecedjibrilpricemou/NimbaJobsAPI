{{-- Point 5 — convention de stage (entreprise et stagiaire). Compatible Dompdf : tableaux, pas de flex. --}}
@php
  $date = fn ($d) => $d ? $d->locale('fr')->isoFormat('D MMMM YYYY') : '…';
  $fin = $stage->date_fin;
  $jours = ($stage->date_debut && $fin) ? $stage->date_debut->diffInDays($fin) + 1 : null;
  $duree = $jours ? ($jours >= 28 ? str_replace('.', ',', (string) round($jours / 30.44, 1)) . ' mois environ' : $jours . ' jours') : '…';
  $montant = $stage->gratification ? number_format((float) $stage->gratification, 0, ',', ' ') . ' ' . $stage->devise : null;
  $validee = $stage->valide_entreprise_le && $stage->valide_etudiant_le;
  $entreprise = $stage->entreprise;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Convention de stage — {{ $stagiaire }}</title>
<style>
  @page { margin: 18mm 18mm 16mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.4pt; color: #141822; line-height: 1.5; margin: 0; }
  .projet { position: fixed; top: 38%; left: 0; right: 0; text-align: center; font-size: 70pt; color: #f1f4f6; font-weight: bold; transform: rotate(-30deg); z-index: -1; }
  h1 { font-size: 17pt; color: #073341; text-align: center; margin: 0 0 2pt; letter-spacing: .5pt; }
  .sous-titre { text-align: center; color: #4a5563; margin: 0 0 14pt; }
  table.parties { width: 100%; border-collapse: collapse; margin-bottom: 12pt; }
  table.parties td { width: 50%; vertical-align: top; border: .6pt solid #cfdde2; padding: 8pt 10pt; }
  .partie { font-size: 8pt; text-transform: uppercase; letter-spacing: 1pt; color: #3a7a2c; font-weight: bold; margin-bottom: 3pt; }
  .nom { font-size: 11pt; font-weight: bold; color: #073341; }
  h2 { font-size: 10pt; color: #073341; margin: 11pt 0 3pt; }
  p { margin: 0 0 5pt; text-align: justify; }
  table.infos { width: 100%; border-collapse: collapse; margin: 4pt 0 6pt; }
  table.infos td { padding: 3pt 6pt; border-bottom: .5pt solid #e3eef1; vertical-align: top; }
  table.infos td.l { width: 32%; color: #4a5563; }
  table.signatures { width: 100%; border-collapse: collapse; margin-top: 14pt; page-break-inside: avoid; }
  table.signatures td { width: 50%; vertical-align: top; border: .6pt solid #cfdde2; padding: 9pt 10pt; }
  .ok { color: #24521a; font-weight: bold; }
  .attente { color: #8a6500; }
  .note { font-size: 7.6pt; color: #6b7785; margin-top: 12pt; border-top: .5pt solid #e3eef1; padding-top: 5pt; }
</style>
</head>
<body>
  @unless($validee)<div class="projet">PROJET</div>@endunless

  <h1>CONVENTION DE STAGE</h1>
  <p class="sous-titre">{{ $stage->offre->titre }} · {{ $stage->offre->type === 'alternance' ? 'Alternance' : 'Stage' }} · Dossier n° {{ $stage->id }}</p>

  <table class="parties"><tr>
    <td>
      <div class="partie">L'entreprise d'accueil</div>
      <div class="nom">{{ $entreprise->nom_entreprise }}</div>
      @if($entreprise->localisation)<div>{{ $entreprise->localisation }}</div>@endif
      @if($entreprise->secteur_activite)<div>Secteur : {{ $entreprise->secteur_activite }}</div>@endif
      @if($entreprise->rccm)<div>RCCM : {{ $entreprise->rccm }}</div>@endif
    </td>
    <td>
      <div class="partie">Le / la stagiaire</div>
      <div class="nom">{{ $stagiaire }}</div>
      <div>{{ $stage->etudiant->email }}</div>
      @if($profil?->telephone)<div>{{ $profil->telephone }}</div>@endif
      @if($profil?->etablissement)<div>{{ $profil->etablissement }}@if($profil?->filiere) — {{ $profil->filiere }}@endif</div>@endif
    </td>
  </tr></table>

  <h2>Article 1 — Objet</h2>
  <p>La présente convention règle les relations entre l'entreprise d'accueil et le / la stagiaire pendant le stage décrit ci-dessous. Le stage a un but de formation : il permet au / à la stagiaire de mettre en pratique ses connaissances en milieu professionnel.</p>

  <h2>Article 2 — Dates, durée, lieu et horaires</h2>
  <table class="infos">
    <tr><td class="l">Période</td><td>du {{ $date($stage->date_debut) }} au {{ $date($fin) }} ({{ $duree }})</td></tr>
    <tr><td class="l">Lieu</td><td>{{ $stage->lieu ?? '…' }}</td></tr>
    <tr><td class="l">Horaires</td><td>{{ $stage->horaires ?: 'Horaires de l’entreprise' }}</td></tr>
  </table>

  <h2>Article 3 — Missions</h2>
  <p>{!! nl2br(e($stage->missions ?? '…')) !!}</p>

  <h2>Article 4 — Encadrement</h2>
  <table class="infos">
    <tr><td class="l">Tuteur / tutrice</td><td>{{ $stage->tuteur_nom ?? '…' }}@if($stage->tuteur_fonction), {{ $stage->tuteur_fonction }}@endif</td></tr>
    <tr><td class="l">Contact</td><td>{{ $stage->tuteur_email ?? '…' }}@if($stage->tuteur_telephone) · {{ $stage->tuteur_telephone }}@endif</td></tr>
  </table>
  <p>Le tuteur accueille le / la stagiaire, organise ses activités, suit sa progression (notamment par les points d'étape tenus sur la plateforme) et réalise l'évaluation de fin de stage.</p>

  <h2>Article 5 — Gratification</h2>
  <p>{{ $montant ? "Le / la stagiaire perçoit une gratification de {$montant} par mois, selon les modalités de l'entreprise." : "Aucune gratification n'est prévue, sauf disposition contraire de la législation applicable." }}</p>

  <h2>Article 6 — Engagements du / de la stagiaire</h2>
  <p>Le / la stagiaire respecte le règlement intérieur, les horaires et les consignes de sécurité de l'entreprise. Il / elle garde confidentielles les informations dont il / elle a connaissance pendant le stage, y compris après celui-ci.</p>

  <h2>Article 7 — Engagements de l'entreprise</h2>
  <p>L'entreprise confie au / à la stagiaire des missions conformes à l'article 3, assure son encadrement et sa sécurité, et lui remet en fin de stage une attestation précisant la durée du stage.</p>

  <h2>Article 8 — Absence et interruption</h2>
  <p>Toute absence est signalée au tuteur. Chaque partie peut mettre fin au stage avant son terme pour un motif sérieux, après en avoir informé l'autre ; l'interruption est enregistrée sur la plateforme avec son motif.</p>

  <h2>Article 9 — Validation</h2>
  <p>La convention est validée électroniquement par chaque partie sur la plateforme ; la date et l'heure de chaque validation sont enregistrées ci-dessous.</p>

  <table class="signatures"><tr>
    <td>
      <div class="partie">Pour l'entreprise</div>
      @if($stage->valide_entreprise_le)
        <div class="ok">✔ Validée par {{ $stage->valide_entreprise_par }}</div>
        <div>le {{ $stage->valide_entreprise_le->timezone(config('app.timezone'))->locale('fr')->isoFormat('D MMMM YYYY [à] HH:mm') }}</div>
      @else
        <div class="attente">En attente de validation</div>
      @endif
    </td>
    <td>
      <div class="partie">Le / la stagiaire</div>
      @if($stage->valide_etudiant_le)
        <div class="ok">✔ Validée par {{ $stagiaire }}</div>
        <div>le {{ $stage->valide_etudiant_le->timezone(config('app.timezone'))->locale('fr')->isoFormat('D MMMM YYYY [à] HH:mm') }}</div>
      @else
        <div class="attente">En attente de validation</div>
      @endif
    </td>
  </tr></table>

  <p class="note">Modèle de convention proposé par la plateforme. Il ne remplace pas la législation du travail du pays où se déroule le stage : en cas de différence, la loi locale s'applique. Document généré le {{ now()->locale('fr')->isoFormat('D MMMM YYYY') }}.</p>
</body>
</html>
