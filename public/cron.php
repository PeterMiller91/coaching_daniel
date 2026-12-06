<?php
declare(strict_types=1);

// Web trigger for hosts whose scheduler can only call a URL: cron.php?key=<cron_key from config.php>
require dirname(__DIR__) . '/app/bootstrap.php';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$key = (string) cfg('cron_key');
if ($key === '' || !hash_equals($key, (string) ($_GET['key'] ?? ''))) {
    http_response_code(403);
    exit("Kein Zugriff. Trag in config.php einen cron_key ein und hänge ihn als ?key=… an.\n");
}
remember_base_url();
require ROOT . '/app/cron.php';
