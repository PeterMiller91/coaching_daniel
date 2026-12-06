<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
start_session();

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $code = 400): never
{
    out(['error' => $msg], $code);
}

function str_in(array $in, string $k, int $max = 255): string
{
    return mb_substr(trim((string) ($in[$k] ?? '')), 0, $max);
}

function int_in(array $in, string $k, int $min, int $max, int $default): int
{
    $v = isset($in[$k]) ? (int) $in[$k] : $default;
    return max($min, min($max, $v));
}

/** Returns the row if it belongs to the current person, otherwise stops with 404. */
function own(string $table, int $id, string $what = 'Eintrag'): array
{
    return row("SELECT * FROM $table WHERE id = ? AND user_id = ?", [$id, uid()]) ?? fail("$what nicht gefunden.", 404);
}

function area_ok(int $id): int
{
    own('areas', $id, 'Lebensbereich');
    return $id;
}

function goal_ok(mixed $id): ?int
{
    if (!$id) {
        return null;
    }
    own('goals', (int) $id, 'Ziel');
    return (int) $id;
}

function admin_only(): void
{
    if (!is_admin()) {
        fail('Nur für Admins.', 403);
    }
}

function invite_mail(array $u, string $link): ?string
{
    if (!$u['email']) {
        return 'Keine E-Mail-Adresse hinterlegt. Schick den Link selbst weiter.';
    }
    $html = mail_layout('Du bist zu ' . cfg('app_name') . ' eingeladen', [
        mail_p('Hallo ' . h($u['name']) . ','),
        mail_p(h((string) (me()['name'] ?? '')) . ' hat dir ein Konto angelegt: Tages-Check-in, Ziele, Kalender und ein Coach für den Alltag mit ADHS.'),
        mail_p('Leg über den Knopf dein Passwort fest. Der Link gilt 14 Tage.', 'color:#5a6a64'),
    ], ['Passwort festlegen', $link]);
    try {
        send_mail($u['email'], 'Deine Einladung zu ' . cfg('app_name'), $html, mail_text($html));
        return null;
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
}

if (!is_logged_in()) {
    fail('Bitte melde dich an.', 401);
}

$action = (string) ($_GET['a'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    match ($action) {
        'state'    => out(['ok' => true, 'state' => app_state()]),
        'calendar' => out(['ok' => true, 'calendar' => calendar_month((string) ($_GET['m'] ?? ''))]),
        default    => fail('Unbekannte Anfrage.', 404),
    };
}
if (!hash_equals($_SESSION['csrf'], (string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) {
    fail('Sitzung abgelaufen. Bitte Seite neu laden.', 403);
}
session_write_close();

$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
$now = date('Y-m-d H:i:s');
$day = today();
$me = uid();

try {
    switch ($action) {
        // ---------- day ----------
        case 'checkin.save':
            $energy = int_in($in, 'energy', 1, 5, 3);
            $mood = str_in($in, 'mood', 30);
            $sleep = isset($in['sleep']) && $in['sleep'] !== '' ? max(0, min(14, (float) $in['sleep'])) : null;
            $must = str_in($in, 'must');
            q('DELETE FROM checkins WHERE user_id = ? AND day = ?', [$me, $day]);
            q('INSERT INTO checkins (user_id, day, energy, mood, sleep, must_text, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$me, $day, $energy, $mood, $sleep, $must, $now]);
            $mustId = null;
            if ($must !== '') {
                $area = area_ok((int) ($in['must_area'] ?? 0));
                q('INSERT INTO actions (user_id, area_id, title, minutes, must, created_at) VALUES (?, ?, ?, ?, 1, ?)', [$me, $area, $must, int_in($in, 'must_minutes', 2, 120, 15), $now]);
                $mustId = insert_id();
            }
            build_plan($day, $mustId);
            break;

        case 'plan.regen':
            $current = array_map('intval', array_column(rows('SELECT action_id FROM day_plan WHERE user_id = ? AND day = ?', [$me, $day]), 'action_id'));
            $keep = array_map('intval', array_column(rows("SELECT id FROM actions WHERE user_id = ? AND id IN (" . (implode(',', $current) ?: '0') . ") AND status = 'done'", [$me]), 'id'));
            build_plan($day, null, array_diff($current, $keep));
            break;

        case 'plan.add':
            $id = (int) own('actions', (int) ($in['id'] ?? 0), 'Aktion')['id'];
            if (!val('SELECT COUNT(*) FROM day_plan WHERE day = ? AND action_id = ?', [$day, $id])) {
                q('INSERT INTO day_plan (user_id, day, action_id, sort) VALUES (?, ?, ?, ?)', [$me, $day, $id, (int) val('SELECT COUNT(*) FROM day_plan WHERE user_id = ? AND day = ?', [$me, $day])]);
            }
            break;

        case 'plan.first':
            // Puts one planned action at the front, so it is the one "Jetzt" shows.
            $id = (int) own('actions', (int) ($in['id'] ?? 0), 'Aktion')['id'];
            $min = (int) val('SELECT COALESCE(MIN(sort), 0) FROM day_plan WHERE user_id = ? AND day = ?', [$me, $day]);
            q('DELETE FROM day_plan WHERE user_id = ? AND day = ? AND action_id = ?', [$me, $day, $id]);
            q('INSERT INTO day_plan (user_id, day, action_id, sort) VALUES (?, ?, ?, ?)', [$me, $day, $id, $min - 1]);
            break;

        case 'plan.remove':
            q('DELETE FROM day_plan WHERE user_id = ? AND day = ? AND action_id = ?', [$me, $day, (int) ($in['id'] ?? 0)]);
            break;

        // ---------- actions ----------
        case 'action.add':
            $title = str_in($in, 'title');
            if ($title === '') {
                fail('Bitte gib der Aktion einen Namen.');
            }
            $due = valid_date($in['due'] ?? null);
            q('INSERT INTO actions (user_id, area_id, goal_id, title, minutes, must, due, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
                $me, area_ok((int) ($in['area_id'] ?? 0)), goal_ok($in['goal_id'] ?? null), $title, int_in($in, 'minutes', 1, 240, 10), empty($in['must']) ? 0 : 1, $due, $now,
            ]);
            $newId = insert_id();
            if (!empty($in['today'])) {
                $sort = empty($in['first']) ? 99 : (int) val('SELECT COALESCE(MIN(sort), 0) FROM day_plan WHERE user_id = ? AND day = ?', [$me, $day]) - 1;
                q('INSERT INTO day_plan (user_id, day, action_id, sort) VALUES (?, ?, ?, ?)', [$me, $day, $newId, $sort]);
            } else {
                plan_if_today($newId, $due);
            }
            break;

        case 'action.update':
            $a = own('actions', (int) ($in['id'] ?? 0), 'Aktion');
            $id = (int) $a['id'];
            $due = array_key_exists('due', $in) ? valid_date($in['due']) : $a['due'];
            q('UPDATE actions SET title = ?, minutes = ?, must = ?, due = ? WHERE id = ?', [
                str_in($in, 'title') ?: $a['title'],
                int_in($in, 'minutes', 1, 240, (int) $a['minutes']),
                array_key_exists('must', $in) ? (empty($in['must']) ? 0 : 1) : (int) $a['must'],
                $due,
                $id,
            ]);
            if ($due !== null && $due > $day) {
                q('DELETE FROM day_plan WHERE user_id = ? AND day = ? AND action_id = ?', [$me, $day, $id]);
            } else {
                plan_if_today($id, $due);
            }
            break;

        case 'action.done':
            q("UPDATE actions SET status = 'done', done_at = ? WHERE id = ? AND user_id = ?", [$now, (int) ($in['id'] ?? 0), $me]);
            break;

        case 'action.undo':
            q("UPDATE actions SET status = 'open', done_at = NULL WHERE id = ? AND user_id = ?", [(int) ($in['id'] ?? 0), $me]);
            break;

        case 'action.delete':
            $id = (int) own('actions', (int) ($in['id'] ?? 0), 'Aktion')['id'];
            q('DELETE FROM day_plan WHERE action_id = ?', [$id]);
            q('DELETE FROM actions WHERE id = ?', [$id]);
            break;

        case 'action.split':
            $a = own('actions', (int) ($in['id'] ?? 0), 'Aktion');
            $id = (int) $a['id'];
            if (coach_enabled()) {
                $data = coach_json("Diese Aufgabe fühlt sich zu groß an: \"{$a['title']}\" ({$a['minutes']} Minuten). Zerlege sie in 2 bis 4 kleinere Schritte. Jeder beginnt mit einem konkreten Verb und dauert höchstens 10 Minuten; der erste höchstens 2 Minuten.\nFormat: {\"steps\":[{\"title\":\"...\",\"minutes\":5}]}", 'low');
                $steps = array_slice(array_filter((array) ($data['steps'] ?? []), fn ($s) => is_array($s) && trim((string) ($s['title'] ?? '')) !== ''), 0, 4);
            } else {
                $steps = [['title' => 'Nur die ersten 2 Minuten davon: ' . $a['title'], 'minutes' => 2]];
            }
            if (!$steps) {
                fail('Das hat nicht geklappt. Bitte nochmal versuchen.');
            }
            $planned = val('SELECT sort FROM day_plan WHERE user_id = ? AND day = ? AND action_id = ?', [$me, $day, $id]);
            $newIds = [];
            foreach (array_values($steps) as $s) {
                q('INSERT INTO actions (user_id, area_id, goal_id, title, minutes, must, due, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
                    $me, $a['area_id'], $a['goal_id'], mb_substr(trim((string) $s['title']), 0, 255), max(1, min(30, (int) ($s['minutes'] ?? 5))), $a['must'], $a['due'], $now,
                ]);
                $newIds[] = insert_id();
            }
            if (coach_enabled()) {
                q('DELETE FROM day_plan WHERE action_id = ?', [$id]);
                q('DELETE FROM actions WHERE id = ?', [$id]);
            }
            if ($planned !== null) {
                q('DELETE FROM day_plan WHERE user_id = ? AND day = ? AND action_id = ?', [$me, $day, $id]);
                q('INSERT INTO day_plan (user_id, day, action_id, sort) VALUES (?, ?, ?, ?)', [$me, $day, $newIds[0], (int) $planned]);
            }
            out(['ok' => true, 'first' => $newIds[0], 'state' => app_state()]);

        // ---------- goals ----------
        case 'goal.save':
            $result = str_in($in, 'result');
            if ($result === '') {
                fail('Bitte beschreibe das Ergebnis.');
            }
            $purpose = implode("\n", array_slice(array_filter(array_map('trim', explode("\n", (string) ($in['purpose'] ?? '')))), 0, 6));
            $deadline = valid_date($in['deadline'] ?? null);
            $area = area_ok((int) ($in['area_id'] ?? 0));
            if (!empty($in['id'])) {
                $gid = (int) own('goals', (int) $in['id'], 'Ziel')['id'];
                q('UPDATE goals SET area_id = ?, result = ?, purpose = ?, role = ?, deadline = ? WHERE id = ?', [$area, $result, $purpose, str_in($in, 'role', 120), $deadline, $gid]);
                q('UPDATE actions SET area_id = ? WHERE goal_id = ? AND user_id = ?', [$area, $gid, $me]);
            } else {
                q('INSERT INTO goals (user_id, area_id, result, purpose, role, deadline, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$me, $area, $result, $purpose, str_in($in, 'role', 120), $deadline, $now]);
                $gid = insert_id();
            }
            foreach (array_slice((array) ($in['actions'] ?? []), 0, 10) as $s) {
                $t = is_array($s) ? mb_substr(trim((string) ($s['title'] ?? '')), 0, 255) : '';
                if ($t === '') {
                    continue;
                }
                $due = valid_date($s['due'] ?? null);
                q('INSERT INTO actions (user_id, area_id, goal_id, title, minutes, due, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$me, $area, $gid, $t, max(1, min(120, (int) ($s['minutes'] ?? 10))), $due, $now]);
                plan_if_today(insert_id(), $due);
            }
            out(['ok' => true, 'id' => $gid, 'state' => app_state()]);

        case 'goal.done':
            q("UPDATE goals SET status = 'done', done_at = ? WHERE id = ? AND user_id = ?", [$now, (int) ($in['id'] ?? 0), $me]);
            break;

        case 'goal.archive':
            q("UPDATE goals SET status = 'archived' WHERE id = ? AND user_id = ?", [(int) ($in['id'] ?? 0), $me]);
            break;

        case 'goal.plan':
            $g = own('goals', (int) ($in['id'] ?? 0), 'Ziel');
            $area = val('SELECT name FROM areas WHERE id = ?', [$g['area_id']]);
            $existing = array_column(rows("SELECT title FROM actions WHERE goal_id = ? AND status = 'open'", [$g['id']]), 'title');
            $span = $g['deadline'] ? max(1, min(180, (int) round((strtotime($g['deadline']) - strtotime($day)) / 86400))) : 14;
            $data = coach_json(
                "Plane nach der RPM-Methode (Result, Purpose, Massive Action Plan) für eine Person mit ADHS.\n"
                . "Lebensbereich: $area\nErgebnis (Rohtext): {$g['result']}\nWarum (Rohtext): {$g['purpose']}\n"
                . 'Frist: ' . ($g['deadline'] ?: 'keine') . "\nHeute: $day. Planungszeitraum: $span Tage.\n"
                . 'Bereits geplante Aktionen (nicht wiederholen): ' . ($existing ? implode('; ', $existing) : 'keine') . "\n\n"
                . "1. Formuliere das Ergebnis konkret und messbar (max. 14 Wörter).\n"
                . "2. Gib 3 Gründe in der Ich-Form, emotional und persönlich, aus dem Warum abgeleitet.\n"
                . "3. Gib eine passende Rolle (Identität, max. 5 Wörter).\n"
                . "4. Plane 6 bis 10 Aktionen, verteilt über den Planungszeitraum: konkretes Verb, sichtbare Handlung, 2 bis 30 Minuten, die erste lächerlich leicht und für heute (day 0). day = Tage ab heute, höchstens $span. Höchstens 2 Aktionen pro Tag. Markiere 2 bis 3 als must (die wenigen, die am meisten bewirken).\n"
                . 'Format: {"result":"...","purpose":["..."],"role":"...","actions":[{"title":"...","minutes":10,"must":false,"day":0}]}'
            );
            q('UPDATE goals SET result = ?, purpose = ?, role = ? WHERE id = ?', [
                mb_substr(trim((string) ($data['result'] ?? $g['result'])), 0, 255) ?: $g['result'],
                implode("\n", array_slice(array_map(fn ($p) => mb_substr(trim((string) $p), 0, 200), (array) ($data['purpose'] ?? [])), 0, 5)) ?: $g['purpose'],
                mb_substr(trim((string) ($data['role'] ?? '')), 0, 120),
                $g['id'],
            ]);
            foreach (array_slice((array) ($data['actions'] ?? []), 0, 12) as $s) {
                if (!is_array($s) || trim((string) ($s['title'] ?? '')) === '') {
                    continue;
                }
                $due = date('Y-m-d', strtotime($day . ' +' . max(0, min($span, (int) ($s['day'] ?? 0))) . ' days'));
                q('INSERT INTO actions (user_id, area_id, goal_id, title, minutes, must, due, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
                    $me, $g['area_id'], $g['id'], mb_substr(trim((string) $s['title']), 0, 255), max(1, min(60, (int) ($s['minutes'] ?? 10))), empty($s['must']) ? 0 : 1, $due, $now,
                ]);
                plan_if_today(insert_id(), $due);
            }
            break;

        // ---------- routines, areas, inbox, reflection ----------
        case 'routine.add':
            $title = str_in($in, 'title', 160);
            if ($title === '') {
                fail('Bitte gib der Routine einen Namen.');
            }
            q('INSERT INTO routines (user_id, area_id, title, sort) VALUES (?, ?, ?, 99)', [$me, area_ok((int) ($in['area_id'] ?? 0)), $title]);
            break;

        case 'routine.toggle':
            $rid = (int) own('routines', (int) ($in['id'] ?? 0), 'Routine')['id'];
            if (val('SELECT COUNT(*) FROM routine_log WHERE routine_id = ? AND day = ?', [$rid, $day])) {
                q('DELETE FROM routine_log WHERE routine_id = ? AND day = ?', [$rid, $day]);
            } else {
                q('INSERT INTO routine_log (routine_id, day) VALUES (?, ?)', [$rid, $day]);
            }
            break;

        case 'routine.delete':
            q('UPDATE routines SET active = 0 WHERE id = ? AND user_id = ?', [(int) ($in['id'] ?? 0), $me]);
            break;

        case 'area.update':
            $id = area_ok((int) ($in['id'] ?? 0));
            q('UPDATE areas SET weekly_target = ? WHERE id = ?', [int_in($in, 'weekly_target', 1, 50, 5), $id]);
            break;

        case 'inbox.add':
            $t = str_in($in, 'text');
            if ($t !== '') {
                q('INSERT INTO inbox (user_id, text, created_at) VALUES (?, ?, ?)', [$me, $t, $now]);
            }
            break;

        case 'inbox.delete':
            q('DELETE FROM inbox WHERE id = ? AND user_id = ?', [(int) ($in['id'] ?? 0), $me]);
            break;

        case 'inbox.assign':
            $item = own('inbox', (int) ($in['id'] ?? 0), 'Notiz');
            q('INSERT INTO actions (user_id, area_id, title, minutes, created_at) VALUES (?, ?, ?, 10, ?)', [$me, area_ok((int) ($in['area_id'] ?? 0)), $item['text'], $now]);
            q('DELETE FROM inbox WHERE id = ?', [$item['id']]);
            break;

        case 'inbox.sort':
            $items = rows('SELECT * FROM inbox WHERE user_id = ? ORDER BY id', [$me]);
            if (!$items) {
                break;
            }
            $areas = rows('SELECT id, name FROM areas WHERE user_id = ? ORDER BY sort', [$me]);
            $data = coach_json(
                "Ordne jede Notiz dem passenden Lebensbereich zu und formuliere sie als konkrete Aktion (beginnt mit Verb) mit geschätzten Minuten. Wenn eine Notiz keine Aufgabe ist, nimm area_id 0.\n"
                . 'Bereiche: ' . implode('; ', array_map(fn ($a) => "{$a['id']} = {$a['name']}", $areas)) . "\n"
                . 'Notizen: ' . implode('; ', array_map(fn ($i) => "{$i['id']} = {$i['text']}", $items)) . "\n"
                . 'Format: {"items":[{"id":1,"area_id":2,"title":"...","minutes":10}]}',
                'low'
            );
            $areaIds = array_map('intval', array_column($areas, 'id'));
            $itemText = array_column($items, 'text', 'id');
            $n = 0;
            foreach ((array) ($data['items'] ?? []) as $it) {
                $iid = (int) ($it['id'] ?? 0);
                $aid = (int) ($it['area_id'] ?? 0);
                if (!in_array($aid, $areaIds, true) || !isset($itemText[$iid])) {
                    continue;
                }
                $title = mb_substr(trim((string) ($it['title'] ?? '')), 0, 255) ?: (string) $itemText[$iid];
                q('INSERT INTO actions (user_id, area_id, title, minutes, created_at) VALUES (?, ?, ?, ?, ?)', [$me, $aid, $title, max(1, min(60, (int) ($it['minutes'] ?? 10))), $now]);
                q('DELETE FROM inbox WHERE id = ?', [$iid]);
                unset($itemText[$iid]);
                $n++;
            }
            out(['ok' => true, 'sorted' => $n, 'state' => app_state()]);

        case 'reflection.save':
            q('DELETE FROM reflections WHERE user_id = ? AND day = ?', [$me, $day]);
            q('INSERT INTO reflections (user_id, day, rating, text) VALUES (?, ?, ?, ?)', [$me, $day, int_in($in, 'rating', 1, 5, 3), mb_substr(trim((string) ($in['text'] ?? '')), 0, 2000)]);
            break;

        // ---------- coach ----------
        case 'coach.daily':
            coach_daily();
            break;

        case 'coach.chat':
            $t = mb_substr(trim((string) ($in['text'] ?? '')), 0, 2000);
            if ($t === '') {
                fail('Schreib dem Coach eine Nachricht.');
            }
            coach_chat($t);
            break;

        case 'coach.test':
            $reply = coach_call([['role' => 'user', 'content' => 'Antworte nur mit: Verbindung steht.']], 'low');
            out(['ok' => true, 'message' => 'Der Coach antwortet: ' . mb_substr($reply, 0, 120)]);

        // ---------- my account ----------
        case 'me.update':
            $name = str_in($in, 'name', 80);
            if ($name === '') {
                fail('Bitte gib deinen Namen an.');
            }
            $email = null;
            if (str_in($in, 'email') !== '') {
                $email = valid_email(str_in($in, 'email')) ?? fail('Die E-Mail-Adresse sieht nicht richtig aus.');
                if (val('SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(?) AND id <> ?', [$email, $me])) {
                    fail('Diese E-Mail-Adresse nutzt schon jemand anderes.');
                }
            }
            if (val('SELECT COUNT(*) FROM users WHERE LOWER(name) = LOWER(?) AND id <> ?', [$name, $me])) {
                fail('Diesen Namen nutzt schon jemand anderes.');
            }
            q('UPDATE users SET name = ?, email = ? WHERE id = ?', [$name, $email, $me]);
            break;

        case 'me.password':
            $u = me();
            if (!password_verify((string) ($in['current'] ?? ''), $u['password_hash'])) {
                fail('Das aktuelle Passwort stimmt nicht.');
            }
            $pw = (string) ($in['password'] ?? '');
            if (mb_strlen($pw) < 10) {
                fail('Das neue Passwort braucht mindestens 10 Zeichen.');
            }
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $me]);
            q('DELETE FROM remember_tokens WHERE user_id = ? AND hash <> ?', [$me, hash('sha256', (string) ($_COOKIE[REMEMBER_COOKIE] ?? ''))]);
            out(['ok' => true, 'state' => app_state(), 'message' => 'Passwort geändert. Andere Geräte sind jetzt abgemeldet.']);

        case 'me.prefs':
            $p = user_prefs(me());
            foreach (['mail_morning', 'mail_evening', 'mail_weekly'] as $k) {
                if (array_key_exists($k, $in)) {
                    $p[$k] = (bool) $in[$k];
                }
            }
            foreach (['morning_time', 'evening_time'] as $k) {
                if (isset($in[$k]) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $in[$k])) {
                    $p[$k] = (string) $in[$k];
                }
            }
            q('UPDATE users SET prefs = ? WHERE id = ?', [json_encode($p), $me]);
            break;

        case 'mail.test':
            $u = me();
            if (!$u['email']) {
                fail('Trag zuerst deine E-Mail-Adresse ein.');
            }
            $kind = (string) ($in['kind'] ?? 'morning');
            $m = match ($kind) {
                'evening' => mail_evening($u) ?? ['Test: Abend-Mail', mail_layout('Abend-Mail', [mail_p('Heute wäre keine Abend-Mail nötig gewesen: Du hast eingecheckt und deinen Rückblick schon geschrieben – oder es gibt noch keine Serie zu retten.')])],
                'weekly'  => mail_weekly($u),
                default   => mail_morning($u),
            };
            send_mail($u['email'], $m[0], $m[1], mail_text($m[1]));
            out(['ok' => true, 'message' => 'Gesendet an ' . $u['email'] . '. Schau auch im Spam-Ordner.']);

        // ---------- people (admins) ----------
        case 'user.invite':
            admin_only();
            $name = str_in($in, 'name', 80);
            if ($name === '') {
                fail('Bitte gib einen Namen an.');
            }
            $email = str_in($in, 'email') !== '' ? (valid_email(str_in($in, 'email')) ?? fail('Die E-Mail-Adresse sieht nicht richtig aus.')) : null;
            if (val('SELECT COUNT(*) FROM users WHERE LOWER(name) = LOWER(?)' . ($email ? ' OR LOWER(email) = LOWER(?)' : ''), $email ? [$name, $email] : [$name])) {
                fail('Name oder E-Mail-Adresse gibt es schon.');
            }
            $uid = create_user($name, $email, ($in['role'] ?? '') === 'admin' ? 'admin' : 'user', null);
            $link = base_url() . '?invite=' . issue_token($uid, 'invite');
            $err = invite_mail(row('SELECT * FROM users WHERE id = ?', [$uid]), $link);
            out(['ok' => true, 'link' => $link, 'message' => $err ?? "Einladung an $email gesendet.", 'state' => app_state()]);

        case 'user.link':
            admin_only();
            $u = row('SELECT * FROM users WHERE id = ?', [(int) ($in['id'] ?? 0)]) ?? fail('Person nicht gefunden.', 404);
            $kind = $u['password_hash'] === '' ? 'invite' : 'reset';
            $link = base_url() . '?' . $kind . '=' . issue_token((int) $u['id'], $kind);
            $err = $kind === 'invite' ? invite_mail($u, $link) : null;
            out(['ok' => true, 'link' => $link, 'message' => $kind === 'invite' ? ($err ?? 'Einladung erneut gesendet.') : 'Link zum Zurücksetzen erstellt. Er gilt 2 Stunden.', 'state' => app_state()]);

        case 'user.update':
            admin_only();
            $id = (int) ($in['id'] ?? 0);
            if ($id === $me) {
                fail('Deine eigene Rolle änderst du hier nicht. So sperrst du dich nicht versehentlich aus.');
            }
            $u = row('SELECT * FROM users WHERE id = ?', [$id]) ?? fail('Person nicht gefunden.', 404);
            q('UPDATE users SET role = ?, active = ? WHERE id = ?', [
                isset($in['role']) ? (($in['role'] === 'admin') ? 'admin' : 'user') : $u['role'],
                array_key_exists('active', $in) ? (empty($in['active']) ? 0 : 1) : (int) $u['active'],
                $id,
            ]);
            if (array_key_exists('active', $in) && empty($in['active'])) {
                q('DELETE FROM remember_tokens WHERE user_id = ?', [$id]);
            }
            break;

        case 'user.delete':
            admin_only();
            $id = (int) ($in['id'] ?? 0);
            if ($id === $me) {
                fail('Dein eigenes Konto kannst du hier nicht löschen.');
            }
            delete_user($id);
            break;

        default:
            fail('Unbekannte Aktion.', 404);
    }
} catch (RuntimeException $e) {
    fail($e->getMessage(), 502);
} catch (Throwable $e) {
    error_log('[kompass] ' . $e);
    fail('Interner Fehler. Details stehen im PHP-Fehlerlog.', 500);
}

out(['ok' => true, 'state' => app_state()]);
