<?php
declare(strict_types=1);

/**
 * Sends one e-mail. Uses SMTP when smtp_host is set in config.php (PHPMailer from Composer),
 * otherwise the server's own mail() function. Throws RuntimeException with a German message.
 */
function send_mail(string $to, string $subject, string $html, string $text): void
{
    $from = (string) cfg('mail_from');
    if ($from === '') {
        $host = parse_url(base_url(), PHP_URL_HOST) ?: ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $from = 'kompass@' . preg_replace('/^(www|coaching)\./', '', (string) $host);
    }
    $fromName = (string) cfg('mail_from_name');

    if (file_exists(ROOT . '/vendor/autoload.php')) {
        require_once ROOT . '/vendor/autoload.php';
    }
    if (class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
        $m = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            if ((string) cfg('smtp_host') !== '') {
                $m->isSMTP();
                $m->Host = (string) cfg('smtp_host');
                $m->Port = (int) cfg('smtp_port');
                $m->SMTPAuth = (string) cfg('smtp_user') !== '';
                $m->Username = (string) cfg('smtp_user');
                $m->Password = (string) cfg('smtp_pass');
                $m->SMTPSecure = (string) cfg('smtp_secure') === 'ssl' ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                $m->Timeout = 20;
            } else {
                $m->isMail();
            }
            $m->CharSet = 'UTF-8';
            $m->setFrom($from, $fromName);
            $m->addAddress($to);
            $m->Subject = $subject;
            $m->isHTML(true);
            $m->Body = $html;
            $m->AltBody = $text;
            $m->send();
            return;
        } catch (\Throwable $e) {
            throw new RuntimeException('Die E-Mail konnte nicht gesendet werden: ' . $m->ErrorInfo);
        }
    }

    // Without Composer: plain mail() with a text and an HTML part.
    $b = 'k' . bin2hex(random_bytes(8));
    $headers = implode("\r\n", [
        'From: ' . mb_encode_mimeheader($fromName) . " <$from>",
        'MIME-Version: 1.0',
        "Content-Type: multipart/alternative; boundary=\"$b\"",
    ]);
    $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
        . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
        . "--$b--";
    if (!mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $body, $headers, '-f' . $from)) {
        throw new RuntimeException('Die E-Mail konnte nicht gesendet werden. Trag in config.php ein SMTP-Postfach ein (siehe README).');
    }
}

/** Wraps content in a simple, light e-mail layout. $blocks: list of HTML snippets. */
function mail_layout(string $title, array $blocks, ?array $button = null): string
{
    $btn = $button ? '<p style="margin:24px 0 8px"><a href="' . h($button[1]) . '" style="display:inline-block;background:#13201c;color:#ffffff;text-decoration:none;font-weight:600;padding:14px 22px;border-radius:10px">' . h($button[0]) . '</a></p>' : '';
    return '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>'
        . '<body style="margin:0;background:#f4f6f5;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#13201c">'
        . '<div style="max-width:560px;margin:0 auto;padding:24px 16px">'
        . '<div style="font-weight:800;font-size:18px;margin:0 0 14px"><span style="display:inline-block;width:12px;height:12px;border-radius:50%;background:#ff6b4a;margin-right:8px"></span>' . h((string) cfg('app_name')) . '</div>'
        . '<div style="background:#ffffff;border-radius:16px;padding:24px;line-height:1.55;font-size:16px">'
        . '<h1 style="font-size:22px;line-height:1.25;margin:0 0 14px">' . h($title) . '</h1>'
        . implode('', $blocks) . $btn
        . '</div><p style="font-size:13px;color:#5a6a64;margin:14px 4px">Diese E-Mails kannst du in der App unter Konto → E-Mails ein- und ausschalten.</p>'
        . '</div></body></html>';
}

function mail_p(string $text, string $style = ''): string
{
    return '<p style="margin:0 0 12px;' . $style . '">' . $text . '</p>';
}

function mail_list(array $items): string
{
    if (!$items) {
        return '';
    }
    return '<ul style="margin:0 0 14px;padding-left:20px">' . implode('', array_map(fn ($i) => '<li style="margin:4px 0">' . $i . '</li>', $items)) . '</ul>';
}

/** Plain-text version of an HTML mail. */
function mail_text(string $html): string
{
    $t = preg_replace(['/<br\s*\/?>/', '/<li[^>]*>/', '/<\/(p|h1|li|ul|div)>/', '/<a [^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/'], ["\n", '- ', "\n", '$2: $1'], $html);
    return trim(html_entity_decode(strip_tags((string) $t), ENT_QUOTES, 'UTF-8'));
}

