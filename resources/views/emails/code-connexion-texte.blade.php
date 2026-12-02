@if (($motif ?? 'connexion') === 'reinitialisation')
{{ $plateforme }} — code pour réinitialiser votre mot de passe : {{ $code }}

Ce code expire dans {{ $minutes }} minutes.
Vous n'avez rien demandé ? Ignorez cet email : votre mot de passe reste inchangé.
@else
{{ $plateforme }} — votre code de connexion : {{ $code }}

Ce code expire dans {{ $minutes }} minutes.
Vous n'êtes pas à l'origine de cette connexion ? Ignorez cet email et changez votre mot de passe.
@endif
Ne communiquez jamais ce code.
