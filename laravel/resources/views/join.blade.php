<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title>Join · Edi Life OS</title>
<style>
:root{color-scheme:dark;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#111827;color:#f8fafc}*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:radial-gradient(circle at 20% 10%,#26314d,#111827 55%)}main{width:min(100%,420px);padding:34px;border:1px solid #334155;border-radius:22px;background:#172033eF;box-shadow:0 24px 80px #0006}h1{margin:0 0 8px;font-size:26px}p{color:#aab7cb;margin:0 0 20px;line-height:1.5}label{display:block;margin:16px 0 7px;color:#cbd5e1}input{width:100%;border:1px solid #475569;border-radius:11px;background:#0f172a;color:#fff;padding:13px;font-size:16px}button{width:100%;margin-top:24px;border:0;border-radius:11px;padding:13px;background:#8b5cf6;color:#fff;font-weight:700;font-size:16px;cursor:pointer}.error{padding:10px 12px;border-radius:10px;background:#7f1d1d;color:#fecaca;margin-bottom:16px}.note{font-size:14px}a{color:#a78bfa}
</style>
</head>
<body>
<main>
@if ($state === 'gone')
    <h1>This link has expired</h1>
    <p>Invite links work once and for seven days. Ask your partner for a new one.</p>
    <p class="note"><a href="/login.php">Go to sign in</a></p>
@elseif ($state === 'error')
    <h1>Try again in a moment</h1>
    <div class="error" role="alert">{{ $error }}</div>
@else
    <h1>{{ $inviter }} invited you</h1>
    <p>Joining creates a shared space, "Ours", next to your own. Your private workspace stays private: you choose what to share. Either of you can leave at any time.</p>
    @if ($error)<div class="error" role="alert">{{ $error }}</div>@endif
    <form method="post" action="/join/{{ $token }}">
        @csrf
        @if ($signedIn)
            <p>You are signed in as <strong>{{ $signedIn }}</strong>.</p>
            <button type="submit">Join as {{ $signedIn }}</button>
        @else
            <label for="username">Choose a username</label>
            <input id="username" name="username" autocomplete="username" required autofocus>
            <label for="password">Password (12 or more characters)</label>
            <input id="password" type="password" name="password" autocomplete="new-password" minlength="12" required>
            <label for="confirm_password">Repeat the password</label>
            <input id="confirm_password" type="password" name="confirm_password" autocomplete="new-password" minlength="12" required>
            <button type="submit">Create account and join</button>
            <p class="note" style="margin-top:18px">Already have an account? <a href="/login.php?redirect={{ rawurlencode('/join/'.$token) }}">Sign in first</a>, then open this link again.</p>
        @endif
    </form>
    <p class="note" style="margin-top:20px">The person who runs this install can reset any account's password. Only invite someone you trust with that.</p>
@endif
</main>
</body>
</html>
