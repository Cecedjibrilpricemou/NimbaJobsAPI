<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $plateforme }}</title></head>
<body style="margin:0;padding:0;background:#f5fdff;font-family:Arial,Helvetica,sans-serif;color:#141822;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5fdff;padding:32px 12px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e3eef1;">
        <tr><td style="background:#073341;padding:22px 28px;color:#f5fdff;font-size:20px;font-weight:bold;">
          <span style="color:#81d86f;">&#9679;</span> {{ $plateforme }} <span style="font-size:13px;font-weight:normal;color:#9fb6bf;">· Espace professionnel</span>
        </td></tr>
        <tr><td style="padding:28px;font-size:15px;line-height:1.6;color:#3a4651;">
          <p style="margin:0 0 6px;font-size:14px;color:#8797a7;">Bonjour {{ $nomEntreprise }},</p>

          @if ($statut === 'valider')
            <p style="margin:0 0 14px;font-size:19px;font-weight:bold;color:#141822;">Votre compte est activé 🎉</p>
            <p style="margin:0 0 22px;">Notre équipe a vérifié votre entreprise. Vous pouvez dès maintenant vous connecter à votre espace professionnel pour publier vos offres et recevoir des candidatures.</p>
            <p style="margin:0 0 22px;text-align:center;">
              <a href="{{ $lienConnexion }}" style="display:inline-block;padding:14px 28px;border-radius:12px;background:#073341;color:#f5fdff;font-weight:bold;text-decoration:none;">Se connecter à l'espace professionnel</a>
            </p>
            <p style="margin:0 0 6px;font-size:13px;color:#8797a7;">Conservez ce lien : c'est l'adresse de connexion de votre espace.</p>
            <p style="margin:0;font-size:13px;word-break:break-all;"><a href="{{ $lienConnexion }}" style="color:#073341;">{{ $lienConnexion }}</a></p>
          @elseif ($statut === 'a_completer')
            <p style="margin:0 0 14px;font-size:19px;font-weight:bold;color:#141822;">Votre dossier est à compléter</p>
            <p style="margin:0 0 14px;">Notre équipe a examiné votre dossier. Quelques éléments sont à corriger avant l'activation de votre compte :</p>
            @if (count($aCorriger))
              <ul style="margin:0 0 14px;padding-left:20px;">
                @foreach ($aCorriger as $ligne)<li style="margin-bottom:6px;">{{ $ligne }}</li>@endforeach
              </ul>
            @endif
            @if ($motif)
              <div style="margin:0 0 16px;padding:12px 16px;border-left:3px solid #e4ab00;background:#fdf8ea;border-radius:8px;">{{ $motif }}</div>
            @endif
            <p style="margin:0 0 22px;text-align:center;">
              <a href="{{ $lienConnexion }}" style="display:inline-block;padding:14px 28px;border-radius:12px;background:#073341;color:#f5fdff;font-weight:bold;text-decoration:none;">Compléter mon dossier</a>
            </p>
          @elseif ($statut === 'annuler')
            <p style="margin:0 0 14px;font-size:19px;font-weight:bold;color:#141822;">Votre demande n'a pas été retenue</p>
            <p style="margin:0 0 16px;">Après vérification, nous ne pouvons pas activer votre compte entreprise pour le moment.</p>
            @if ($motif)
              <div style="margin:0 0 16px;padding:12px 16px;border-left:3px solid #dc3545;background:#fdf3f4;border-radius:8px;">
                <strong style="display:block;font-size:13px;color:#9b1c2a;margin-bottom:4px;">Motif</strong>{{ $motif }}
              </div>
            @endif
            <p style="margin:0 0 16px;">Vous pouvez corriger votre dossier et le soumettre à nouveau depuis votre espace professionnel.</p>
            <p style="margin:0;text-align:center;"><a href="{{ $lienConnexion }}" style="color:#073341;font-weight:bold;">Accéder à mon dossier</a></p>
          @else
            <p style="margin:0 0 14px;font-size:19px;font-weight:bold;color:#141822;">Dossier bien reçu</p>
            <p style="margin:0 0 16px;">Merci : votre dossier est complet. Pour garantir des offres fiables aux candidats, notre équipe vérifie chaque entreprise (RCCM, NIF, responsable) avant d'activer son compte.</p>
            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 16px;font-size:14px;">
              <tr><td style="padding:4px 10px 4px 0;color:#3d9a2b;">&#10003;</td><td>Dossier et pièces reçus</td></tr>
              <tr><td style="padding:4px 10px 4px 0;color:#e4ab00;">&#9679;</td><td><strong>Vérification en cours</strong></td></tr>
              <tr><td style="padding:4px 10px 4px 0;color:#b8c4cc;">&#9675;</td><td>Activation : vous recevrez un email avec votre lien de connexion</td></tr>
            </table>
            <p style="margin:0;">Aucune action n'est nécessaire de votre part pour l'instant.</p>
          @endif
        </td></tr>
        <tr><td style="padding:16px 28px;background:#f5fdff;font-size:12px;color:#8797a7;">
          Cet email vous a été envoyé suite à l'inscription de votre entreprise sur {{ $plateforme }}.
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
