<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>CV — {{ $nom }}</title>
<style>
  @page { margin: 16mm 16mm 14mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.6pt; color: #141822; line-height: 1.45; margin: 0; }
  .entete { border-bottom: 2.5pt solid #073341; padding-bottom: 8pt; margin-bottom: 10pt; }
  h1 { font-size: 21pt; color: #073341; margin: 0; letter-spacing: .3pt; }
  .titre { font-size: 11pt; color: #3a7a2c; margin: 2pt 0 5pt; font-weight: bold; }
  .contact { font-size: 8.6pt; color: #4a5563; }
  .contact span { margin-right: 10pt; }
  h2 { font-size: 10.5pt; color: #073341; text-transform: uppercase; letter-spacing: 1pt; margin: 0 0 5pt;
       border-bottom: .6pt solid #cfdde2; padding-bottom: 2pt; }
  .section { margin-bottom: 10pt; }
  .bloc { margin-bottom: 7pt; page-break-inside: avoid; }
  table.ligne { width: 100%; border-collapse: collapse; }
  table.ligne td { vertical-align: top; padding: 0; }
  td.dates { text-align: right; white-space: nowrap; color: #4a5563; font-size: 8.6pt; width: 32%; }
  .poste { font-weight: bold; }
  .structure { color: #073341; }
  .lieu { color: #4a5563; }
  .texte { margin: 2pt 0 0; }
  .etiquette { display: inline-block; background: #eef7ec; color: #24521a; border-radius: 3pt; padding: 1pt 5pt; margin: 0 2pt 3pt 0; font-size: 8.6pt; }
  .petit { font-size: 9pt; margin-bottom: 2pt; }
  table.bas { width: 100%; border-collapse: collapse; }
  table.bas td { vertical-align: top; width: 50%; padding-right: 12pt; }
  /* Photo (candidat « Professionnel » qui l'a choisie) : en haut à droite */
  table.entete-photo { width: 100%; border-collapse: collapse; }
  table.entete-photo td { vertical-align: top; padding: 0; }
  td.case-photo { width: 27mm; text-align: right; }
  img.photo { width: 25mm; height: 25mm; border: .8pt solid #cfdde2; }
</style>
</head>
<body>
  <div class="entete">
    <table class="entete-photo"><tr><td>
    <h1>{{ $nom }}</h1>
    @if($titre)<div class="titre">{{ $titre }}</div>@endif
    <div class="contact">
      <span>{{ $email }}</span>
      @if($telephone)<span>{{ $telephone }}</span>@endif
      @if($lieu)<span>{{ $lieu }}</span>@endif
    </div>
    </td>
    @if($photo)<td class="case-photo"><img class="photo" src="{{ $photo }}" alt=""></td>@endif
    </tr></table>
  </div>

  @include('cv._sections')

  <table class="bas"><tr>
    <td>@include('cv._colonne', ['langues' => [], 'liens' => [], 'disponibilite' => null])</td>
    <td>@include('cv._colonne', ['competences' => []])</td>
  </tr></table>
</body>
</html>
