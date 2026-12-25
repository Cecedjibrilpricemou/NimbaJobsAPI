{{-- Lot 7.2 : passeport de compétences, format A5 à imprimer --}}
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Passeport de compétences</title>
<style>
  @page { margin: 12mm 12mm 11mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.6pt; color: #12352b; line-height: 1.45; margin: 0; }
  .bandeau { border-bottom: 1.4pt solid #f2b705; padding-bottom: 5pt; margin-bottom: 9pt; font-size: 8pt; color: #4a5f57; }
  .bandeau strong { color: #12352b; font-size: 9pt; }
  table.entete { width: 100%; border-collapse: collapse; }
  table.entete td { vertical-align: top; }
  h1 { font-size: 16pt; margin: 0 0 2pt; color: #12352b; }
  .metier { font-size: 10pt; margin: 0 0 4pt; }
  .doux { color: #4a5f57; }
  .presentation { margin: 4pt 0 0; font-style: italic; }
  .qr { width: 33mm; text-align: center; font-size: 6.6pt; color: #4a5f57; }
  .qr img { display: block; margin: 0 auto 3pt; }
  h2 { font-size: 9.4pt; margin: 10pt 0 4pt; padding-bottom: 2pt; border-bottom: .5pt solid #d6e0da; }
  .experience { margin-bottom: 6pt; page-break-inside: avoid; }
  .experience .titre { font-weight: bold; }
  .badge { color: #2f7a20; font-size: 7.4pt; font-weight: bold; }
  .puces { margin-top: 4pt; }
  .puce { display: inline-block; border: .5pt solid #d6e0da; border-radius: 6pt; padding: 1pt 5pt; margin: 0 3pt 3pt 0; font-size: 7.6pt; }
  .note { font-size: 6.8pt; color: #4a5f57; margin-top: 10pt; border-top: .5pt solid #d6e0da; padding-top: 4pt; }
</style>
</head>
<body>
  <div class="bandeau"><strong>NimbaJobs</strong> · Passeport de compétences</div>

  <table class="entete"><tr>
    <td>
      <h1>{{ $contenu['nom'] }}</h1>
      @if (!empty($contenu['metier']))
        <p class="metier">{{ $contenu['metier'] }}@if (!empty($contenu['annees_experience'])) <span class="doux">· {{ $contenu['annees_experience'] }} {{ $contenu['annees_experience'] > 1 ? 'ans' : 'an' }} d'expérience</span>@endif</p>
      @endif
      @php($infos = array_filter([$contenu['ville'] ?? null, !empty($contenu['disponibilite']) ? 'Disponibilité : ' . $contenu['disponibilite'] : null, $contenu['telephone'] ?? null]))
      @if ($infos)<p class="doux" style="margin:0">{{ implode(' · ', $infos) }}</p>@endif
      @if (!empty($contenu['presentation']))<p class="presentation">« {{ $contenu['presentation'] }} »</p>@endif
    </td>
    <td class="qr"><img src="{{ $qr }}" width="117" height="117" alt="QR code"><br>Scannez pour voir la version en ligne</td>
  </tr></table>

  @if (!empty($contenu['experiences']))
    <h2>Expériences vérifiées</h2>
    @php($mois = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'])
    @php($date = fn ($d) => $mois[(int) substr($d, 5, 2) - 1] . ' ' . substr($d, 0, 4))
    @foreach ($contenu['experiences'] as $e)
      <div class="experience">
        <span class="titre">{{ $e['titre'] }}</span> · {{ $e['structure'] }}
        @if ($e['debut'] || $e['fin'])<span class="doux"> · {{ $date($e['debut'] ?? $e['fin']) }}@if ($e['debut'] && $e['fin'] && substr($e['debut'], 0, 7) !== substr($e['fin'], 0, 7)) – {{ $date($e['fin']) }}@endif</span>@endif
        <br><span class="badge">✓ Vérifié par NimbaJobs</span>@if ($e['recommande']) <span class="doux">· Recommandé</span>@endif
        @if (!empty($e['code_attestation']))<span class="doux"> · Attestation {{ $e['code_attestation'] }}</span>@endif
        @if (!empty($e['competences']))<div class="puces">@foreach ($e['competences'] as $c)<span class="puce">{{ $c }}</span>@endforeach</div>@endif
      </div>
    @endforeach
  @endif

  @if (!empty($contenu['competences']))
    <h2>Compétences</h2>
    <div>@foreach ($contenu['competences'] as $c)<span class="puce">{{ $c }}</span>@endforeach</div>
  @endif

  @if (!empty($contenu['langues']))
    <h2>Langues</h2>
    <p style="margin:0">{{ collect($contenu['langues'])->map(fn ($l) => $l['langue'] . (!empty($l['niveau']) ? ' (' . $l['niveau'] . ')' : ''))->implode(', ') }}</p>
  @endif

  <p class="note">Les expériences « Vérifié par NimbaJobs » ont été confirmées par l'entreprise ou la personne qui a employé ce candidat. Version en ligne à jour : {{ $url }}</p>
</body>
</html>
