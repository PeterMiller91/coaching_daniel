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

function area_ok(int $id): int
{
    if (!val('SELECT COUNT(*) FROM areas WHERE id = ?', [$id])) {
        fail('Unbekannter Lebensbereich.');
    }
    return $id;
}

if (!is_logged_in()) {
    fail('Bitte melde dich an.', 401);
}

$action = (string) ($_GET['a'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action === 'state' ? out(['ok' => true, 'state' => app_state()]) : fail('Unbekannte Anfrage.', 404);
}
if (!hash_equals($_SESSION['csrf'], (string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) {
    fail('Sitzung abgelaufen. Bitte Seite neu laden.', 403);
}
session_write_close();

$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
$now = date('Y-m-d H:i:s');
$day = today();

try {
    switch ($action) {
        case 'checkin.save':
            $energy = int_in($in, 'energy', 1, 5, 3);
            $mood = str_in($in, 'mood', 30);
            $sleep = max(0, min(14, (float) ($in['sleep'] ?? 7)));
            $meds = in_array($in['meds'] ?? '', ['ja', 'nein', 'entfällt'], true) ? $in['meds'] : 'entfällt';
            $must = str_in($in, 'must');
            q('DELETE FROM checkins WHERE day = ?', [$day]);
            q('INSERT INTO checkins (day, energy, mood, sleep, meds, must_text, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$day, $energy, $mood, $sleep, $meds, $must, $now]);
            $mustId = null;
            if ($must !== '') {
                $area = area_ok((int) ($in['must_area'] ?? 0));
                q('INSERT INTO actions (area_id, title, minutes, must, created_at) VALUES (?, ?, ?, 1, ?)', [$area, $must, int_in($in, 'must_minutes', 2, 120, 15), $now]);
                $mustId = insert_id();
            }
            build_plan($day, $mustId);
            break;

        case 'plan.regen':
            $current = array_map('intval', array_column(rows('SELECT action_id FROM day_plan WHERE day = ?', [$day]), 'action_id'));
            $keep = array_map('intval', array_column(rows("SELECT a.id FROM actions a WHERE a.id IN (" . (implode(',', $current) ?: '0') . ") AND a.status = 'done'"), 'id'));
            build_plan($day, null, array_diff($current, $keep));
            break;

        case 'plan.add':
            $id = (int) ($in['id'] ?? 0);
            if (row('SELECT id FROM actions WHERE id = ?', [$id]) && !val('SELECT COUNT(*) FROM day_plan WHERE day = ? AND action_id = ?', [$day, $id])) {
                q('INSERT INTO day_plan (day, action_id, sort) VALUES (?, ?, ?)', [$day, $id, (int) val('SELECT COUNT(*) FROM day_plan WHERE day = ?', [$day])]);
            }
            break;

        case 'plan.remove':
            q('DELETE FROM day_plan WHERE day = ? AND action_id = ?', [$day, (int) ($in['id'] ?? 0)]);
            break;

        case 'action.add':
            $title = str_in($in, 'title');
            if ($title === '') {
                fail('Bitte gib der Aktion einen Namen.');
            }
            $goal = isset($in['goal_id']) && $in['goal_id'] ? (int) $in['goal_id'] : null;
            q('INSERT INTO actions (area_id, goal_id, title, minutes, must, created_at) VALUES (?, ?, ?, ?, ?, ?)', [area_ok((int) ($in['area_id'] ?? 0)), $goal, $title, int_in($in, 'minutes', 1, 240, 10), empty($in['must']) ? 0 : 1, $now]);
            if (!empty($in['today'])) {
                q('INSERT INTO day_plan (day, action_id, sort) VALUES (?, ?, 99)', [$day, insert_id()]);
            }
            break;

        case 'action.update':
            $id = (int) ($in['id'] ?? 0);
            $a = row('SELECT * FROM actions WHERE id = ?', [$id]) ?? fail('Aktion nicht gefunden.', 404);
            q('UPDATE actions SET title = ?, minutes = ?, must = ? WHERE id = ?', [
                str_in($in, 'title') ?: $a['title'],
                int_in($in, 'minutes', 1, 240, (int) $a['minutes']),
                array_key_exists('must', $in) ? (empty($in['must']) ? 0 : 1) : (int) $a['must'],
                $id,
            ]);
            break;

        case 'action.done':
            q("UPDATE actions SET status = 'done', done_at = ? WHERE id = ?", [$now, (int) ($in['id'] ?? 0)]);
            break;

        case 'action.undo':
            q("UPDATE actions SET status = 'open', done_at = NULL WHERE id = ?", [(int) ($in['id'] ?? 0)]);
            break;

        case 'action.delete':
            q('DELETE FROM day_plan WHERE action_id = ?', [(int) ($in['id'] ?? 0)]);
            q('DELETE FROM actions WHERE id = ?', [(int) ($in['id'] ?? 0)]);
            break;

        case 'action.split':
            $id = (int) ($in['id'] ?? 0);
            $a = row('SELECT * FROM actions WHERE id = ?', [$id]) ?? fail('Aktion nicht gefunden.', 404);
            if (coach_enabled()) {
                $data = coach_json("Diese Aufgabe fühlt sich zu groß an: \"{$a['title']}\" ({$a['minutes']} Minuten). Zerlege sie in 2 bis 4 kleinere Schritte. Jeder beginnt mit einem konkreten Verb und dauert höchstens 10 Minuten; der erste höchstens 2 Minuten.\nFormat: {\"steps\":[{\"title\":\"...\",\"minutes\":5}]}", 'low');
                $steps = array_slice(array_filter((array) ($data['steps'] ?? []), fn ($s) => is_array($s) && trim((string) ($s['title'] ?? '')) !== ''), 0, 4);
            } else {
                $steps = [['title' => 'Nur die ersten 2 Minuten davon: ' . $a['title'], 'minutes' => 2]];
            }
            if (!$steps) {
                fail('Das hat nicht geklappt. Bitte nochmal versuchen.');
            }
            $planned = val('SELECT sort FROM day_plan WHERE day = ? AND action_id = ?', [$day, $id]);
            $newIds = [];
            foreach (array_values($steps) as $s) {
                q('INSERT INTO actions (area_id, goal_id, title, minutes, must, created_at) VALUES (?, ?, ?, ?, ?, ?)', [
                    $a['area_id'], $a['goal_id'], mb_substr(trim((string) $s['title']), 0, 255), max(1, min(30, (int) ($s['minutes'] ?? 5))), $a['must'], $now,
                ]);
                $newIds[] = insert_id();
            }
            if (coach_enabled()) {
                q('DELETE FROM day_plan WHERE action_id = ?', [$id]);
                q('DELETE FROM actions WHERE id = ?', [$id]);
            }
            if ($planned !== null) {
                q('DELETE FROM day_plan WHERE day = ? AND action_id = ?', [$day, $id]);
                q('INSERT INTO day_plan (day, action_id, sort) VALUES (?, ?, ?)', [$day, $newIds[0], (int) $planned]);
            }
            out(['ok' => true, 'first' => $newIds[0], 'state' => app_state()]);

        case 'goal.save':
            $result = str_in($in, 'result');
            if ($result === '') {
                fail('Bitte beschreibe das Ergebnis.');
            }
            $purpose = implode("\n", array_slice(array_filter(array_map('trim', explode("\n", (string) ($in['purpose'] ?? '')))), 0, 6));
            $deadline = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in['deadline'] ?? '')) ? $in['deadline'] : null;
            $area = area_ok((int) ($in['area_id'] ?? 0));
            if (!empty($in['id'])) {
                q('UPDATE goals SET area_id = ?, result = ?, purpose = ?, role = ?, deadline = ? WHERE id = ?', [$area, $result, $purpose, str_in($in, 'role', 120), $deadline, (int) $in['id']]);
            } else {
                q('INSERT INTO goals (area_id, result, purpose, role, deadline, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$area, $result, $purpose, str_in($in, 'role', 120), $deadline, $now]);
            }
            break;

        case 'goal.plan':
            $g = row('SELECT * FROM goals WHERE id = ?', [(int) ($in['id'] ?? 0)]) ?? fail('Ziel nicht gefunden.', 404);
            $area = val('SELECT name FROM areas WHERE id = ?', [$g['area_id']]);
            $open = (int) val("SELECT COUNT(*) FROM actions WHERE goal_id = ? AND status = 'open'", [$g['id']]);
            $data = coach_json(
                "Plane nach der RPM-Methode (Result, Purpose, Massive Action Plan) für eine Person mit ADHS.\n"
                . "Lebensbereich: $area\nErgebnis (Rohtext): {$g['result']}\nWarum (Rohtext): {$g['purpose']}\n"
                . 'Frist: ' . ($g['deadline'] ?: 'keine') . "\nHeute: $day. Bereits offene Aktionen zu diesem Ziel: $open.\n\n"
                . "1. Formuliere das Ergebnis konkret und messbar (max. 14 Wörter).\n"
                . "2. Gib 3 Gründe in der Ich-Form, emotional und persönlich, aus dem Warum abgeleitet.\n"
                . "3. Gib eine passende Rolle (Identität, max. 5 Wörter).\n"
                . "4. Plane die nächsten 2 Wochen als 6 bis 10 Aktionen: konkretes Verb, sichtbare Handlung, 2 bis 30 Minuten, die erste lächerlich leicht. Markiere 2 bis 3 als must (die wenigen, die am meisten bewirken).\n"
                . 'Format: {"result":"...","purpose":["..."],"role":"...","actions":[{"title":"...","minutes":10,"must":false}]}'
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
                q('INSERT INTO actions (area_id, goal_id, title, minutes, must, created_at) VALUES (?, ?, ?, ?, ?, ?)', [
                    $g['area_id'], $g['id'], mb_substr(trim((string) $s['title']), 0, 255), max(1, min(60, (int) ($s['minutes'] ?? 10))), empty($s['must']) ? 0 : 1, $now,
                ]);
            }
            break;

        case 'goal.archive':
            q("UPDATE goals SET status = 'archived' WHERE id = ?", [(int) ($in['id'] ?? 0)]);
            break;

        case 'routine.add':
            $title = str_in($in, 'title', 160);
            if ($title === '') {
                fail('Bitte gib der Routine einen Namen.');
            }
            q('INSERT INTO routines (area_id, title, sort) VALUES (?, ?, 99)', [area_ok((int) ($in['area_id'] ?? 0)), $title]);
            break;

        case 'routine.toggle':
            $rid = (int) ($in['id'] ?? 0);
            if (val('SELECT COUNT(*) FROM routine_log WHERE routine_id = ? AND day = ?', [$rid, $day])) {
                q('DELETE FROM routine_log WHERE routine_id = ? AND day = ?', [$rid, $day]);
            } else {
                q('INSERT INTO routine_log (routine_id, day) VALUES (?, ?)', [$rid, $day]);
            }
            break;

        case 'routine.delete':
            q('UPDATE routines SET active = 0 WHERE id = ?', [(int) ($in['id'] ?? 0)]);
            break;

        case 'area.update':
            $id = area_ok((int) ($in['id'] ?? 0));
            q('UPDATE areas SET weekly_target = ? WHERE id = ?', [int_in($in, 'weekly_target', 1, 50, 5), $id]);
            break;

        case 'inbox.add':
            $t = str_in($in, 'text');
            if ($t !== '') {
                q('INSERT INTO inbox (text, created_at) VALUES (?, ?)', [$t, $now]);
            }
            break;

        case 'inbox.delete':
            q('DELETE FROM inbox WHERE id = ?', [(int) ($in['id'] ?? 0)]);
            break;

        case 'inbox.assign':
            $item = row('SELECT * FROM inbox WHERE id = ?', [(int) ($in['id'] ?? 0)]) ?? fail('Notiz nicht gefunden.', 404);
            q('INSERT INTO actions (area_id, title, minutes, created_at) VALUES (?, ?, 10, ?)', [area_ok((int) ($in['area_id'] ?? 0)), $item['text'], $now]);
            q('DELETE FROM inbox WHERE id = ?', [$item['id']]);
            break;

        case 'inbox.sort':
            $items = rows('SELECT * FROM inbox ORDER BY id');
            if (!$items) {
                break;
            }
            $areas = rows('SELECT id, name FROM areas ORDER BY sort');
            $data = coach_json(
                "Ordne jede Notiz dem passenden Lebensbereich zu und formuliere sie als konkrete Aktion (beginnt mit Verb) mit geschätzten Minuten. Wenn eine Notiz keine Aufgabe ist, nimm area_id 0.\n"
                . 'Bereiche: ' . implode('; ', array_map(fn ($a) => "{$a['id']} = {$a['name']}", $areas)) . "\n"
                . 'Notizen: ' . implode('; ', array_map(fn ($i) => "{$i['id']} = {$i['text']}", $items)) . "\n"
                . 'Format: {"items":[{"id":1,"area_id":2,"title":"...","minutes":10}]}',
                'low'
            );
            $areaIds = array_map('intval', array_column($areas, 'id'));
            $n = 0;
            foreach ((array) ($data['items'] ?? []) as $it) {
                $iid = (int) ($it['id'] ?? 0);
                $aid = (int) ($it['area_id'] ?? 0);
                if (!in_array($aid, $areaIds, true) || !row('SELECT id FROM inbox WHERE id = ?', [$iid])) {
                    continue;
                }
                $title = mb_substr(trim((string) ($it['title'] ?? '')), 0, 255) ?: (string) val('SELECT text FROM inbox WHERE id = ?', [$iid]);
                q('INSERT INTO actions (area_id, title, minutes, created_at) VALUES (?, ?, ?, ?)', [$aid, $title, max(1, min(60, (int) ($it['minutes'] ?? 10))), $now]);
                q('DELETE FROM inbox WHERE id = ?', [$iid]);
                $n++;
            }
            out(['ok' => true, 'sorted' => $n, 'state' => app_state()]);

        case 'reflection.save':
            q('DELETE FROM reflections WHERE day = ?', [$day]);
            q('INSERT INTO reflections (day, rating, text) VALUES (?, ?, ?)', [$day, int_in($in, 'rating', 1, 5, 3), mb_substr(trim((string) ($in['text'] ?? '')), 0, 2000)]);
            break;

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
