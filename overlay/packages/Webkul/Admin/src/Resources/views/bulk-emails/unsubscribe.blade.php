{{-- Public unsubscribe page of the bulk emails (BulkUnsubscribeController). No login, no Krayin layout.
     Data: $email (null = bad link), $done, $token, $title, $text, $doneText, $accent, $company. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }}</title>
    <style>
        body { margin: 0; background: #F3F5F7; font-family: Segoe UI, Arial, sans-serif; color: #1F2933; }
        .box { max-width: 460px; margin: 10vh auto; background: #fff; border: 1px solid #E3E7EB; border-radius: 12px; padding: 32px 28px; border-top: 4px solid {{ $accent }}; }
        h1 { font-size: 20px; margin: 0 0 12px; }
        p { font-size: 15px; line-height: 1.6; color: #52606D; margin: 0 0 18px; }
        .email { font-weight: 600; color: #1F2933; word-break: break-all; }
        button { background: {{ $accent }}; color: #fff; border: 0; border-radius: 8px; padding: 12px 22px; font-size: 15px; font-weight: 600; cursor: pointer; }
        .ok { color: #1F7A4D; font-weight: 600; }
        .small { font-size: 12px; color: #9AA5B1; margin-top: 24px; }
    </style>
</head>
<body>
    <div class="box">
        <h1>{{ $title }}</h1>

        @if (! $email)
            <p>This unsubscribe link is not valid. Please use the link in the latest email from {{ $company }}, or reply STOP to that email.</p>
        @elseif ($done)
            <p class="ok">{{ $doneText }}</p>
            <p><span class="email">{{ $email }}</span></p>
        @else
            <p>{{ $text }}</p>
            <p><span class="email">{{ $email }}</span></p>
            {{-- No action: posts back to this same address (office or public link). --}}
            <form method="POST">
                <button type="submit">Unsubscribe</button>
            </form>
        @endif

        <p class="small">{{ $company }}</p>
    </div>
</body>
</html>
