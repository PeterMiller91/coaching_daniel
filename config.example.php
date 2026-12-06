<?php
// Kopiere diese Datei nach config.php und trage deine Werte ein.
// config.php wird nicht ins Git-Repository übernommen.
return [
    'app_name' => 'Kompass',
    'timezone' => 'Europe/Berlin',

    // KI-Coach: API-Schlüssel aus der Claude Console (platform.claude.com).
    // Leer lassen = App läuft ohne Coach. Braucht einmal "composer install --no-dev".
    'anthropic_api_key' => '',

    // Adresse der App, für Links in E-Mails (wird sonst automatisch erkannt).
    'base_url' => 'https://coaching.danielschultes.com',

    // Geheimer Schlüssel für den E-Mail-Job (cron.php?key=...). Beliebige lange Zeichenkette.
    'cron_key' => '',

    // Absender der E-Mails. Am zuverlässigsten mit einem echten Postfach per SMTP.
    'mail_from'      => 'kompass@danielschultes.com',
    'mail_from_name' => 'Kompass',
    'smtp_host'      => '',      // z. B. mxe9xx.netcup.net (steht im Netcup-Kundenbereich beim Postfach)
    'smtp_port'      => 587,
    'smtp_user'      => '',      // meist die E-Mail-Adresse
    'smtp_pass'      => '',
    'smtp_secure'    => 'tls',   // 'tls' (Port 587) oder 'ssl' (Port 465)

    // Datenbank. Standard: SQLite-Datei in data/ (keine Einrichtung nötig).
    // Für MySQL/MariaDB z. B.:
    // 'db_dsn'  => 'mysql:host=localhost;dbname=coaching;charset=utf8mb4',
    // 'db_user' => 'coaching',
    // 'db_pass' => 'geheim',
];
