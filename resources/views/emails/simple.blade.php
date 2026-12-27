<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $plateforme }}</title></head>
<body style="margin:0;padding:0;background:#f5fdff;font-family:Arial,Helvetica,sans-serif;color:#141822;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5fdff;padding:32px 12px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e3eef1;">
        <tr><td style="background:#073341;padding:22px 28px;color:#f5fdff;font-size:20px;font-weight:bold;">
          <span style="color:#81d86f;">&#9679;</span> {{ $plateforme }} <span style="font-size:13px;font-weight:normal;color:#9fb6bf;">· {{ $rubrique }}</span>
        </td></tr>
        <tr><td style="padding:28px;font-size:15px;line-height:1.6;color:#3a4651;">
          <p style="margin:0 0 6px;font-size:14px;color:#8797a7;">{{ $salutation }},</p>
          <p style="margin:0 0 14px;font-size:19px;font-weight:bold;color:#141822;">{{ $titre }}</p>
          @foreach ($lignes as $ligne)
            <p style="margin:0 0 12px;">{{ $ligne }}</p>
          @endforeach
          @if ($encadre)
            <div style="margin:16px 0 0;padding:12px 16px;border-left:3px solid #e4ab00;background:#fdf8ea;border-radius:8px;white-space:pre-line;">{{ $encadre }}</div>
          @endif
          @if ($libelleBouton && $lien)
            <p style="margin:22px 0 0;text-align:center;">
              <a href="{{ $lien }}" style="display:inline-block;padding:14px 28px;border-radius:12px;background:#073341;color:#f5fdff;font-weight:bold;text-decoration:none;">{{ $libelleBouton }}</a>
            </p>
          @endif
        </td></tr>
        <tr><td style="padding:16px 28px;background:#f5fdff;font-size:12px;color:#8797a7;">
          {{ $plateforme }} : on ne paie jamais pour postuler.
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
