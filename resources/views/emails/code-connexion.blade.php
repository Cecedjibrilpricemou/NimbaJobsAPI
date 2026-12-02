<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Code de connexion</title></head>
<body style="margin:0;padding:0;background:#f5fdff;font-family:Arial,Helvetica,sans-serif;color:#141822;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5fdff;padding:32px 12px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e3eef1;">
        <tr><td style="background:#073341;padding:22px 28px;color:#f5fdff;font-size:20px;font-weight:bold;">
          <span style="color:#81d86f;">&#9679;</span> {{ $plateforme }}
        </td></tr>
        <tr><td style="padding:28px;">
          @php($reinit = ($motif ?? 'connexion') === 'reinitialisation')
          <p style="margin:0 0 8px;font-size:18px;font-weight:bold;">{{ $reinit ? 'Réinitialisation de votre mot de passe' : 'Votre code de connexion' }}</p>
          <p style="margin:0 0 22px;font-size:15px;line-height:1.5;color:#5c6b78;">
            {{ $reinit ? 'Saisissez ce code pour choisir un nouveau mot de passe.' : 'Saisissez ce code sur la page de connexion pour accéder à votre espace.' }}
          </p>
          <div style="text-align:center;margin:0 0 22px;">
            <span style="display:inline-block;padding:14px 26px;border-radius:12px;background:#f5fdff;border:2px solid #81d86f;font-size:32px;letter-spacing:10px;font-weight:bold;color:#073341;font-family:'Courier New',monospace;">{{ $code }}</span>
          </div>
          <p style="margin:0 0 6px;font-size:14px;color:#5c6b78;">Ce code expire dans <strong>{{ $minutes }} minutes</strong>.</p>
          <p style="margin:0;font-size:14px;color:#5c6b78;">@if ($reinit) Vous n'avez pas demandé à changer de mot de passe ? Ignorez cet email : votre mot de passe actuel reste valable. @else Vous n'êtes pas à l'origine de cette connexion ? Ignorez cet email et changez votre mot de passe : quelqu'un connaît peut-être votre mot de passe actuel. @endif</p>
        </td></tr>
        <tr><td style="padding:16px 28px;background:#f5fdff;font-size:12px;color:#8797a7;">
          Ne communiquez jamais ce code, même à un membre de l'équipe {{ $plateforme }}.
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
