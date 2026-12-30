<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>CV — {{ $nom }}</title>
<style>
  @page { margin: 0; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.4pt; color: #141822; line-height: 1.45; margin: 0; }
  table.page { width: 100%; border-collapse: collapse; }
  td.colonne { width: 33%; background: #073341; color: #e8f3f6; vertical-align: top; padding: 18mm 7mm 12mm 9mm; }
  td.principal { vertical-align: top; padding: 18mm 12mm 12mm 9mm; }
  /* La colonne foncée suit toute la hauteur de la première page */
  .fond { position: fixed; top: 0; left: 0; bottom: 0; width: 33%; background: #073341; z-index: -1; }
  h1 { font-size: 19pt; color: #ffffff; margin: 0 0 3pt; line-height: 1.15; }
  .titre { color: #81d86f; font-weight: bold; font-size: 10pt; margin-bottom: 12pt; }
  .contact div { font-size: 8.4pt; margin-bottom: 3pt; word-wrap: break-word; }
  td.colonne h2 { font-size: 9.6pt; color: #81d86f; text-transform: uppercase; letter-spacing: 1pt; margin: 12pt 0 5pt; }
  td.principal h2 { font-size: 11pt; color: #073341; text-transform: uppercase; letter-spacing: 1pt; margin: 0 0 6pt;
       border-bottom: 1.5pt solid #81d86f; padding-bottom: 2pt; }
  .section { margin-bottom: 11pt; }
  .bloc { margin-bottom: 8pt; page-break-inside: avoid; }
  table.ligne { width: 100%; border-collapse: collapse; }
  table.ligne td { vertical-align: top; padding: 0; }
  td.dates { text-align: right; white-space: nowrap; color: #4a5563; font-size: 8.4pt; width: 30%; }
  .poste { font-weight: bold; }
  .structure { color: #073341; }
  .lieu { color: #4a5563; }
  .texte { margin: 2pt 0 0; }
  .etiquette { display: inline-block; background: #0f4a5c; color: #e8f3f6; border-radius: 3pt; padding: 1pt 5pt; margin: 0 2pt 3pt 0; font-size: 8.2pt; }
  .petit { font-size: 8.6pt; margin-bottom: 3pt; }
  .lien { word-wrap: break-word; }
  /* Photo (candidat « Professionnel » qui l'a choisie) : en haut de la colonne */
  img.photo { width: 32mm; height: 32mm; border: 2pt solid #81d86f; margin-bottom: 9pt; }
</style>
</head>
<body>
  <div class="fond"></div>
  <table class="page"><tr>
    <td class="colonne">
      @if($photo)<img class="photo" src="{{ $photo }}" alt="">@endif
      <h1>{{ $nom }}</h1>
      @if($titre)<div class="titre">{{ $titre }}</div>@endif
      <div class="contact">
        <div>{{ $email }}</div>
        @if($telephone)<div>{{ $telephone }}</div>@endif
        @if($lieu)<div>{{ $lieu }}</div>@endif
      </div>
      @include('cv._colonne')
    </td>
    <td class="principal">
      @include('cv._sections')
    </td>
  </tr></table>
</body>
</html>