const MAIL_TIPS = [
    'Fang mit dem kleinsten Schritt an. So klein, dass er fast lächerlich wirkt. Anfangen ist der schwerste Teil.',
    'Stell dir einen Timer auf 10 Minuten. Danach darfst du aufhören. Meistens willst du dann gar nicht mehr.',
    'Leg das Handy beim Arbeiten in einen anderen Raum. Aus den Augen, aus dem Kopf.',
    'Body Doubling hilft: Arbeite neben jemandem, auch per Videoanruf. Allein die Anwesenheit macht es leichter.',
    'Ein Gedanke kommt dazwischen? Park ihn in der App und mach weiter. Er ist nicht verloren.',
    'Erledigt ist besser als perfekt. 80 Prozent heute schlagen 100 Prozent irgendwann.',
    'Trink ein großes Glas Wasser, bevor du anfängst. Dein Gehirn braucht es.',
    'Verbinde eine neue Gewohnheit mit einer alten: nach dem Zähneputzen kurz in die App schauen.',
    'Langeweile ist kein Charakterfehler. Mach die Aufgabe interessanter: Musik, Wettrennen gegen die Uhr, neuer Ort.',
    'Mach Pausen, bevor du leer bist. 25 Minuten Fokus, 5 Minuten Bewegung.',
    'Wenn alles gleich wichtig wirkt: Was würde den Tag morgen leichter machen? Damit fängst du an.',
    'Schreib die Aufgabe so, dass sie mit einem Verb beginnt. „Steuer“ lähmt, „Steuerbrief öffnen“ geht.',
    'Ein unordentlicher Tag ist kein verlorener Tag. Ein Haken reicht, um ihn zu drehen.',
    'Belohn dich direkt nach dem Erledigen. Das Gehirn lernt über schnelle Belohnung, nicht über Vernunft.',
    'Du musst dich nicht motiviert fühlen, um anzufangen. Motivation kommt oft erst beim Machen.',
];

function mail_tip(): string
{
    return MAIL_TIPS[(int) date('z') % count(MAIL_TIPS)];
}

/** Morning mail: streak, what is planned for today, the next step of a goal, a tip. */
function mail_morning(array $u): array
{
    $name = $u['name'] ?: 'du';
    $st = streak();
    $day = today();
    $due = rows("SELECT * FROM actions WHERE user_id = ? AND status = 'open' AND due IS NOT NULL AND due <= ? ORDER BY due, must DESC LIMIT 5", [uid(), $day]);
    $goal = row("SELECT g.result, a.title, a.minutes FROM goals g JOIN actions a ON a.goal_id = g.id AND a.status = 'open' WHERE g.user_id = ? AND g.status = 'active' ORDER BY COALESCE(a.due, '9999'), a.must DESC, a.id LIMIT 1", [uid()]);

    $blocks = [];
    $checked = (bool) val('SELECT COUNT(*) FROM checkins WHERE user_id = ? AND day = ?', [uid(), $day]);
    $blocks[] = mail_p(match (true) {
        $checked => "🔥 <b>{$st['days']} " . ($st['days'] === 1 ? 'Tag' : 'Tage') . ' in Folge</b> – heute schon eingecheckt. Stark.',
        $st['days'] > 0 => "🔥 <b>{$st['days']} " . ($st['days'] === 1 ? 'Tag' : 'Tage') . ' in Folge.</b> Check heute ein und mach ' . ($st['days'] + 1) . ' daraus.',
        default => 'Heute ist ein guter Tag für einen Neuanfang. Ein Check-in dauert 30 Sekunden.',
    });
    if ($due) {
        $blocks[] = mail_p('<b>Für heute geplant:</b>', 'margin-bottom:4px');
        $blocks[] = mail_list(array_map(fn ($a) => h($a['title']) . ' <span style="color:#5a6a64">· ' . (int) $a['minutes'] . ' Min.' . ($a['due'] < $day ? ' · überfällig' : '') . '</span>', $due));
    }
    if ($goal) {
        $blocks[] = mail_p('<b>Nächster Schritt zu deinem Ziel</b> „' . h($goal['result']) . '“:<br>' . h($goal['title']) . ' <span style="color:#5a6a64">· ' . (int) $goal['minutes'] . ' Min.</span>');
    }
    $tip = mail_coach_line($u, 'morning') ?? mail_tip();
    $blocks[] = '<div style="background:#fff1ec;border-radius:12px;padding:14px 16px;margin:6px 0 0"><b style="color:#a8401f">Impuls für heute</b><br>' . h($tip) . '</div>';
    $subject = $st['days'] >= 2 ? "Tag " . ($st['days'] + 1) . " wartet, $name 🔥" : "Guten Morgen, $name – dein Tag in 3 Schritten";
    return [$subject, mail_layout("Guten Morgen, $name.", $blocks, ['Jetzt einchecken (30 Sek.)', base_url() . '#jetzt'])];
}

