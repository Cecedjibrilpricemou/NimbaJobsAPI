<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $plateforme }}</title></head>
<body style="margin:0;padding:0;background:#f5fdff;font-family:Arial,Helvetica,sans-serif;color:#141822;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5fdff;padding:32px 12px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e3eef1;">
        <tr><td style="background:#073341;padding:22px 28px;color:#f5fdff;font-size:20px;font-weight:bold;">
          <span style="color:#81d86f;">&#9679;</span> {{ $plateforme }}
        </td></tr>
        <tr><td style="padding:28px;font-size:15px;line-height:1.6;color:#3a4651;">
          <p style="margin:0 0 6px;font-size:14px;color:#8797a7;">Bonjour {{ $prenom }},</p>
          <p style="margin:0 0 18px;font-size:19px;font-weight:bold;color:#141822;">
            {{ count($offres) > 1 ? count($offres) . ' nouvelles offres correspondent à votre profil' : 'Une nouvelle offre correspond à votre profil' }}
          </p>
          @foreach ($offres as $o)
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 12px;border:1px solid #e3eef1;border-radius:12px;">
              <tr><td style="padding:14px 16px;">
                <span style="display:inline-block;font-size:12px;font-weight:bold;color:#073341;background:#eef4f6;border-radius:6px;padding:2px 8px;">{{ $o['type'] }}</span>
                <p style="margin:6px 0 2px;font-size:16px;font-weight:bold;"><a href="{{ $o['lien'] }}" style="color:#141822;text-decoration:none;">{{ $o['titre'] }}</a></p>
                <p style="margin:0;font-size:13px;color:#8797a7;">{{ $o['entreprise'] }} · {{ $o['lieu'] }}</p>
                @if ($o['raisons'])<p style="margin:6px 0 0;font-size:13px;color:#3d9a2b;">&#10003; {{ $o['raisons'] }}</p>@endif
                <p style="margin:10px 0 0;"><a href="{{ $o['lien'] }}" style="color:#073341;font-weight:bold;font-size:14px;">Voir l'offre &rarr;</a></p>
              </td></tr>
            </table>
          @endforeach
          <p style="margin:18px 0 0;text-align:center;">
            <a href="{{ $lienToutesOffres }}" style="display:inline-block;padding:12px 24px;border-radius:12px;background:#073341;color:#f5fdff;font-weight:bold;text-decoration:none;">Voir toutes les offres</a>
          </p>
        </td></tr>
        <tr><td style="padding:16px 28px;background:#f5fdff;font-size:12px;color:#8797a7;line-height:1.5;">
          Vous recevez cet email car les alertes d'offres sont activées sur votre compte (au plus un email par jour).
          <a href="{{ $lienDesinscription }}" style="color:#8797a7;">Ne plus recevoir ces alertes</a>.
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
