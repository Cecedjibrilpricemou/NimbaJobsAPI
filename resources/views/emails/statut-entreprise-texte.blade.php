Bonjour {{ $nomEntreprise }},

@if ($statut === 'valider')
Votre compte entreprise {{ $plateforme }} est activé.
Connectez-vous à votre espace professionnel : {{ $lienConnexion }}
(Conservez ce lien : c'est l'adresse de connexion de votre espace.)
@elseif ($statut === 'annuler')
Après vérification, votre demande d'inscription n'a pas été retenue.
@if ($motif)
Motif : {{ $motif }}
@endif
Vous pensez qu'il s'agit d'une erreur ? Répondez à cet email.
@else
Votre inscription est bien reçue. Notre équipe vérifie votre entreprise.
Vous recevrez un email avec votre lien de connexion dès l'activation du compte.
@endif
