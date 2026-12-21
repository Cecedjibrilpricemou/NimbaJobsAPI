{{ $salutation }},

{{ $titre }}

@foreach ($lignes as $ligne)
{{ $ligne }}

@endforeach
@if ($encadre)
{{ $encadre }}

@endif
@if ($libelleBouton && $lien)
{{ $libelleBouton }} : {{ $lien }}

@endif
--
{{ $plateforme }} : on ne paie jamais pour postuler.
