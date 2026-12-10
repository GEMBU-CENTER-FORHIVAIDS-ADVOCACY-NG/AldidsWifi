<?php

namespace App\Services;

use App\Models\Team;

/**
 * Router-hosted fallback hotspot pages (strategy B): self-contained
 * MikroTik hotspot HTML (login/status/logout/alogin/error) that
 * talks directly to the hotspot servlet, so voucher login keeps
 * working even when the app server is unreachable. Upload the
 * generated files into the hotspot html directory (WebFig → Files);
 * use this bundle's login.html *instead of* the redirect version
 * when you want the router itself to serve the login form.
 *
 * @return array<string, string> filename => html
 */
class HotspotFallbackPagesService
{
    /**
     * @return array<string, string>
     */
    public function pages(Team $team): array
    {
        $name = htmlspecialchars($team->name, ENT_QUOTES);
        $support = htmlspecialchars((string) $team->setting('support_phone', ''), ENT_QUOTES);
        $supportLine = $support !== ''
            ? "No ticket yet? Ask our attendant or call {$support}."
            : 'No ticket yet? Ask our attendant.';
        $css = $this->css();

        return [
            'login.html' => <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$name} Wi-Fi Login</title>
<style>{$css}</style>
</head>
<body>
<div class="card">
<h1>{$name}</h1>
<p class="sub">Enter your voucher code to connect.</p>
\$(if error)<div class="error">\$(error)</div>\$(endif)
<form method="post" action="\$(link-login)">
<label>Voucher code<br><input name="username" type="text" required autocapitalize="characters" autocomplete="off"></label>
<label>Password <span class="hint">(only if printed on your ticket)</span><br><input name="password" type="password"></label>
<button type="submit">Connect</button>
</form>
<p class="foot">{$supportLine}</p>
</div>
</body>
</html>
HTML,
            'status.html' => <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="60">
<title>{$name} — Connected</title>
<style>{$css}</style>
</head>
<body>
<div class="card">
<h1>Connected</h1>
<table>
<tr><td>Username</td><td>\$(username)</td></tr>
<tr><td>IP address</td><td>\$(ip)</td></tr>
<tr><td>MAC</td><td>\$(mac)</td></tr>
<tr><td>Session time</td><td>\$(uptime)</td></tr>
\$(if session-time-left)<tr><td>Session left</td><td>\$(session-time-left)</td></tr>\$(endif)
<tr><td>Downloaded</td><td>\$(bytes-in-nice)</td></tr>
<tr><td>Uploaded</td><td>\$(bytes-out-nice)</td></tr>
\$(if remaining-bytes-total)<tr><td>Data left</td><td>\$(remaining-bytes-total)</td></tr>\$(endif)
</table>
<form method="post" action="\$(link-logout)"><button type="submit">Log out</button></form>
</div>
</body>
</html>
HTML,
            'logout.html' => <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$name} — Logged out</title>
<style>{$css}</style>
</head>
<body>
<div class="card">
<h1>Logged out</h1>
<p>Username: \$(username)<br>IP: \$(ip)<br>MAC: \$(mac)<br>Session: \$(uptime)<br>Downloaded: \$(bytes-in-nice)<br>Uploaded: \$(bytes-out-nice)</p>
<p><a href="login.html">Log in again</a></p>
</div>
</body>
</html>
HTML,
            'alogin.html' => <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta http-equiv="refresh" content="2; url=\$(link-orig)">
<title>{$name} — Signed in</title>
<style>{$css}</style>
</head>
<body>
<div class="card">
<h1>You are connected</h1>
<p>Redirecting… if nothing happens, <a href="\$(link-orig)">continue to the internet</a> or open <a href="status.html">your session status</a>.</p>
</div>
</body>
</html>
HTML,
            'error.html' => <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$name} — Error</title>
<style>{$css}</style>
</head>
<body>
<div class="card">
<h1>Something went wrong</h1>
<div class="error">\$(error)</div>
<p><a href="login.html">Back to login</a></p>
</div>
</body>
</html>
HTML,
        ];
    }

    protected function css(): string
    {
        return <<<'CSS'
* { box-sizing: border-box; }
body { margin: 0; font-family: system-ui, -apple-system, sans-serif; background: #edeae4; color: #3a362e; display: flex; justify-content: center; padding: 24px 16px; }
.card { background: #fff; border: 1px solid rgb(60 56 48 / .24); border-top: 3px solid #a8872a; border-radius: 3px; box-shadow: 0 8px 32px rgb(40 36 28 / .12); max-width: 420px; width: 100%; padding: 24px; }
h1 { font-size: 20px; margin: 0 0 8px; }
.sub, .hint, .foot { color: #635d52; font-size: 14px; }
.error { background: #fdecec; color: #b91c1c; border-radius: 3px; padding: 10px; margin: 12px 0; font-size: 14px; }
label { display: block; margin: 14px 0 4px; font-size: 14px; font-weight: 600; }
input { width: 100%; padding: 12px; margin-top: 4px; border: 1px solid rgb(60 56 48 / .24); border-radius: 3px; background: #fff; font-size: 16px; }
button { width: 100%; margin-top: 18px; padding: 13px; border: 0; border-radius: 3px; background: #a8872a; color: #fff; font-size: 16px; font-weight: 600; cursor: pointer; }
table { width: 100%; border-collapse: collapse; margin: 12px 0; font-size: 15px; }
td { padding: 7px 4px; border-bottom: 1px solid rgb(60 56 48 / .12); }
td:first-child { color: #635d52; }
a { color: #a8872a; }
CSS;
    }
}
