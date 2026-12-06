<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
start_session();

$error = '';
$notice = '';
$hasUser = (bool) val('SELECT COUNT(*) FROM users');

function login_user(int $id): never
{
    session_regenerate_id(true);
    $_SESSION['uid'] = $id;
    remember_issue($id);
    header('Location: ./');
    exit;
}

function check_new_password(): ?string
{
    $pw = (string) ($_POST['password'] ?? '');
    if (mb_strlen($pw) < 10) {
        return 'Das Passwort braucht mindestens 10 Zeichen.';
    }
    if ($pw !== (string) ($_POST['password2'] ?? '')) {
        return 'Die beiden Passwörter sind nicht gleich.';
    }
    return null;
}

// Which form to show when nobody is logged in.
$mode = $hasUser ? 'login' : 'setup';
$tokenKind = isset($_REQUEST['invite']) ? 'invite' : (isset($_REQUEST['reset']) ? 'reset' : '');
$token = $tokenKind && is_string($_REQUEST[$tokenKind]) ? $_REQUEST[$tokenKind] : '';
$tokenUser = $tokenKind ? check_token($token, $tokenKind) : null;
if ($tokenKind) {
    $mode = $tokenUser ? 'setpw' : 'badtoken';
} elseif (isset($_GET['forgot'])) {
    $mode = 'forgot';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $error = 'Sitzung abgelaufen. Bitte nochmal versuchen.';
    } elseif ($do === 'logout') {
        remember_forget();
        session_destroy();
        header('Location: ./');
        exit;
    } elseif ($do === 'setup' && !$hasUser) {
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 80);
        $email = trim((string) ($_POST['email'] ?? ''));
        if ($name === '') {
            $error = 'Wie heißt du?';
        } elseif ($email !== '' && !valid_email($email)) {
            $error = 'Die E-Mail-Adresse sieht nicht richtig aus.';
        } elseif ($error = check_new_password() ?? '') {
            // shown below
        } else {
            login_user(create_user($name, valid_email($email), 'admin', (string) $_POST['password']));
        }
    } elseif ($do === 'login') {
        $u = find_login((string) ($_POST['login'] ?? ''));
        if ($u && $u['password_hash'] !== '' && password_verify((string) ($_POST['password'] ?? ''), $u['password_hash'])) {
            login_user((int) $u['id']);
        }
        sleep(1);
        $error = 'Name, E-Mail oder Passwort stimmen nicht.';
    } elseif ($do === 'forgot') {
        $mode = 'forgot';
        $email = valid_email((string) ($_POST['email'] ?? ''));
        $u = $email ? row('SELECT * FROM users WHERE active = 1 AND LOWER(email) = LOWER(?)', [$email]) : null;
        if ($u) {
            $link = base_url() . '?reset=' . issue_token((int) $u['id'], 'reset');
            $html = mail_layout('Neues Passwort festlegen', [
                mail_p('Hallo ' . h($u['name']) . ','),
                mail_p('über den Knopf legst du ein neues Passwort fest. Der Link gilt 2 Stunden.'),
                mail_p('Du hast das nicht angefordert? Dann ignorier diese E-Mail einfach.', 'color:#5a6a64'),
            ], ['Neues Passwort festlegen', $link]);
            try {
                send_mail($u['email'], 'Dein Link für ein neues Passwort', $html, mail_text($html));
            } catch (Throwable $e) {
                error_log('[kompass] reset mail: ' . $e->getMessage());
            }
        }
        $notice = 'Wenn es ein Konto mit dieser Adresse gibt, ist gleich eine E-Mail mit einem Link da. Schau auch im Spam-Ordner.';
    } elseif ($do === 'setpw' && $tokenUser) {
        if ($error = check_new_password() ?? '') {
            // shown below
        } else {
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash((string) $_POST['password'], PASSWORD_DEFAULT), $tokenUser['id']]);
            use_token($token);
            if ($tokenKind === 'reset') {
                q('DELETE FROM remember_tokens WHERE user_id = ?', [$tokenUser['id']]);
            }
            login_user((int) $tokenUser['id']);
        }
    }
}

