{{-- Point 5 — attestation de stage avec code de vérification public --}}
@php
  $date = fn ($d) => $d ? $d->locale('fr')->isoFormat('D MMMM YYYY') : '…';
  $fin = $stage->date_fin_effective ?? $stage->date_fin;
  $jours = ($stage->date_debut && $fin) ? $stage->date_debut->diffInDays($fin) + 1 : null;
  $duree = $jours ? ($jours >= 28 ? str_replace('.', ',', (string) round($jours / 30.44, 1)) . ' mois environ' : $jours . ' jours') : null;
  $code = \App\Models\Stage::formaterCode($stage->attestation_code);
  $entreprise = $stage->entreprise;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Attestation de stage — {{ $stagiaire }}</title>
<style>
  @page { margin: 24mm 22mm 20mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5pt; color: #141822; line-height: 1.65; margin: 0; }
  .bandeau { border-bottom: 2.5pt solid #073341; padding-bottom: 8pt; margin-bottom: 26pt; }
  .entreprise { font-size: 14pt; font-weight: bold; color: #073341; }
  .lieu { color: #4a5563; font-size: 9pt; }
  h1 { font-size: 20pt; color: #073341; text-align: center; letter-spacing: 1.5pt; margin: 0 0 26pt; }
  p { margin: 0 0 12pt; text-align: justify; }
  .fort { font-weight: bold; }
  .missions { margin: 4pt 0 16pt 14pt; padding-left: 10pt; border-left: 2pt solid #81d86f; color: #3a4651; font-size: 9.6pt; }
  table.signature { width: 100%; margin-top: 26pt; border-collapse: collapse; }
  table.signature td { vertical-align: top; }
  .verif { margin-top: 34pt; border: .8pt solid #cfdde2; border-radius: 4pt; padding: 9pt 12pt; font-size: 8.6pt; color: #3a4651; background: #f5fdff; }
  .code { font-size: 12pt; font-weight: bold; color: #073341; letter-spacing: 1.5pt; }
</style>
</head>
<body>
  <div class="bandeau">
    <div class="entreprise">{{ $entreprise->nom_entreprise }}</div>
    @if($entreprise->localisation)<div class="lieu">{{ $entreprise->localisation }}</div>@endif
  </div>

  <h1>ATTESTATION DE {{ $stage->offre->type === 'alternance' ? 'FIN D’ALTERNANCE' : 'STAGE' }}</h1>

  <p>Je soussigné(e), <span class="fort">{{ $stage->valide_entreprise_par ?: $stage->tuteur_nom }}</span>, pour le compte de
    <span class="fort">{{ $entreprise->nom_entreprise }}</span>, atteste que</p>

  <p style="text-align:center;font-size:13pt;" class="fort">{{ $stagiaire }}</p>

  <p>a effectué un {{ $stage->offre->type === 'alternance' ? 'contrat en alternance' : 'stage' }} au sein de notre structure
    du <span class="fort">{{ $date($stage->date_debut) }}</span> au <span class="fort">{{ $date($fin) }}</span>@if($duree) ({{ $duree }})@endif,
    en qualité de <span class="fort">{{ $stage->offre->titre }}</span>@if($stage->lieu), à {{ $stage->lieu }}@endif.</p>

  @if($stage->missions)
  <p>Missions confiées :</p>
  <div class="missions">{!! nl2br(e(\Illuminate\Support\Str::limit($stage->missions, 900))) !!}</div>
  @endif

  <p>Cette attestation est délivrée pour servir et valoir ce que de droit.</p>

  <table class="signature"><tr>
    <td></td>
    <td style="width:52%;">
      Fait le {{ $date($stage->evalue_le) }}<br>
      Pour {{ $entreprise->nom_entreprise }},<br>
      <span class="fort">{{ $stage->valide_entreprise_par ?: $stage->tuteur_nom }}</span>
      @if($stage->tuteur_nom && $stage->valide_entreprise_par !== $stage->tuteur_nom)<br>Tuteur : {{ $stage->tuteur_nom }}@if($stage->tuteur_fonction), {{ $stage->tuteur_fonction }}@endif @endif
    </td>
  </tr></table>

  <div class="verif">
    <div>Code de vérification : <span class="code">{{ $code }}</span></div>
    <div>Authenticité vérifiable en ligne : {{ $urlVerification }}</div>
    <div>Attestation émise via la plateforme après validation de la convention et évaluation du stage par l'entreprise.</div>
  </div>
</body>
</html>
