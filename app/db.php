<?php
declare(strict_types=1);

function db_driver(): string
{
    return str_starts_with((string) cfg('db_dsn'), 'mysql:') ? 'mysql' : 'sqlite';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $dsn = (string) cfg('db_dsn');
    if (str_starts_with($dsn, 'sqlite:')) {
        $dir = dirname(substr($dsn, 7));
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
    }
    $pdo = new PDO($dsn, cfg('db_user'), cfg('db_pass'), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    if (db_driver() === 'mysql') {
        $pdo->exec('SET NAMES utf8mb4');
    } else {
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    migrate($pdo);
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

function rows(string $sql, array $args = []): array
{
    return q($sql, $args)->fetchAll();
}

function row(string $sql, array $args = []): ?array
{
    $r = q($sql, $args)->fetch();
    return $r === false ? null : $r;
}

function val(string $sql, array $args = []): mixed
{
    $v = q($sql, $args)->fetchColumn();
    return $v === false ? null : $v;
}

function insert_id(): int
{
    return (int) db()->lastInsertId();
}

function setting(string $k, ?string $default = null): ?string
{
    $v = val('SELECT v FROM settings WHERE k = ?', [$k]);
    return $v === null ? $default : (string) $v;
}

function set_setting(string $k, string $v): void
{
    if (val('SELECT COUNT(*) FROM settings WHERE k = ?', [$k])) {
        q('UPDATE settings SET v = ? WHERE k = ?', [$v, $k]);
    } else {
        q('INSERT INTO settings (k, v) VALUES (?, ?)', [$k, $v]);
    }
}

function migrate(PDO $pdo): void
{
    $my = db_driver() === 'mysql';
    $id = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $end = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k VARCHAR(64) PRIMARY KEY, v TEXT)$end");
    $ver = (int) ($pdo->query("SELECT v FROM settings WHERE k = 'schema_version'")->fetchColumn() ?: 0);
    if ($ver >= 4) {
        return;
    }
    if ($ver < 1) {
        migrate_v1($pdo, $id, $end);
        $ver = 2; // v1 seeds already use the v2 routine names
    }
    if ($ver < 2) {
        // v2: no medication tracking. Swap the seeded routine for a daylight routine.
        $rid = $pdo->query("SELECT id FROM routines WHERE title = 'Medikament genommen'")->fetchColumn();
        if ($rid) {
            $pdo->exec('DELETE FROM routine_log WHERE routine_id = ' . (int) $rid);
            $pdo->prepare('UPDATE routines SET title = ? WHERE id = ?')->execute(['Morgens 5 Minuten ans Tageslicht', (int) $rid]);
        }
    }
    if ($ver < 3) {
        // v3: scheduled dates for actions, achieved goals, "stay logged in" tokens.
        $pdo->exec('ALTER TABLE actions ADD COLUMN due VARCHAR(10) NULL');
        $pdo->exec('ALTER TABLE goals ADD COLUMN done_at VARCHAR(20) NULL');
        $pdo->exec("CREATE TABLE IF NOT EXISTS remember_tokens (hash CHAR(64) PRIMARY KEY, user_id INT NOT NULL, created_at VARCHAR(20) NOT NULL, used_at VARCHAR(20) NOT NULL)$end");
    }
    if ($ver < 4) {
        migrate_v4($pdo, $my, $end);
    }
    $pdo->exec("DELETE FROM settings WHERE k = 'schema_version'");
    $pdo->exec("INSERT INTO settings (k, v) VALUES ('schema_version', '4')");
}

/** v4: several users, each with their own data; e-mail settings; invite and reset tokens. */
function migrate_v4(PDO $pdo, bool $my, string $end): void
{
    foreach ([
        "ALTER TABLE users ADD COLUMN name VARCHAR(80) NOT NULL DEFAULT ''",
        'ALTER TABLE users ADD COLUMN email VARCHAR(190) NULL',
        "ALTER TABLE users ADD COLUMN role VARCHAR(10) NOT NULL DEFAULT 'user'",
        'ALTER TABLE users ADD COLUMN prefs TEXT NULL',
        'ALTER TABLE users ADD COLUMN active INT NOT NULL DEFAULT 1',
        'ALTER TABLE users ADD COLUMN last_seen VARCHAR(20) NULL',
    ] as $sql) {
        $pdo->exec($sql);
    }
    $first = (int) ($pdo->query('SELECT MIN(id) FROM users')->fetchColumn() ?: 0);
    if ($first) {
        $pdo->prepare("UPDATE users SET name = ?, role = 'admin' WHERE id = ?")->execute([(string) cfg('user_name'), $first]);
    }

    foreach (['areas', 'goals', 'actions', 'routines', 'inbox', 'coach_messages', 'day_plan'] as $t) {
        $pdo->exec("ALTER TABLE $t ADD COLUMN user_id INT NOT NULL DEFAULT 0");
        $pdo->exec("UPDATE $t SET user_id = $first");
    }

    // Check-ins and reflections are keyed by day; now by user and day.
    $rebuild = [
        'checkins'    => ['user_id INT NOT NULL, day VARCHAR(10) NOT NULL, energy INT NOT NULL, mood VARCHAR(30), sleep DECIMAL(4,1), meds VARCHAR(10), must_text VARCHAR(255), created_at VARCHAR(20) NOT NULL', 'day, energy, mood, sleep, meds, must_text, created_at'],
        'reflections' => ['user_id INT NOT NULL, day VARCHAR(10) NOT NULL, rating INT, text TEXT', 'day, rating, text'],
    ];
    foreach ($rebuild as $t => [$cols, $copy]) {
        $pdo->exec("CREATE TABLE {$t}_v4 ($cols, PRIMARY KEY (user_id, day))$end");
        $pdo->exec("INSERT INTO {$t}_v4 (user_id, $copy) SELECT $first, $copy FROM $t");
        $pdo->exec("DROP TABLE $t");
        $pdo->exec($my ? "RENAME TABLE {$t}_v4 TO $t" : "ALTER TABLE {$t}_v4 RENAME TO $t");
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS tokens (hash CHAR(64) PRIMARY KEY, user_id INT NOT NULL, kind VARCHAR(10) NOT NULL, expires_at VARCHAR(20) NOT NULL)$end");
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_log (user_id INT NOT NULL, kind VARCHAR(10) NOT NULL, day VARCHAR(10) NOT NULL, PRIMARY KEY (user_id, kind, day))$end");
    foreach (['areas', 'goals', 'actions', 'routines', 'inbox', 'coach_messages'] as $t) {
        $pdo->exec("CREATE INDEX idx_{$t}_user ON $t (user_id)");
    }
}

/** Starter areas, actions and routines for a new person. */
function seed_user(int $uid): void
{
    $now = date('Y-m-d H:i:s');
    $areas = [
        ['Gesundheit & Energie', '#2fa36b', 6, [
            ['10 Minuten spazieren gehen, ohne Handy', 10],
            ['Ein großes Glas Wasser trinken', 2],
        ], ['Morgens 5 Minuten ans Tageslicht', 'Handy um 22:30 weglegen']],
        ['Beruf & Finanzen', '#3d6be0', 5, [
            ['Posteingang: 5 Mails beantworten oder löschen', 10],
            ['Kontoauszüge des letzten Monats in einen Ordner legen', 15],
        ], []],
        ['Beziehungen', '#e0577a', 3, [
            ['Jemandem schreiben, an den du gerade denkst', 5],
        ], []],
        ['Zuhause & Alltag', '#e8a23a', 7, [
            ['Einen Stapel wegräumen. Nur einen.', 5],
        ], ['5 Minuten Küche aufräumen']],
    ];
    foreach ($areas as $i => [$name, $color, $target, $acts, $routines]) {
        q('INSERT INTO areas (user_id, name, color, weekly_target, sort) VALUES (?, ?, ?, ?, ?)', [$uid, $name, $color, $target, $i]);
        $aid = insert_id();
        foreach ($acts as [$t, $m]) {
            q('INSERT INTO actions (user_id, area_id, title, minutes, created_at) VALUES (?, ?, ?, ?, ?)', [$uid, $aid, $t, $m, $now]);
        }
        foreach ($routines as $j => $t) {
            q('INSERT INTO routines (user_id, area_id, title, sort) VALUES (?, ?, ?, ?)', [$uid, $aid, $t, $j]);
        }
    }
}

function migrate_v1(PDO $pdo, string $id, string $end): void
{
    $tables = [
        "CREATE TABLE IF NOT EXISTS users (id $id, password_hash VARCHAR(255) NOT NULL, created_at VARCHAR(20) NOT NULL)$end",
        "CREATE TABLE IF NOT EXISTS areas (id $id, name VARCHAR(80) NOT NULL, color VARCHAR(9) NOT NULL, weekly_target INT NOT NULL DEFAULT 5, sort INT NOT NULL DEFAULT 0)$end",
        "CREATE TABLE IF NOT EXISTS goals (id $id, area_id INT NOT NULL, result VARCHAR(255) NOT NULL, purpose TEXT, role VARCHAR(120), deadline VARCHAR(10), status VARCHAR(10) NOT NULL DEFAULT 'active', created_at VARCHAR(20) NOT NULL)$end",
        "CREATE TABLE IF NOT EXISTS actions (id $id, area_id INT NOT NULL, goal_id INT NULL, title VARCHAR(255) NOT NULL, minutes INT NOT NULL DEFAULT 10, must INT NOT NULL DEFAULT 0, status VARCHAR(10) NOT NULL DEFAULT 'open', created_at VARCHAR(20) NOT NULL, done_at VARCHAR(20) NULL)$end",
        "CREATE TABLE IF NOT EXISTS routines (id $id, area_id INT NOT NULL, title VARCHAR(160) NOT NULL, active INT NOT NULL DEFAULT 1, sort INT NOT NULL DEFAULT 0)$end",
        "CREATE TABLE IF NOT EXISTS routine_log (routine_id INT NOT NULL, day VARCHAR(10) NOT NULL, PRIMARY KEY (routine_id, day))$end",
        "CREATE TABLE IF NOT EXISTS checkins (day VARCHAR(10) PRIMARY KEY, energy INT NOT NULL, mood VARCHAR(30), sleep DECIMAL(4,1), meds VARCHAR(10), must_text VARCHAR(255), created_at VARCHAR(20) NOT NULL)$end",
        "CREATE TABLE IF NOT EXISTS day_plan (day VARCHAR(10) NOT NULL, action_id INT NOT NULL, sort INT NOT NULL DEFAULT 0, PRIMARY KEY (day, action_id))$end",
        "CREATE TABLE IF NOT EXISTS inbox (id $id, text VARCHAR(255) NOT NULL, created_at VARCHAR(20) NOT NULL)$end",
        "CREATE TABLE IF NOT EXISTS reflections (day VARCHAR(10) PRIMARY KEY, rating INT, text TEXT)$end",
        "CREATE TABLE IF NOT EXISTS coach_messages (id $id, role VARCHAR(10) NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'chat', content TEXT NOT NULL, created_at VARCHAR(20) NOT NULL)$end",
    ];
    foreach ($tables as $sql) {
        $pdo->exec($sql);
    }
}
