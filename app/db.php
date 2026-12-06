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
    if ($ver >= 3) {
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
    $pdo->exec("DELETE FROM settings WHERE k = 'schema_version'");
    $pdo->exec("INSERT INTO settings (k, v) VALUES ('schema_version', '3')");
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

    if (!(int) $pdo->query('SELECT COUNT(*) FROM areas')->fetchColumn()) {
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
        $ins = $pdo->prepare('INSERT INTO areas (name, color, weekly_target, sort) VALUES (?, ?, ?, ?)');
        $act = $pdo->prepare('INSERT INTO actions (area_id, title, minutes, created_at) VALUES (?, ?, ?, ?)');
        $rou = $pdo->prepare('INSERT INTO routines (area_id, title, sort) VALUES (?, ?, ?)');
        foreach ($areas as $i => [$name, $color, $target, $acts, $routines]) {
            $ins->execute([$name, $color, $target, $i]);
            $aid = (int) $pdo->lastInsertId();
            foreach ($acts as [$t, $m]) {
                $act->execute([$aid, $t, $m, $now]);
            }
            foreach ($routines as $j => $t) {
                $rou->execute([$aid, $t, $j]);
            }
        }
    }

}
