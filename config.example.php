<?php
// Kopiere diese Datei nach config.php und trage deine Werte ein.
// config.php wird nicht ins Git-Repository übernommen.
return [
    'app_name'  => 'Kompass',
    'user_name' => 'Daniel',
    'timezone'  => 'Europe/Berlin',

    // Datenbank. Standard: SQLite-Datei in data/ (keine Einrichtung nötig).
    // Für MySQL/MariaDB z. B.:
    // 'db_dsn'  => 'mysql:host=localhost;dbname=coaching;charset=utf8mb4',
    // 'db_user' => 'coaching',
    // 'db_pass' => 'geheim',
    'db_dsn'  => 'sqlite:' . __DIR__ . '/data/coaching.sqlite',
    'db_user' => null,
    'db_pass' => null,

    // KI-Coach: API-Schlüssel aus der Claude Console (platform.claude.com).
    // Leer lassen = App läuft ohne Coach.
    'anthropic_api_key' => '',
    'model'             => 'claude-opus-5-5',
];
