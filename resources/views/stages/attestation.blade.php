{{-- Points 5 et 5 bis — attestation de stage, certificat de travail ou attestation de mission, avec code de vérification public --}}
@php
  $date = fn ($d) => $d ? $d->locale('fr')->isoFormat('D MMMM YYYY') : '…';
  $fin = $stage->date_fin_effective ?? $stage->date_fin;
  $jours = ($stage->date_debut && $fin) ? $stage->date_debut->diffInDays($fin) + 1 : null;
  $duree = $jours ? ($jours >= 28 ? str_replace('.', ',', (string) round($jours / 30.44, 1)) . ' mois environ' : $jours . ' jours') : null;
  $code = \App\Models\Stage::formaterCode($stage->attestation_code);
  $entreprise = $stage->entreprise;
  $nature = $stage->natureOuStage();
  $titre = match ($nature) {
    'emploi' => 'CERTIFICAT DE TRAVAIL',
    'mission' => 'ATTESTATION DE MISSION',
    default => $stage->offre->type === 'alternance' ? 'ATTESTATION DE FIN D’ALTERNANCE' : 'ATTESTATION DE STAGE',
  };
  $signataire = $stage->valide_entreprise_par ?: $stage->tuteur_nom;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>{{ ucfirst(mb_strtolower($titre)) }} — {{ $stagiaire }}</title>
<style>
  @page { margin: 24mm 22mm 20mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5pt; color: #141822; line-height: 1.65; margin: 0; }
  .bandeau { border-bottom: 2.5pt solid #073341; padding-bottom: 8pt; margin-bottom: 26pt; }
  .entreprise { font-size: 14pt; font-weight: bold; color: #073341; }
  .lieu { color: #4a5563; font-size: 9pt; }
  h1 { font-size: 19pt; color: #073341; text-align: center; letter-spacing: 1.5pt; margin: 0 0 26pt; }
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

  <h1>{{ $titre }}</h1>

  <p>Je soussigné(e), <span class="fort">{{ $signataire }}</span>, pour le compte de
    <span class="fort">{{ $entreprise->nom_entreprise }}</span>, {{ $nature === 'emploi' ? 'certifie' : 'atteste' }} que</p>

  <p style="text-align:center;font-size:13pt;" class="fort">{{ $stagiaire }}</p>

  @if($nature === 'emploi')
    <p>a été employé(e) au sein de notre entreprise du <span class="fort">{{ $date($stage->date_debut) }}</span>
      au <span class="fort">{{ $date($fin) }}</span>@if($duree) ({{ $duree }})@endif, en qualité de
      <span class="fort">{{ $stage->offre->titre }}</span>@if($stage->type_contrat), dans le cadre d'un contrat {{ $stage->type_contrat }}@endif.</p>
    <p>{{ $stagiaire }} quitte l'entreprise libre de tout engagement à son égard.</p>
  @elseif($nature === 'mission')
    <p>a réalisé pour notre compte, en qualité de prestataire indépendant(e), la mission
      <span class="fort">« {{ $stage->offre->titre }} »</span>, du <span class="fort">{{ $date($stage->date_debut) }}</span>
      au <span class="fort">{{ $date($fin) }}</span>.</p>
  @else
    <p>a effectué un {{ $stage->offre->type === 'alternance' ? 'contrat en alternance' : 'stage' }} au sein de notre structure
      du <span class="fort">{{ $date($stage->date_debut) }}</span> au <span class="fort">{{ $date($fin) }}</span>@if($duree) ({{ $duree }})@endif,
      en qualité de <span class="fort">{{ $stage->offre->titre }}</span>@if($stage->lieu), à {{ $stage->lieu }}@endif.</p>
  @endif

  @if($stage->missions)
  <p>{{ $nature === 'mission' ? 'Mission et livrables :' : ($nature === 'emploi' ? 'Fonctions exercées :' : 'Missions confiées :') }}</p>
  <div class="missions">{!! nl2br(e(\Illuminate\Support\Str::limit($stage->missions, 900))) !!}</div>
  @endif

  <p>{{ $nature === 'emploi' ? 'Ce certificat est délivré' : 'Cette attestation est délivrée' }} pour servir et valoir ce que de droit.</p>

  <table class="signature"><tr>
    <td></td>
    <td style="width:52%;">
      Fait le {{ $date($stage->evalue_le) }}<br>
      Pour {{ $entreprise->nom_entreprise }},<br>
      <span class="fort">{{ $signataire }}</span>
      @if($nature === 'stage' && $stage->tuteur_nom && $stage->valide_entreprise_par !== $stage->tuteur_nom)<br>Tuteur : {{ $stage->tuteur_nom }}@if($stage->tuteur_fonction), {{ $stage->tuteur_fonction }}@endif @endif
    </td>
  </tr></table>

  <div class="verif">
    <div>Code de vérification : <span class="code">{{ $code }}</span></div>
    <div>Authenticité vérifiable en ligne : {{ $urlVerification }}</div>
    <div>Document émis via la plateforme après validation des deux parties et clôture par l'entreprise.</div>
  </div>
</body>
</html>
