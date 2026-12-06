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
];
date_default_timezone_set(cfg('timezone'));

require_once __DIR__ . '/db.php';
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

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('kompass');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 30));
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function is_logged_in(): bool
{
    return !empty($_SESSION['uid']);
}

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
