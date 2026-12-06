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
            header('Location: ./');
            exit;
        }
    } else {
        $u = row('SELECT * FROM users ORDER BY id LIMIT 1');
        if ($u && password_verify((string) ($_POST['password'] ?? ''), $u['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $u['id'];
            header('Location: ./');
            exit;
        }
        sleep(1);
        $error = 'Das Passwort stimmt nicht.';
    }
}

$app = h(cfg('app_name'));
$v = (string) @filemtime(__DIR__ . '/assets/app.js') . @filemtime(__DIR__ . '/assets/app.css');
?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#13201c">
<meta name="robots" content="noindex, nofollow">
<title><?= $app ?></title>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="manifest" href="manifest.webmanifest">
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
    <div class="brand"><svg width="32" height="32" viewBox="0 0 28 28" aria-hidden="true"><circle cx="14" cy="14" r="12" fill="none" stroke="currentColor" stroke-width="2.5"/><circle cx="14" cy="14" r="5" fill="#ff6b4a"/></svg><?= $app ?></div>
    <?php if (!$hasUser): ?>
      <h1>Willkommen. Leg dein Passwort fest.</h1>
      <p class="muted">Nur du kommst in diese App. Mindestens 10 Zeichen.</p>
      <label for="pw">Passwort</label>
      <input id="pw" name="password" type="password" autocomplete="new-password" required minlength="10">
      <label for="pw2">Passwort wiederholen</label>
      <input id="pw2" name="password2" type="password" autocomplete="new-password" required minlength="10">
      <button class="btn pri wide">Loslegen</button>
    <?php else: ?>
      <h1>Schön, dass du da bist.</h1>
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
    <div class="brand"><svg width="28" height="28" viewBox="0 0 28 28" aria-hidden="true"><circle cx="14" cy="14" r="12" fill="none" stroke="currentColor" stroke-width="2.5"/><circle cx="14" cy="14" r="5" fill="#ff6b4a"/></svg><?= $app ?></div>
    <a href="#heute" data-nav="heute">Heute</a>
    <a href="#bereiche" data-nav="bereiche">Lebensbereiche</a>
    <a href="#coach" data-nav="coach">Coach</a>
    <a href="#rueckblick" data-nav="rueckblick">Rückblick</a>
    <div class="streak" id="streak"></div>
    <form method="post" class="logout"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button name="do" value="logout" class="link">Abmelden</button></form>
  </nav>
  <main id="view" class="main" tabindex="-1"><p class="muted">Lädt …</p></main>
</div>
<div id="focus" class="focus" hidden></div>
<div id="toast" class="toast" role="status" aria-live="polite"></div>
<script src="assets/app.js?v=<?= h($v) ?>" defer></script>
<?php endif; ?>
</body>
</html>