/** Evening mail: rescue the streak if there was no check-in, otherwise a short review prompt. */
function mail_evening(array $u): ?array
{
    $name = $u['name'] ?: 'du';
    $day = today();
    $st = streak();
    $checked = (bool) val('SELECT COUNT(*) FROM checkins WHERE user_id = ? AND day = ?', [uid(), $day]);
    if (!$checked) {
        if ($st['days'] < 1) {
            return null; // no streak to protect: no nagging
        }
        $blocks = [
            mail_p("Deine Serie steht bei <b>{$st['days']} " . ($st['days'] === 1 ? 'Tag' : 'Tagen') . '</b>. Ein Check-in reicht, um sie zu halten – auch jetzt am Abend.'),
            mail_p($st['jokers_left'] > 0 ? "Falls heute einfach nicht geht: Du hast noch {$st['jokers_left']} Joker diese Woche. Kein schlechtes Gewissen." : 'Kein Druck. Morgen ist ein neuer Tag.', 'color:#5a6a64'),
        ];
        return ["🔥 Deine Serie wartet, $name", mail_layout('30 Sekunden für deine Serie', $blocks, ['Schnell einchecken', base_url() . '#jetzt'])];
    }
    if (val('SELECT COUNT(*) FROM reflections WHERE user_id = ? AND day = ?', [uid(), $day])) {
        return null;
    }
    $done = (int) val("SELECT COUNT(*) FROM actions WHERE user_id = ? AND status = 'done' AND done_at >= ?", [uid(), "$day 00:00:00"]);
    $blocks = [
        mail_p($done > 0 ? "Heute hast du <b>$done " . ($done === 1 ? 'Sache' : 'Sachen') . '</b> erledigt. Das zählt.' : 'Auch Tage ohne Haken gehören dazu. Du hast eingecheckt – das ist schon ein Schritt.'),
        mail_p('Eine Frage, eine Minute: <b>Was lief heute gut?</b>'),
    ];
    return ["Was lief heute gut, $name?", mail_layout('Kurzer Tagesrückblick', $blocks, ['Rückblick schreiben', base_url() . '#kalender'])];
}

/** Sunday mail: the week in numbers and one focus for next week. */
function mail_weekly(array $u): array
{
    $name = $u['name'] ?: 'du';
    $ws = week_start();
    $st = streak();
    $checkins = (int) val('SELECT COUNT(*) FROM checkins WHERE user_id = ? AND day >= ?', [uid(), $ws]);
    $done = (int) val("SELECT COUNT(*) FROM actions WHERE user_id = ? AND status = 'done' AND done_at >= ?", [uid(), "$ws 00:00:00"]);
    $areas = array_map(fn ($a) => h($a['name']) . ': <b>' . ($a['done_week'] + $a['routine_week']) . ' von ' . (int) $a['weekly_target'] . '</b>', area_stats());
    $goals = rows("SELECT * FROM goals WHERE user_id = ? AND status = 'active' ORDER BY deadline IS NULL, deadline LIMIT 3", [uid()]);
    $good = rows("SELECT text FROM reflections WHERE user_id = ? AND day >= ? AND text <> '' ORDER BY day DESC LIMIT 2", [uid(), $ws]);

    $blocks = [mail_p("Diese Woche: <b>$checkins von 7 Tagen</b> eingecheckt, <b>$done " . ($done === 1 ? 'Aufgabe' : 'Aufgaben') . '</b> erledigt, Serie bei ' . $st['days'] . ' (Rekord ' . $st['best'] . ').')];
    $blocks[] = mail_p('<b>Deine Lebensbereiche</b>', 'margin-bottom:4px');
    $blocks[] = mail_list($areas);
    if ($goals) {
        $blocks[] = mail_p('<b>Deine Ziele</b>', 'margin-bottom:4px');
        $blocks[] = mail_list(array_map(function ($g) {
            $t = (int) val('SELECT COUNT(*) FROM actions WHERE goal_id = ?', [$g['id']]);
            $d = (int) val("SELECT COUNT(*) FROM actions WHERE goal_id = ? AND status = 'done'", [$g['id']]);
            return h($g['result']) . " <span style=\"color:#5a6a64\">· $d von $t Schritten</span>";
        }, $goals));
    }
    if ($good) {
        $blocks[] = mail_p('<b>Was gut lief</b>', 'margin-bottom:4px');
        $blocks[] = mail_list(array_map(fn ($r) => '„' . h($r['text']) . '“', $good));
    }
    $blocks[] = mail_p(mail_coach_line($u, 'weekly') ?? 'Für nächste Woche reicht ein Fokus: ein Ziel, ein nächster Schritt. Leg ihn dir jetzt schon auf Montag.');
    return ["Deine Woche, $name: $done erledigt, $checkins Check-ins", mail_layout('Dein Wochenrückblick', $blocks, ['Nächste Woche planen', base_url() . '#ziele'])];
}

