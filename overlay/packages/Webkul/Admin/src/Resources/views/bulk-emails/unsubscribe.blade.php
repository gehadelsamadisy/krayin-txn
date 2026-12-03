{{-- Public unsubscribe page of the bulk emails (BulkUnsubscribeController). No login, no Krayin layout.
     Data: $email (null = bad link), $state (ask | done | cancelled), $token, $title, $text, $doneText,
     $cancelledText, $accent, $company. Wording: Settings > TXN Settings > Bulk emails. --}}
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
        .question { font-size: 17px; font-weight: 600; color: #1F2933; }
        .email { font-weight: 600; color: #1F2933; word-break: break-all; }
        .buttons { display: flex; flex-wrap: wrap; gap: 10px; }
        button { border-radius: 8px; padding: 12px 22px; font-size: 15px; font-weight: 600; cursor: pointer; font-family: inherit; }
        .yes { background: {{ $accent }}; color: #fff; border: 1px solid {{ $accent }}; }
        .cancel { background: #fff; color: #1F2933; border: 1px solid #CBD2D9; }
        .ok { color: #1F7A4D; font-weight: 600; }
        .small { font-size: 12px; color: #9AA5B1; margin-top: 24px; }
        @media (max-width: 480px) { .box { margin: 4vh 12px; } .buttons button { flex: 1; } }
    </style>
</head>
<body>
    <div class="box">
        <h1>{{ $title }}</h1>

        @if (! $email)
            <p>This unsubscribe link is not valid. Please use the link in the latest email from {{ $company }}, or reply STOP to that email.</p>
        @elseif ($state === 'done')
            <p class="ok">{{ $doneText }}</p>
            <p><span class="email">{{ $email }}</span></p>
        @elseif ($state === 'cancelled')
            <p class="ok">{{ $cancelledText }}</p>
            <p><span class="email">{{ $email }}</span></p>
        @else
            <p class="question">{{ $text }}</p>
            <p><span class="email">{{ $email }}</span></p>
            {{-- No action: posts back to this same address. --}}
            <form method="POST" class="buttons">
                <button type="submit" name="answer" value="yes" class="yes">Yes, unsubscribe</button>
                <button type="submit" name="answer" value="cancel" class="cancel">Cancel</button>
            </form>
        @endif

        <p class="small">{{ $company }}</p>
    </div>
</body>
</html>
