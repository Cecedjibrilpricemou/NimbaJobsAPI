Bonjour {{ $nomEntreprise }},

@if ($statut === 'valider')
Votre compte entreprise {{ $plateforme }} est activé.
Connectez-vous à votre espace professionnel : {{ $lienConnexion }}
(Conservez ce lien : c'est l'adresse de connexion de votre espace.)
@elseif ($statut === 'a_completer')
Votre dossier est à compléter avant l'activation de votre compte :
@foreach ($aCorriger as $ligne)
- {{ $ligne }}
@endforeach
@if ($motif)
{{ $motif }}
@endif
Compléter mon dossier : {{ $lienConnexion }}
(Lien personnel, valable 7 jours. Ne le transférez pas.)
@elseif ($statut === 'annuler')
Après vérification, votre demande d'inscription n'a pas été retenue.
@if ($motif)
Motif : {{ $motif }}
@endif
Si vous pensez qu'il s'agit d'une erreur, répondez à cet email.
@else
Votre dossier est bien reçu. Notre équipe vérifie votre entreprise, sous 48 h.
Vous ne pouvez pas encore vous connecter : vous recevrez un email dès l'activation du compte.
@endif