/** A personal line from the coach, if it is set up. Never blocks a mail. */
function mail_coach_line(array $u, string $kind): ?string
{
    if (!coach_enabled()) {
        return null;
    }
    try {
        $ask = $kind === 'weekly'
            ? 'Schreib mir für die neue Woche 2 kurze Sätze: was gut lief und welcher eine Fokus nächste Woche hilft. Kein Gruß, keine Anrede.'
            : 'Schreib mir für heute Morgen 1–2 kurze, ermutigende Sätze mit einem konkreten Tipp, passend zu meiner Lage. Kein Gruß, keine Anrede.';
        $text = coach_call([['role' => 'user', 'content' => "<kontext>\n" . coach_context() . "\n</kontext>\n\n" . $ask]], 'low');
        return $text !== '' ? mb_substr($text, 0, 600) : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Sends the e-mails that are due now. Called every 15 minutes by the cron job.
 * Returns a short log of what happened.
 */
function run_mail_jobs(): array
{
    $log = [];
    $now = date('H:i');
    $day = today();
    foreach (rows("SELECT * FROM users WHERE active = 1 AND email IS NOT NULL AND email <> '' AND password_hash <> ''") as $u) {
        set_uid((int) $u['id']);
        $p = user_prefs($u);
        $jobs = [];
        if ($p['mail_morning'] && in_window($now, $p['morning_time'])) {
            $jobs['morning'] = fn () => mail_morning($u);
        }
        if ($p['mail_evening'] && in_window($now, $p['evening_time'])) {
            $jobs['evening'] = fn () => mail_evening($u);
        }
        if ($p['mail_weekly'] && date('N') === '7' && in_window($now, '18:00')) {
            $jobs['weekly'] = fn () => mail_weekly($u);
        }
        foreach ($jobs as $kind => $build) {
            if (val('SELECT COUNT(*) FROM email_log WHERE user_id = ? AND kind = ? AND day = ?', [$u['id'], $kind, $day])) {
                continue;
            }
            // Log first, so a slow or failing run never sends the same mail twice.
            q('INSERT INTO email_log (user_id, kind, day) VALUES (?, ?, ?)', [$u['id'], $kind, $day]);
            try {
                $m = $build();
                if ($m) {
                    send_mail($u['email'], $m[0], $m[1], mail_text($m[1]));
                    $log[] = "{$u['id']} $kind gesendet";
                } else {
                    $log[] = "{$u['id']} $kind nicht nötig";
                }
            } catch (Throwable $e) {
                $log[] = "{$u['id']} $kind Fehler: " . $e->getMessage();
                error_log('[kompass] mail ' . $kind . ': ' . $e->getMessage());
            }
        }
    }
    q('DELETE FROM email_log WHERE day < ?', [date('Y-m-d', strtotime('-30 days'))]);
    return $log;
}

/** True from the chosen time until 3 hours later (so a late cron run still sends, a broken one not at midnight). */
function in_window(string $now, string $at): bool
{
    if (!preg_match('/^\d{2}:\d{2}$/', $at)) {
        return false;
    }
    [$h, $m] = array_map('intval', explode(':', $at));
    $start = $h * 60 + $m;
    [$nh, $nm] = array_map('intval', explode(':', $now));
    $cur = $nh * 60 + $nm;
    return $cur >= $start && $cur < $start + 180;
}
