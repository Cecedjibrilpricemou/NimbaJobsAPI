{{-- Point 4 — compétences, langues, liens (colonne du modèle moderne, bas du modèle classique) --}}
@if(count($competences))
<div class="section">
  <h2>Compétences</h2>
  @foreach($competences as $c)<span class="etiquette">{{ $c }}</span> @endforeach
</div>
@endif

@if(count($langues))
<div class="section">
  <h2>Langues</h2>
  @foreach($langues as $l)
  <div class="petit"><strong>{{ $l['langue'] }}</strong> : {{ $l['niveau'] }}</div>
  @endforeach
</div>
@endif

@if(count($liens))
<div class="section">
  <h2>Liens</h2>
  @foreach(['linkedin' => 'LinkedIn', 'github' => 'GitHub', 'portfolio' => 'Portfolio'] as $cle => $nom)
    @if(!empty($liens[$cle]))<div class="petit lien"><strong>{{ $nom }}</strong> : {{ preg_replace('#^https?://(www\.)?#', '', $liens[$cle]) }}</div>@endif
  @endforeach
</div>
@endif

@if($disponibilite)
<div class="section">
  <h2>Disponibilité</h2>
  <div class="petit">{{ $disponibilite }}</div>
</div>
@endif
