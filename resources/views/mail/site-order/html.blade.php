{{-- Mails of the self-service sites (App\Mail\SiteOrderMail); frame of mail/mail-manager. --}}
@php
    $font = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Helvetica, Arial, sans-serif";
    $p = 'margin:0 0 16px; font-family:'.$font.'; font-size:16px; line-height:25px; color:#1d1d1f;';
@endphp
<!DOCTYPE html>
<html lang="tr" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $m['title'] }}</title>
    <style>
        :root { color-scheme: light dark; supported-color-schemes: light dark; }
        body { margin: 0 !important; padding: 0 !important; width: 100% !important; -webkit-text-size-adjust: 100%; }
        table { border-collapse: separate; border-spacing: 0; mso-table-lspace: 0; mso-table-rspace: 0; }
        @media only screen and (max-width: 600px) {
            .dm-page { padding: 16px 10px 8px !important; }
            .dm-card { padding: 28px 20px !important; }
            h1.dm-title { font-size: 24px !important; line-height: 30px !important; }
        }
        @media (prefers-color-scheme: dark) {
            .dm-body, .dm-page { background-color: #000000 !important; }
            .dm-card { background-color: #1c1c1e !important; border-color: #2c2c2e !important; }
            .dm-text, .dm-title { color: #f5f5f7 !important; }
            .dm-muted { color: #a1a1a6 !important; }
            .dm-link { color: #2997ff !important; }
            .dm-btn-td, .dm-btn-a { background-color: #f5f5f7 !important; }
            .dm-btn-a { color: #1d1d1f !important; border-color: #f5f5f7 !important; }
        }
    </style>
</head>
<body class="dm-body" style="margin:0; padding:0; background-color:#f5f5f7; font-family:{{ $font }};">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;">
    <tr>
        <td align="center" class="dm-page" style="padding:40px 16px 16px; background-color:#f5f5f7;">
            <!--[if mso]><table role="presentation" width="560" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%; max-width:560px;">
                <tr>
                    <td align="left" style="padding:0 4px 20px;">
                        <span class="dm-title" style="font-family:{{ $font }}; font-size:18px; line-height:28px; font-weight:700; color:#1d1d1f;">{{ $m['brand'] }}</span>
                    </td>
                </tr>
                <tr>
                    <td class="dm-card" style="background-color:#ffffff; border:1px solid #e5e5ea; border-radius:16px; padding:36px;">
                        <h1 class="dm-title" style="margin:0 0 20px; font-family:{{ $font }}; font-size:28px; line-height:34px; font-weight:700; letter-spacing:-0.5px; color:#1d1d1f;">{{ $m['title'] }}</h1>
                        <p class="dm-text" style="{{ $p }}">Merhaba {{ $m['name'] }},</p>
                        @foreach ($m['paragraphs'] as $paragraph)
                            <p class="dm-text" style="{{ $p }}">{{ $paragraph }}</p>
                        @endforeach
                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0;">
                            <tr>
                                <td class="dm-btn-td" align="center" bgcolor="#1d1d1f" style="border-radius:10px; background-color:#1d1d1f;">
                                    <a href="{{ $m['url'] }}" target="_blank" class="dm-btn-a" style="display:inline-block; padding:13px 24px; font-family:{{ $font }}; font-size:15px; line-height:20px; font-weight:600; color:#ffffff; text-decoration:none; border:1px solid #1d1d1f; border-radius:10px; background-color:#1d1d1f;">{{ $m['button'] }}</a>
                                </td>
                            </tr>
                        </table>
                        <p class="dm-muted" style="margin:0 0 12px; font-family:{{ $font }}; font-size:13px; line-height:20px; color:#6e6e73; overflow-wrap:anywhere;">Düğme çalışmazsa bu adresi tarayıcınızda açın: <a href="{{ $m['url'] }}" target="_blank" class="dm-link" style="color:#0066cc; text-decoration:none;">{{ $m['url'] }}</a></p>
                        @if ($m['note'])
                            <p class="dm-muted" style="margin:0; font-family:{{ $font }}; font-size:13px; line-height:20px; color:#6e6e73;">{{ $m['note'] }}</p>
                        @endif
                    </td>
                </tr>
                <tr>
                    <td align="center" class="dm-muted" style="padding:24px 16px 8px; font-family:{{ $font }}; font-size:12px; line-height:18px; color:#6e6e73;">{{ $m['brand'] }}@if ($m['supportEmail']) · {{ $m['supportEmail'] }}@endif</td>
                </tr>
            </table>
            <!--[if mso]></td></tr></table><![endif]-->
        </td>
    </tr>
</table>
</body>
</html>
