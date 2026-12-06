<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
start_session();

$error = '';
$hasUser = (bool) val('SELECT COUNT(*) FROM users');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $error = 'Sitzung abgelaufen. Bitte nochmal versuchen.';
    } elseif (($_POST['do'] ?? '') === 'logout') {
        remember_forget();
        session_destroy();
        header('Location: ./');
        exit;
    } elseif (!$hasUser) {
        $pw = (string) ($_POST['password'] ?? '');
        if (mb_strlen($pw) < 10) {
            $error = 'Das Passwort braucht mindestens 10 Zeichen.';
        } elseif ($pw !== (string) ($_POST['password2'] ?? '')) {
            $error = 'Die beiden Passwörter sind nicht gleich.';
        } else {
            q('INSERT INTO users (password_hash, created_at) VALUES (?, ?)', [password_hash($pw, PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
            session_regenerate_id(true);
            $_SESSION['uid'] = insert_id();
            remember_issue($_SESSION['uid']);
            header('Location: ./');
            exit;
        }
    } else {
        $u = row('SELECT * FROM users ORDER BY id LIMIT 1');
        if ($u && password_verify((string) ($_POST['password'] ?? ''), $u['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $u['id'];
            remember_issue($_SESSION['uid']);
            header('Location: ./');
            exit;
        }
        sleep(1);
        $error = 'Das Passwort stimmt nicht.';
    }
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
    <?php if (!$hasUser): ?>
      <h1>Willkommen. Leg dein Passwort fest.</h1>
      <p class="muted">Nur du kommst in diese App. Mindestens 10 Zeichen. Danach bleibst du auf diesem Gerät angemeldet.</p>
      <label for="pw">Passwort</label>
      <input id="pw" name="password" type="password" autocomplete="new-password" required minlength="10">
      <label for="pw2">Passwort wiederholen</label>
      <input id="pw2" name="password2" type="password" autocomplete="new-password" required minlength="10">
      <button class="btn pri wide">Loslegen</button>
    <?php else: ?>
      <h1>Schön, dass du da bist.</h1>
      <p class="muted">Einmal anmelden, danach bleibst du auf diesem Gerät angemeldet.</p>
      <label for="pw">Passwort</label>
      <input id="pw" name="password" type="password" autocomplete="current-password" required autofocus>
      <button class="btn pri wide">Anmelden</button>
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
    <button class="side-set" data-settings type="button"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/></svg>Einstellungen</button>
  </nav>
  <div class="col">
    <header class="mtop">
      <div class="brand"><?= $brand ?><?= $app ?></div>
      <a href="#kalender" class="chip streakchip" id="streakM" aria-label="Serie ansehen"></a>
      <button class="iconbtn" data-settings type="button" aria-label="Einstellungen"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/></svg></button>
    </header>
    <main id="view" class="main" tabindex="-1"><p class="muted">Lädt …</p></main>
  </div>
</div>
<dialog id="settings" class="sheet" aria-labelledby="setH">
  <div class="sheet-in">
    <div class="row" style="justify-content:space-between"><h2 id="setH" style="margin:0">Einstellungen</h2><button class="iconbtn" data-close type="button" aria-label="Schließen">×</button></div>
    <div><label>Darstellung</label>
      <div class="seg" role="group" aria-label="Darstellung">
        <button type="button" data-theme-set="light">Hell</button><button type="button" data-theme-set="system">Wie System</button><button type="button" data-theme-set="dark">Dunkel</button>
      </div></div>
    <div id="installBox"></div>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button name="do" value="logout" class="btn">Abmelden</button></form>
    <p class="muted small" style="margin:0">Du bleibst auf diesem Gerät angemeldet, bis du dich abmeldest.</p>
  </div>
</dialog>
<div id="focus" class="focus" hidden></div>
<div id="toast" class="toast" role="status" aria-live="polite"></div>
<script>window.KOMPASS_FLAME = <?= json_encode($flame) ?>;</script>
<script src="assets/app.js?v=<?= h($v) ?>" defer></script>
<?php endif; ?>
</body>
</html>
