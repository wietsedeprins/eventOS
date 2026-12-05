{{-- Branded e-mail (BrandedMail). Every value is escaped; the colour is a validated #RRGGBB. --}}
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $brandName }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#18181b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:24px 0;">
<tr><td align="center">
<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;">
<tr><td style="border-top:4px solid {{ $primaryColor }};padding:24px 32px 8px;">
@if ($logoUrl)
<img src="{{ $logoUrl }}" alt="{{ $brandName }}" style="max-height:48px;max-width:200px;display:block;">
@else
<strong style="font-size:18px;">{{ $brandName }}</strong>
@endif
</td></tr>
<tr><td style="padding:8px 32px 24px;font-size:15px;line-height:1.6;">
@foreach ($lines as $line)
<p style="margin:0 0 16px;">{{ $line }}</p>
@endforeach
@if ($actionText && $actionUrl)
<p style="margin:24px 0;"><a href="{{ $actionUrl }}" style="display:inline-block;background:{{ $primaryColor }};color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:6px;font-weight:600;">{{ $actionText }}</a></p>
@endif
@foreach ($outro as $line)
<p style="margin:0 0 16px;color:#52525b;">{{ $line }}</p>
@endforeach
@if ($actionText && $actionUrl)
<p style="margin:16px 0 0;font-size:12px;color:#71717a;word-break:break-all;">Werkt de knop niet? Open dan deze link: {{ $actionUrl }}</p>
@endif
</td></tr>
<tr><td style="padding:16px 32px;background:#fafafa;font-size:12px;color:#71717a;line-height:1.5;">
@if ($footer)
<p style="margin:0 0 8px;white-space:pre-line;">{{ $footer }}</p>
@endif
<p style="margin:0;">Verzonden via {{ $poweredBy }}</p>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
