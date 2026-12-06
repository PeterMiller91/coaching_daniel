<?php
declare(strict_types=1);

/*
 * Sends the motivation e-mails that are due. Run it every 15 minutes:
 *   php /pfad/zu/coaching_daniel/app/cron.php
 * or let the host fetch https://deine-domain/cron.php?key=CRON_KEY (see README).
 */
if (!defined('ROOT')) {
    require __DIR__ . '/bootstrap.php';
}
set_setting('last_cron', date('Y-m-d H:i:s'));
foreach (run_mail_jobs() as $line) {
    echo $line, "\n";
}
echo "ok\n";