if (is_logged_in()) {
    remember_base_url();
}

$app = h(cfg('app_name'));
$v = (string) @filemtime(__DIR__ . '/assets/app.js') . @filemtime(__DIR__ . '/assets/app.css');
$flame = '<svg class="flame" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M12 2c.6 3.2-1.3 5-2.8 6.6C7.7 10.2 6 12 6 15a6 6 0 0 0 12 0c0-2.4-1.1-4.3-2.3-5.6-.3 1.5-1 2.6-2.2 3.1.6-3.6-.4-7.6-1.5-10.5Z"/></svg>';
$icons = [
    'heute'    => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    'ziele'    => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.5"/>',
    'kalender' => '<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4M16 3v4"/>',
    'bereiche' => '<rect x="3" y="3" width="8" height="8" rx="2"/><rect x="13" y="3" width="8" height="8" rx="2"/><rect x="3" y="13" width="8" height="8" rx="2"/><rect x="13" y="13" width="8" height="8" rx="2"/>',
    'coach'    => '<path d="M4 5h16v11H9l-5 4z"/>',
];
$nav = ['heute' => ['Heute', 'Heute'], 'ziele' => ['Ziele', 'Ziele'], 'kalender' => ['Kalender', 'Kalender'], 'bereiche' => ['Lebensbereiche', 'Bereiche'], 'coach' => ['Coach', 'Coach']];
$brand = '<svg width="28" height="28" viewBox="0 0 28 28" aria-hidden="true"><circle cx="14" cy="14" r="12" fill="none" stroke="currentColor" stroke-width="2.5"/><circle cx="14" cy="14" r="5" fill="#ff6b4a"/></svg>';
?><!DOCTYPE html>
<html lang="de" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#ffffff">
<meta name="robots" content="noindex, nofollow">
<script>
  // Theme before first paint: light (default), system or dark.
  (function () {
    var t = 'light';
    try { t = localStorage.getItem('kompass-theme') || 'light'; } catch (e) {}
    var dark = t === 'dark' || (t === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.setAttribute('data-theme', t);
    document.querySelector('meta[name="theme-color"]').setAttribute('content', dark ? '#0e1513' : '#ffffff');
  })();
</script>
<title><?= $app ?></title>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<link rel="manifest" href="manifest.webmanifest">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="<?= $app ?>">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@600;800&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/app.css?v=<?= h($v) ?>">
<?php if (is_logged_in()): ?>
<meta name="csrf" content="<?= h($_SESSION['csrf']) ?>">
<?php endif; ?>
</head>
<body>
<?php if (!is_logged_in()): ?>
<main class="auth">
  <form method="post" class="auth-card">
    <div class="brand"><?= $brand ?><?= $app ?></div>
    <?php if ($mode === 'setup'): ?>
      <h1>Willkommen. Leg dein Konto an.</h1>
      <p class="muted">Du wirst Admin und kannst später weitere Personen einladen.</p>
      <label for="nm">Dein Name</label>
      <input id="nm" name="name" autocomplete="given-name" required maxlength="80" value="<?= h((string) ($_POST['name'] ?? '')) ?>">
      <label for="em">E-Mail (für Motivations-Mails, optional)</label>
      <input id="em" name="email" type="email" autocomplete="email" value="<?= h((string) ($_POST['email'] ?? '')) ?>">
      <label for="pw">Passwort (mindestens 10 Zeichen)</label>
      <input id="pw" name="password" type="password" autocomplete="new-password" required minlength="10">
      <label for="pw2">Passwort wiederholen</label>
      <input id="pw2" name="password2" type="password" autocomplete="new-password" required minlength="10">
      <button class="btn pri wide" name="do" value="setup">Loslegen</button>
    <?php elseif ($mode === 'setpw'): ?>
      <h1><?= $tokenKind === 'invite' ? 'Hallo ' . h($tokenUser['name']) . '. Leg dein Passwort fest.' : 'Neues Passwort festlegen' ?></h1>
      <p class="muted">Mindestens 10 Zeichen. Danach bist du direkt angemeldet und bleibst es auf diesem Gerät.</p>
      <input type="hidden" name="<?= $tokenKind ?>" value="<?= h($token) ?>">
      <label for="pw">Passwort</label>
      <input id="pw" name="password" type="password" autocomplete="new-password" required minlength="10" autofocus>
      <label for="pw2">Passwort wiederholen</label>
      <input id="pw2" name="password2" type="password" autocomplete="new-password" required minlength="10">
      <button class="btn pri wide" name="do" value="setpw">Passwort speichern</button>
    <?php elseif ($mode === 'badtoken'): ?>
      <h1>Der Link ist abgelaufen.</h1>
      <p class="muted">Einladungen gelten 14 Tage, Links zum Zurücksetzen 2 Stunden. Fordere einfach einen neuen an.</p>
      <p><a class="btn pri wide" href="./?forgot">Neuen Link anfordern</a></p>
    <?php elseif ($mode === 'forgot'): ?>
      <h1>Passwort vergessen?</h1>
      <?php if ($notice): ?>
        <p role="status"><?= h($notice) ?></p>
      <?php else: ?>
        <p class="muted">Kein Problem. Du bekommst einen Link, mit dem du ein neues festlegst.</p>
        <label for="em">Deine E-Mail-Adresse</label>
        <input id="em" name="email" type="email" autocomplete="email" required autofocus>
        <button class="btn pri wide" name="do" value="forgot">Link schicken</button>
      <?php endif; ?>
      <p class="small" style="margin-top:16px"><a href="./">Zurück zur Anmeldung</a></p>
    <?php else: ?>
      <h1>Schön, dass du da bist.</h1>
      <p class="muted">Einmal anmelden, danach bleibst du auf diesem Gerät angemeldet.</p>
      <label for="lg">Name oder E-Mail</label>
      <input id="lg" name="login" autocomplete="username" value="<?= h((string) ($_POST['login'] ?? '')) ?>" autofocus>
      <label for="pw">Passwort</label>
      <input id="pw" name="password" type="password" autocomplete="current-password" required>
      <button class="btn pri wide" name="do" value="login">Anmelden</button>
      <p class="small" style="margin-top:16px"><a href="./?forgot">Passwort vergessen?</a></p>
    <?php endif; ?>
    <?php if ($error): ?><p class="err" role="alert"><?= h($error) ?></p><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
  </form>
</main>
<?php else: ?>
<div class="app">
  <nav class="side" aria-label="Hauptnavigation">
    <div class="brand"><?= $brand ?><?= $app ?></div>
    <?php foreach ($nav as $key => [$long, $short]): ?>
    <a href="#<?= $key ?>" data-nav="<?= $key ?>"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $icons[$key] ?></svg><span class="lbl-d"><?= $long ?></span><span class="lbl-m"><?= $short ?></span></a>
    <?php endforeach; ?>
    <a href="#kalender" class="streak" id="streak" aria-label="Serie ansehen"></a>
    <a class="side-set" href="#konto" id="kontoLink"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/></svg>Konto &amp; Einstellungen</a>
  </nav>
  <div class="col">
    <header class="mtop">
      <div class="brand"><?= $brand ?><?= $app ?></div>
      <a href="#kalender" class="chip streakchip" id="streakM" aria-label="Serie ansehen"></a>
      <a class="iconbtn" href="#konto" aria-label="Konto und Einstellungen"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/></svg></a>
    </header>
    <main id="view" class="main" tabindex="-1"><p class="muted">Lädt …</p></main>
  </div>
</div>
<div id="focus" class="focus" hidden></div>
<div id="toast" class="toast" role="status" aria-live="polite"></div>
<script>window.KOMPASS_FLAME = <?= json_encode($flame) ?>;</script>
<script src="assets/app.js?v=<?= h($v) ?>" defer></script>
<?php endif; ?>
</body>
</html>
