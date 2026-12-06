<?php
declare(strict_types=1);

/** Minutes per action and per day that fit an energy level (1-5). */
function energy_limits(int $energy): array
{
    return [
        1 => [10, 20],
        2 => [15, 35],
        3 => [30, 60],
        4 => [60, 90],
        5 => [60, 120],
    ][max(1, min(5, $energy))];
}

/** Done actions per area in the current week. */
function area_stats(): array
{
    $ws = week_start() . ' 00:00:00';
    $out = [];
    foreach (rows('SELECT * FROM areas WHERE user_id = ? ORDER BY sort, id', [uid()]) as $a) {
        $a['done_week'] = (int) val(
            "SELECT COUNT(*) FROM actions WHERE area_id = ? AND status = 'done' AND done_at >= ?",
            [$a['id'], $ws]
        );
        $a['routine_week'] = (int) val(
            'SELECT COUNT(*) FROM routine_log l JOIN routines r ON r.id = l.routine_id WHERE r.area_id = ? AND l.day >= ?',
            [$a['id'], week_start()]
        );
        $a['open'] = (int) val("SELECT COUNT(*) FROM actions WHERE area_id = ? AND status = 'open' AND (due IS NULL OR due <= ?)", [$a['id'], today()]);
        $a['progress'] = $a['weekly_target'] > 0 ? min(1, ($a['done_week'] + $a['routine_week']) / $a['weekly_target']) : 1;
        $out[] = $a;
    }
    return $out;
}

/** Picks up to three actions for today, fitting the check-in energy. */
function build_plan(string $day, ?int $mustActionId = null, array $exclude = []): array
{
    $ci = row('SELECT * FROM checkins WHERE user_id = ? AND day = ?', [uid(), $day]);
    [$maxOne, $budget] = energy_limits((int) ($ci['energy'] ?? 3));

    $progress = [];
    foreach (area_stats() as $a) {
        $progress[(int) $a['id']] = $a['progress'];
    }

    $open = rows("SELECT * FROM actions WHERE user_id = ? AND status = 'open' AND (due IS NULL OR due <= ?) ORDER BY must DESC, created_at ASC", [uid(), $day]);
    $picked = [];
    $used = 0;
    $areasUsed = [];

    $take = function (array $a) use (&$picked, &$used, &$areasUsed) {
        $picked[] = (int) $a['id'];
        $used += (int) $a['minutes'];
        $areasUsed[(int) $a['area_id']] = true;
    };

    if ($mustActionId) {
        $m = row('SELECT * FROM actions WHERE id = ? AND user_id = ?', [$mustActionId, uid()]);
        if ($m) {
            $take($m);
        }
    }

    // Actions you scheduled for today (or that are overdue) always come in.
    foreach ($open as $a) {
        if ($a['due'] !== null && count($picked) < 6 && !in_array((int) $a['id'], $picked, true) && !in_array((int) $a['id'], $exclude, true)) {
            $take($a);
        }
    }

    // Order: musts first, then the area that lags most this week, then oldest.
    usort($open, function ($x, $y) use ($progress) {
        if ($x['must'] !== $y['must']) {
            return (int) $y['must'] <=> (int) $x['must'];
        }
        $px = $progress[(int) $x['area_id']] ?? 1;
        $py = $progress[(int) $y['area_id']] ?? 1;
        return $px <=> $py ?: strcmp($x['created_at'], $y['created_at']);
    });

    foreach ([true, false] as $spread) {
        foreach ($open as $a) {
            if (count($picked) >= 3) {
                break 2;
            }
            $id = (int) $a['id'];
            if (in_array($id, $picked, true) || in_array($id, $exclude, true)) {
                continue;
            }
            if ((int) $a['minutes'] > $maxOne || $used + (int) $a['minutes'] > $budget) {
                continue;
            }
            if ($spread && isset($areasUsed[(int) $a['area_id']])) {
                continue;
            }
            $take($a);
        }
    }

    q('DELETE FROM day_plan WHERE user_id = ? AND day = ?', [uid(), $day]);
    foreach ($picked as $i => $id) {
        q('INSERT INTO day_plan (user_id, day, action_id, sort) VALUES (?, ?, ?, ?)', [uid(), $day, $id, $i]);
    }
    return $picked;
}

/**
 * Days in a row with a check-in. Up to two missed days per week are forgiven (jokers).
 * Today does not break the streak before you checked in.
 */
