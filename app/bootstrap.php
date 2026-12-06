<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));

$cfgFile = ROOT . '/config.php';
$GLOBALS['CONFIG'] = (file_exists($cfgFile) ? require $cfgFile : []) + [
    'app_name'          => 'Kompass',
    'user_name'         => 'Daniel',
    'timezone'          => 'Europe/Berlin',
    'db_dsn'            => 'sqlite:' . ROOT . '/data/coaching.sqlite',
    'db_user'           => null,
    'db_pass'           => null,
    'anthropic_api_key' => '',
    'model'             => 'claude-opus-5-5',
    'base_url'          => '',
    'cron_key'          => '',
    'mail_from'         => '',
    'mail_from_name'    => 'Kompass',
    'smtp_host'         => '',
    'smtp_port'         => 587,
    'smtp_user'         => '',
    'smtp_pass'         => '',
    'smtp_secure'       => 'tls',
];
date_default_timezone_set(cfg('timezone'));

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/logic.php';
require_once __DIR__ . '/coach.php';

function cfg(string $key): mixed
{
    return $GLOBALS['CONFIG'][$key] ?? null;
}

function today(): string
{
    return date('Y-m-d');
}

function week_start(?string $day = null): string
{
    $t = strtotime($day ?? today());
    return date('Y-m-d', strtotime('-' . ((int) date('N', $t) - 1) . ' days', $t));
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    // Own session folder, so the host's cleanup job does not log you out after 24 minutes.
    $dir = ROOT . '/data/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
    }
    session_name('kompass');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 30));
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    if (empty($_SESSION['uid'])) {
        remember_login();
    }
}

const REMEMBER_COOKIE = 'kompass_remember';
const REMEMBER_DAYS = 400;

function remember_cookie(string $value, int $expires): void
{
    setcookie(REMEMBER_COOKIE, $value, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** "Stay logged in": a random token in a long-lived cookie, stored only as a hash. */
function remember_issue(int $uid): void
{
    $token = bin2hex(random_bytes(32));
    $now = date('Y-m-d H:i:s');
    q('INSERT INTO remember_tokens (hash, user_id, created_at, used_at) VALUES (?, ?, ?, ?)', [hash('sha256', $token), $uid, $now, $now]);
    remember_cookie($token, time() + 86400 * REMEMBER_DAYS);
}

function remember_login(): void
{
    $token = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return;
    }
    $r = row('SELECT * FROM remember_tokens WHERE hash = ?', [hash('sha256', $token)]);
    if (!$r || strtotime($r['used_at']) < time() - 86400 * REMEMBER_DAYS) {
        remember_cookie('', time() - 3600);
        return;
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $r['user_id'];
    if (substr($r['used_at'], 0, 10) !== today()) {
        q('UPDATE remember_tokens SET used_at = ? WHERE hash = ?', [date('Y-m-d H:i:s'), $r['hash']]);
        remember_cookie($token, time() + 86400 * REMEMBER_DAYS);
    }
}

function remember_forget(): void
{
    $token = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (is_string($token) && $token !== '') {
        q('DELETE FROM remember_tokens WHERE hash = ?', [hash('sha256', $token)]);
    }
    remember_cookie('', time() - 3600);
}

function valid_date(mixed $s): ?string
{
    return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) ? $s : null;
}

function is_logged_in(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    $id = (int) ($_SESSION['uid'] ?? 0);
    if (!$id || !val('SELECT COUNT(*) FROM users WHERE id = ? AND active = 1', [$id])) {
        unset($_SESSION['uid']);
        return $ok = false;
    }
    set_uid($id);
    if (substr((string) val('SELECT last_seen FROM users WHERE id = ?', [$id]), 0, 10) !== today()) {
        q('UPDATE users SET last_seen = ? WHERE id = ?', [date('Y-m-d H:i:s'), $id]);
    }
    return $ok = true;
}

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
