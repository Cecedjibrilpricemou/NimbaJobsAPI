{{-- Point 4 — sections communes aux deux modèles de CV (compatibles Dompdf : pas de flex ni de grid) --}}
@php($mois = fn ($v) => \App\Support\ContenuCv::mois($v))

@if($presentation)
<div class="section">
  <h2>Profil</h2>
  <p class="texte">{!! nl2br(e($presentation)) !!}</p>
</div>
@endif

@if(count($experiences))
<div class="section">
  <h2>Expériences</h2>
  @foreach($experiences as $e)
  <div class="bloc">
    <table class="ligne"><tr>
      <td><span class="poste">{{ $e['poste'] }}</span> — <span class="structure">{{ $e['structure'] }}</span>@if(!empty($e['lieu']))<span class="lieu">, {{ $e['lieu'] }}</span>@endif</td>
      <td class="dates">{{ $mois($e['debut']) }} – {{ !empty($e['en_cours']) ? "aujourd'hui" : ($mois($e['fin'] ?? null) ?: '…') }}</td>
    </tr></table>
    @if(!empty($e['description']))<p class="texte">{!! nl2br(e($e['description'])) !!}</p>@endif
  </div>
  @endforeach
</div>
@endif

@if(count($formations))
<div class="section">
  <h2>Formation</h2>
  @foreach($formations as $f)
  <div class="bloc">
    <table class="ligne"><tr>
      <td><span class="poste">{{ $f['diplome'] }}</span> — <span class="structure">{{ $f['etablissement'] }}</span></td>
      <td class="dates">{{ implode(' – ', array_filter([$f['debut'] ?? null, $f['fin'] ?? null])) }}</td>
    </tr></table>
    @if(!empty($f['details']))<p class="texte">{{ $f['details'] }}</p>@endif
  </div>
  @endforeach
</div>
@endif