function streak(): array
{
    $days = array_flip(array_column(rows('SELECT day FROM checkins WHERE user_id = ? ORDER BY day', [uid()]), 'day'));
    $today = today();
    $ws = week_start();
    $week = [];
    for ($i = 0; $i < 7; $i++) {
        $d = date('Y-m-d', strtotime("$ws +$i day"));
        $week[$d] = $d > $today ? 'future' : ($d === $today ? 'today' : 'none');
    }
    $cur = 0;
    $best = 0;
    $jokers = [];
    if ($days) {
        for ($t = strtotime((string) array_key_first($days)); ($d = date('Y-m-d', $t)) <= $today; $t = strtotime('+1 day', $t)) {
            $wk = week_start($d);
            if (isset($days[$d])) {
                $cur++;
                $st = 'done';
            } elseif ($d === $today) {
                $st = 'today';
            } elseif ($cur > 0 && ($jokers[$wk] ?? 0) < 2) {
                $jokers[$wk] = ($jokers[$wk] ?? 0) + 1;
                $st = 'joker';
            } else {
                $cur = 0;
                $st = 'miss';
            }
            $best = max($best, $cur);
            if (isset($week[$d])) {
                $week[$d] = $st;
            }
        }
    }
    return [
        'days'        => $cur,
        'best'        => $best,
        'jokers_left' => max(0, 2 - ($jokers[$ws] ?? 0)),
        'week'        => array_map(fn ($d, $st) => ['day' => $d, 's' => $st], array_keys($week), array_values($week)),
    ];
}

/** Adds an action to today's plan when it is scheduled for today and the day is already planned. */
function plan_if_today(int $id, ?string $due): void
{
    $day = today();
    if ($due !== null && $due <= $day && val('SELECT COUNT(*) FROM checkins WHERE user_id = ? AND day = ?', [uid(), $day])
        && !val('SELECT COUNT(*) FROM day_plan WHERE day = ? AND action_id = ?', [$day, $id])) {
        q('INSERT INTO day_plan (user_id, day, action_id, sort) VALUES (?, ?, ?, ?)', [uid(), $day, $id, (int) val('SELECT COUNT(*) FROM day_plan WHERE user_id = ? AND day = ?', [uid(), $day])]);
    }
}

/** Everything the calendar shows for one month. */
function calendar_month(string $ym): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
        $ym = date('Y-m');
    }
    $from = "$ym-01";
    $to = date('Y-m-t', strtotime($from));
    $days = [];
    for ($t = strtotime($from); ($d = date('Y-m-d', $t)) <= $to; $t = strtotime('+1 day', $t)) {
        $days[$d] = ['checkin' => null, 'done' => [], 'due' => [], 'routines' => 0, 'reflection' => null, 'deadlines' => []];
    }
    foreach (rows('SELECT day, energy, mood, sleep, must_text FROM checkins WHERE user_id = ? AND day BETWEEN ? AND ?', [uid(), $from, $to]) as $c) {
        $days[$c['day']]['checkin'] = ['energy' => (int) $c['energy'], 'mood' => $c['mood'], 'sleep' => $c['sleep'] === null ? null : (float) $c['sleep'], 'must' => $c['must_text']];
    }
    foreach (rows("SELECT * FROM actions WHERE user_id = ? AND status = 'done' AND done_at BETWEEN ? AND ? ORDER BY done_at", [uid(), "$from 00:00:00", "$to 23:59:59"]) as $a) {
        $days[substr($a['done_at'], 0, 10)]['done'][] = action_row($a);
    }
    foreach (rows("SELECT * FROM actions WHERE user_id = ? AND status = 'open' AND due BETWEEN ? AND ? ORDER BY must DESC, id", [uid(), $from, $to]) as $a) {
        $days[$a['due']]['due'][] = action_row($a);
    }
    foreach (rows('SELECT l.day, COUNT(*) AS n FROM routine_log l JOIN routines r ON r.id = l.routine_id WHERE r.user_id = ? AND l.day BETWEEN ? AND ? GROUP BY l.day', [uid(), $from, $to]) as $r) {
        $days[$r['day']]['routines'] = (int) $r['n'];
    }
    foreach (rows('SELECT * FROM reflections WHERE user_id = ? AND day BETWEEN ? AND ?', [uid(), $from, $to]) as $r) {
        $days[$r['day']]['reflection'] = ['rating' => (int) $r['rating'], 'text' => $r['text']];
    }
    foreach (rows("SELECT id, area_id, result, deadline FROM goals WHERE user_id = ? AND status = 'active' AND deadline BETWEEN ? AND ?", [uid(), $from, $to]) as $g) {
        $days[$g['deadline']]['deadlines'][] = ['id' => (int) $g['id'], 'area_id' => (int) $g['area_id'], 'result' => $g['result']];
    }
    return ['month' => $ym, 'days' => $days];
}

function action_row(array $a): array
{
    return [
        'id'      => (int) $a['id'],
        'area_id' => (int) $a['area_id'],
        'goal_id' => $a['goal_id'] === null ? null : (int) $a['goal_id'],
        'title'   => $a['title'],
        'minutes' => (int) $a['minutes'],
        'must'    => (bool) $a['must'],
        'status'  => $a['status'],
        'done_at' => $a['done_at'],
        'due'     => $a['due'] ?? null,
    ];
}

