<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>CV — {{ $nom }}</title>
{{-- Lot 11.2 : modèle « Élégant », compris dans Plus --}}
<style>
  @page { margin: 18mm 18mm 15mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.4pt; color: #1d2230; line-height: 1.5; margin: 0; }
  .entete { text-align: center; padding-bottom: 9pt; margin-bottom: 12pt; border-bottom: .8pt solid #b8892b; }
  h1 { font-family: 'DejaVu Serif', serif; font-size: 22pt; font-weight: normal; color: #1d2230; margin: 0; letter-spacing: .6pt; }
  .titre { font-family: 'DejaVu Serif', serif; font-style: italic; font-size: 11pt; color: #8a6418; margin: 3pt 0 6pt; }
  .contact { font-size: 8.4pt; color: #545b6b; }
  .contact span { margin: 0 6pt; }
  h2 { font-family: 'DejaVu Serif', serif; font-size: 11pt; font-weight: normal; color: #8a6418; margin: 0 0 6pt;
       letter-spacing: .4pt; padding-bottom: 2pt; border-bottom: .4pt solid #e4d6b8; }
  .section { margin-bottom: 11pt; }
  .bloc { margin-bottom: 8pt; page-break-inside: avoid; }
  table.ligne { width: 100%; border-collapse: collapse; }
  table.ligne td { vertical-align: top; padding: 0; }
  td.dates { text-align: right; white-space: nowrap; color: #545b6b; font-size: 8.4pt; width: 30%; font-style: italic; }
  .poste { font-weight: bold; }
  .structure { color: #1d2230; }
  .lieu { color: #545b6b; }
  .texte { margin: 2pt 0 0; }
  .etiquette { display: inline-block; border: .5pt solid #d6c08f; color: #5c4410; border-radius: 8pt; padding: 0 6pt; margin: 0 2pt 3pt 0; font-size: 8.4pt; }
  .petit { font-size: 8.8pt; margin-bottom: 2pt; }
  table.bas { width: 100%; border-collapse: collapse; }
  table.bas td { vertical-align: top; width: 50%; padding-right: 12pt; }
  /* Photo (candidat « Professionnel » qui l'a choisie) : ronde, au-dessus du nom */
  img.photo { width: 26mm; height: 26mm; border-radius: 13mm; border: .8pt solid #b8892b; margin-bottom: 6pt; }
</style>
</head>
<body>
  <div class="entete">
    @if($photo)<img class="photo" src="{{ $photo }}" alt="">@endif
    <h1>{{ $nom }}</h1>
    @if($titre)<div class="titre">{{ $titre }}</div>@endif
    <div class="contact">
      <span>{{ $email }}</span>
      @if($telephone)<span>{{ $telephone }}</span>@endif
      @if($lieu)<span>{{ $lieu }}</span>@endif
    </div>
  </div>

  @include('cv._sections')

  <table class="bas"><tr>
    <td>@include('cv._colonne', ['langues' => [], 'liens' => [], 'disponibilite' => null])</td>
    <td>@include('cv._colonne', ['competences' => []])</td>
  </tr></table>
</body>
</html>
