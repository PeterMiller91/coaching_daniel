<?php
declare(strict_types=1);

/** The person whose data this request works on. */
function uid(): int
{
    return (int) ($GLOBALS['UID'] ?? 0);
}

function set_uid(int $id): void
{
    $GLOBALS['UID'] = $id;
}

function me(): ?array
{
    return uid() ? row('SELECT * FROM users WHERE id = ?', [uid()]) : null;
}

function is_admin(): bool
{
    return (me()['role'] ?? '') === 'admin';
}

function default_prefs(): array
{
    return [
        'mail_morning' => true,
        'morning_time' => '07:30',
        'mail_evening' => true,
        'evening_time' => '20:00',
        'mail_weekly'  => true,
    ];
}

function user_prefs(array $u): array
{
    $p = json_decode((string) ($u['prefs'] ?? ''), true);
    return (is_array($p) ? $p : []) + default_prefs();
}

function find_login(string $login): ?array
{
    $login = trim($login);
    if ($login === '') {
        // Older single-person installs: an empty name works while there is only one account.
        return (int) val('SELECT COUNT(*) FROM users WHERE active = 1') === 1 ? row('SELECT * FROM users WHERE active = 1') : null;
    }
    return row('SELECT * FROM users WHERE active = 1 AND (LOWER(email) = LOWER(?) OR LOWER(name) = LOWER(?)) ORDER BY id LIMIT 1', [$login, $login]);
}

function create_user(string $name, ?string $email, string $role, ?string $password): int
{
    q('INSERT INTO users (name, email, role, password_hash, prefs, active, created_at) VALUES (?, ?, ?, ?, ?, 1, ?)', [
        $name,
        $email ?: null,
        $role,
        $password === null ? '' : password_hash($password, PASSWORD_DEFAULT),
        json_encode(default_prefs()),
        date('Y-m-d H:i:s'),
    ]);
    $id = insert_id();
    seed_user($id);
    return $id;
}

function delete_user(int $id): void
{
    q('DELETE FROM routine_log WHERE routine_id IN (SELECT id FROM routines WHERE user_id = ?)', [$id]);
    foreach (['areas', 'goals', 'actions', 'routines', 'inbox', 'coach_messages', 'day_plan', 'checkins', 'reflections', 'tokens', 'remember_tokens', 'email_log'] as $t) {
        q("DELETE FROM $t WHERE user_id = ?", [$id]);
    }
    q('DELETE FROM users WHERE id = ?', [$id]);
}

function valid_email(string $e): ?string
{
    $e = trim($e);
    return $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) ? mb_substr($e, 0, 190) : null;
}

/** One-time link token (invite: 14 days, reset: 2 hours). Returns the raw token. */
function issue_token(int $uid, string $kind): string
{
    $token = bin2hex(random_bytes(24));
    q('DELETE FROM tokens WHERE user_id = ? AND kind = ?', [$uid, $kind]);
    q('INSERT INTO tokens (hash, user_id, kind, expires_at) VALUES (?, ?, ?, ?)', [
        hash('sha256', $token), $uid, $kind, date('Y-m-d H:i:s', time() + ($kind === 'invite' ? 14 * 86400 : 7200)),
    ]);
    return $token;
}

function check_token(string $token, string $kind): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
        return null;
    }
    $t = row('SELECT * FROM tokens WHERE hash = ? AND kind = ?', [hash('sha256', $token), $kind]);
    if (!$t || $t['expires_at'] < date('Y-m-d H:i:s')) {
        return null;
    }
    return row('SELECT * FROM users WHERE id = ? AND active = 1', [$t['user_id']]);
}

function use_token(string $token): void
{
    q('DELETE FROM tokens WHERE hash = ?', [hash('sha256', $token)]);
}

/** Links in e-mails need the public address of the app. */
function base_url(): string
{
    $cfg = rtrim((string) cfg('base_url'), '/');
    if ($cfg !== '') {
        return $cfg . '/';
    }
    return rtrim((string) setting('base_url', ''), '/') . '/';
}

/** Remembers the address the app is reached at, for links in e-mails sent by the cron job. */
function remember_base_url(): void
{
    if (PHP_SAPI === 'cli' || empty($_SERVER['HTTP_HOST'])) {
        return;
    }
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $url = (is_https() ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $path;
    if (setting('base_url') !== $url) {
        set_setting('base_url', $url);
    }
}