/** Everything the front end shows, in one response. */
function app_state(): array
{
    $day = today();
    $me = me();
    $plan = rows(
        'SELECT a.* FROM day_plan p JOIN actions a ON a.id = p.action_id WHERE p.user_id = ? AND p.day = ? ORDER BY p.sort',
        [uid(), $day]
    );
    $goals = [];
    foreach (rows("SELECT * FROM goals WHERE user_id = ? AND status = 'active' ORDER BY created_at", [uid()]) as $g) {
        $g['id'] = (int) $g['id'];
        $g['area_id'] = (int) $g['area_id'];
        $g['purpose'] = array_values(array_filter(array_map('trim', explode("\n", (string) $g['purpose']))));
        $g['total'] = (int) val('SELECT COUNT(*) FROM actions WHERE goal_id = ?', [$g['id']]);
        $g['done'] = (int) val("SELECT COUNT(*) FROM actions WHERE goal_id = ? AND status = 'done'", [$g['id']]);
        $goals[] = $g;
    }
    $logged = array_flip(array_map('intval', array_column(rows('SELECT l.routine_id FROM routine_log l JOIN routines r ON r.id = l.routine_id WHERE r.user_id = ? AND l.day = ?', [uid(), $day]), 'routine_id')));
    $routines = array_map(fn ($r) => [
        'id'      => (int) $r['id'],
        'area_id' => (int) $r['area_id'],
        'title'   => $r['title'],
        'done'    => isset($logged[(int) $r['id']]),
    ], rows('SELECT * FROM routines WHERE user_id = ? AND active = 1 ORDER BY area_id, sort, id', [uid()]));

    $areas = array_map(fn ($a) => [
        'id'            => (int) $a['id'],
        'name'          => $a['name'],
        'color'         => $a['color'],
        'weekly_target' => (int) $a['weekly_target'],
        'done_week'     => $a['done_week'] + $a['routine_week'],
        'open'          => $a['open'],
    ], area_stats());

    $history = rows('SELECT c.day, c.energy, c.mood, r.rating FROM checkins c LEFT JOIN reflections r ON r.user_id = c.user_id AND r.day = c.day WHERE c.user_id = ? AND c.day >= ? ORDER BY c.day', [uid(), date('Y-m-d', strtotime('-13 days'))]);
    $daily = row("SELECT content FROM coach_messages WHERE user_id = ? AND kind = 'daily' AND created_at >= ? ORDER BY id DESC LIMIT 1", [uid(), $day . ' 00:00:00']);

    return [
        'today'       => $day,
        'user_name'   => $me['name'] ?: 'du',
        'me'          => ['id' => (int) $me['id'], 'name' => $me['name'], 'email' => $me['email'], 'role' => $me['role'], 'prefs' => user_prefs($me)],
        'users'       => $me['role'] === 'admin' ? array_map(fn ($u) => [
            'id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'active' => (bool) $u['active'],
            'invited' => $u['password_hash'] === '', 'last_seen' => $u['last_seen'],
        ], rows('SELECT * FROM users ORDER BY id')) : [],
        'mail'        => ['smtp' => (string) cfg('smtp_host') !== '', 'cron' => (string) cfg('cron_key') !== '', 'last_cron' => setting('last_cron')],
        'app_name'    => cfg('app_name'),
        'checkin'     => row('SELECT * FROM checkins WHERE user_id = ? AND day = ?', [uid(), $day]),
        'plan'        => array_map('action_row', $plan),
        'areas'       => $areas,
        'goals'       => $goals,
        'actions'     => array_map('action_row', rows("SELECT * FROM actions WHERE user_id = ? AND (status = 'open' OR done_at >= ? OR goal_id IN (SELECT id FROM goals WHERE status = 'active')) ORDER BY must DESC, created_at", [uid(), week_start() . ' 00:00:00'])),
        'goals_done'  => array_map(fn ($g) => ['id' => (int) $g['id'], 'area_id' => (int) $g['area_id'], 'result' => $g['result'], 'done_at' => $g['done_at']], rows("SELECT * FROM goals WHERE user_id = ? AND status = 'done' ORDER BY done_at DESC LIMIT 20", [uid()])),
        'week_start'  => week_start(),
        'routines'    => $routines,
        'inbox'       => array_map(fn ($i) => ['id' => (int) $i['id'], 'text' => $i['text']], rows('SELECT * FROM inbox WHERE user_id = ? ORDER BY id DESC', [uid()])),
        'streak'      => streak(),
        'history'     => $history,
        'reflection'  => row('SELECT * FROM reflections WHERE user_id = ? AND day = ?', [uid(), $day]),
        'reflections' => rows('SELECT * FROM reflections WHERE user_id = ? AND text IS NOT NULL AND text <> \'\' ORDER BY day DESC LIMIT 10', [uid()]),
        'coach'       => [
            'enabled' => coach_enabled(),
            'status'  => coach_status(),
            'daily'   => $daily['content'] ?? null,
            'chat'    => array_reverse(rows("SELECT role, content, created_at FROM coach_messages WHERE user_id = ? ORDER BY id DESC LIMIT 30", [uid()])),
        ],
    ];
}
