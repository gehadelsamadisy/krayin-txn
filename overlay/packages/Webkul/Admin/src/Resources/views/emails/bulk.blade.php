{{-- Bulk email (HTML part), Support\BulkEmail\BulkSender::render(). Same table
     layout as the booking emails, so it looks right in Outlook, Gmail and
     phones. Data: $subject, $bodyHtml, $buttonLabel, $buttonUrl,
     $footerHtml (with the Unsubscribe link), $postalAddress, $accent, $company. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $subject ?: $company }}</title>
</head>
<body style="margin:0; padding:0; background:#F3F5F7; -webkit-text-size-adjust:100%;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F3F5F7;">
        <tr>
            <td align="center" style="padding:24px 12px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px; background:#FFFFFF; border:1px solid #E3E7EB; border-radius:10px;">
                    <tr>
                        <td style="padding:20px 28px; border-bottom:3px solid {{ $accent }}; font-family:Segoe UI, Arial, sans-serif; font-size:18px; font-weight:700; color:#1F2933;">{{ $company }}</td>
                    </tr>
                    <tr>
                        <td style="padding:28px; font-family:Segoe UI, Arial, sans-serif; font-size:15px; line-height:1.6; color:#323F4B;">
                            <p style="margin:0 0 16px;">{!! $bodyHtml !!}</p>

                            @if ($buttonUrl)
                                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 8px;">
                                    <tr>
                                        <td align="center" bgcolor="{{ $accent }}" style="border-radius:6px;">
                                            <a href="{{ $buttonUrl }}" target="_blank" style="display:inline-block; padding:13px 28px; font-family:Segoe UI, Arial, sans-serif; font-size:16px; font-weight:600; color:#FFFFFF; text-decoration:none; border-radius:6px;">{{ $buttonLabel }}</a>
                                        </td>
                                    </tr>
                                </table>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:18px 28px 24px; border-top:1px solid #E3E7EB; font-family:Segoe UI, Arial, sans-serif; font-size:12px; line-height:1.55; color:#7B8794;">
                            {!! $footerHtml !!}
                            @if ($postalAddress)
                                <br><br>{!! nl2br(e($postalAddress)) !!}
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
