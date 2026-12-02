{{-- Bloc des deux validations électroniques (convention, embauche, mission) --}}
<table class="signatures"><tr>
  <td>
    <div class="partie">{{ $libelleEntreprise }}</div>
    @if($stage->valide_entreprise_le)
      <div class="ok">✔ Validée par {{ $stage->valide_entreprise_par }}</div>
      <div>le {{ $stage->valide_entreprise_le->timezone(config('app.timezone'))->locale('fr')->isoFormat('D MMMM YYYY [à] HH:mm') }}</div>
    @else
      <div class="attente">En attente de validation</div>
    @endif
  </td>
  <td>
    <div class="partie">{{ $libellePersonne }}</div>
    @if($stage->valide_etudiant_le)
      <div class="ok">✔ Validée par {{ $stagiaire }}</div>
      <div>le {{ $stage->valide_etudiant_le->timezone(config('app.timezone'))->locale('fr')->isoFormat('D MMMM YYYY [à] HH:mm') }}</div>
    @else
      <div class="attente">En attente de validation</div>
    @endif
  </td>
</tr></table>
