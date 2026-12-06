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
    foreach (rows('SELECT * FROM areas ORDER BY sort, id') as $a) {
        $a['done_week'] = (int) val(
            "SELECT COUNT(*) FROM actions WHERE area_id = ? AND status = 'done' AND done_at >= ?",
            [$a['id'], $ws]
        );
        $a['routine_week'] = (int) val(
            'SELECT COUNT(*) FROM routine_log l JOIN routines r ON r.id = l.routine_id WHERE r.area_id = ? AND l.day >= ?',
            [$a['id'], week_start()]
        );
        $a['open'] = (int) val("SELECT COUNT(*) FROM actions WHERE area_id = ? AND status = 'open'", [$a['id']]);
        $a['progress'] = $a['weekly_target'] > 0 ? min(1, ($a['done_week'] + $a['routine_week']) / $a['weekly_target']) : 1;
        $out[] = $a;
    }
    return $out;
}

/** Picks up to three actions for today, fitting the check-in energy. */
function build_plan(string $day, ?int $mustActionId = null, array $exclude = []): array
{
    $ci = row('SELECT * FROM checkins WHERE day = ?', [$day]);
    [$maxOne, $budget] = energy_limits((int) ($ci['energy'] ?? 3));

    $progress = [];
    foreach (area_stats() as $a) {
        $progress[(int) $a['id']] = $a['progress'];
    }

    $open = rows("SELECT * FROM actions WHERE status = 'open' ORDER BY must DESC, created_at ASC");
    $picked = [];
    $used = 0;
    $areasUsed = [];

    $take = function (array $a) use (&$picked, &$used, &$areasUsed) {
        $picked[] = (int) $a['id'];
        $used += (int) $a['minutes'];
        $areasUsed[(int) $a['area_id']] = true;
    };

    if ($mustActionId) {
        $m = row('SELECT * FROM actions WHERE id = ?', [$mustActionId]);
        if ($m) {
            $take($m);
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

    q('DELETE FROM day_plan WHERE day = ?', [$day]);
    foreach ($picked as $i => $id) {
        q('INSERT INTO day_plan (day, action_id, sort) VALUES (?, ?, ?)', [$day, $id, $i]);
    }
    return $picked;
}

/** Days in a row with a check-in. Up to two missed days per week are forgiven (jokers). */
function streak(): array
{
    $days = array_flip(array_column(rows('SELECT day FROM checkins ORDER BY day DESC LIMIT 400'), 'day'));
    $t = strtotime(today());
    if (!isset($days[today()])) {
        $t = strtotime('-1 day', $t);
    }
    $n = 0;
    $jokersUsed = [];
    for ($i = 0; $i < 400; $i++) {
        $d = date('Y-m-d', $t);
        $wk = week_start($d);
        if (isset($days[$d])) {
            $n++;
        } elseif (($jokersUsed[$wk] ?? 0) < 2 && $n > 0) {
            $jokersUsed[$wk] = ($jokersUsed[$wk] ?? 0) + 1;
        } else {
            break;
        }
        $t = strtotime('-1 day', $t);
    }
    $thisWeek = 0;
    $first = $days ? min(array_keys($days)) : today();
    for ($d = max(week_start(), $first); $d < today(); $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        if (!isset($days[$d])) {
            $thisWeek++;
        }
    }
    return ['days' => $n, 'jokers_left' => max(0, 2 - $thisWeek)];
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
    ];
}

/** Everything the front end shows, in one response. */
function app_state(): array
{
    $day = today();
    $plan = rows(
        'SELECT a.* FROM day_plan p JOIN actions a ON a.id = p.action_id WHERE p.day = ? ORDER BY p.sort',
        [$day]
    );
    $goals = [];
    foreach (rows("SELECT * FROM goals WHERE status = 'active' ORDER BY created_at") as $g) {
        $g['id'] = (int) $g['id'];
        $g['area_id'] = (int) $g['area_id'];
        $g['purpose'] = array_values(array_filter(array_map('trim', explode("\n", (string) $g['purpose']))));
        $g['total'] = (int) val('SELECT COUNT(*) FROM actions WHERE goal_id = ?', [$g['id']]);
        $g['done'] = (int) val("SELECT COUNT(*) FROM actions WHERE goal_id = ? AND status = 'done'", [$g['id']]);
        $goals[] = $g;
    }
    $logged = array_flip(array_map('intval', array_column(rows('SELECT routine_id FROM routine_log WHERE day = ?', [$day]), 'routine_id')));
    $routines = array_map(fn ($r) => [
        'id'      => (int) $r['id'],
        'area_id' => (int) $r['area_id'],
        'title'   => $r['title'],
        'done'    => isset($logged[(int) $r['id']]),
    ], rows('SELECT * FROM routines WHERE active = 1 ORDER BY area_id, sort, id'));

    $areas = array_map(fn ($a) => [
        'id'            => (int) $a['id'],
        'name'          => $a['name'],
        'color'         => $a['color'],
        'weekly_target' => (int) $a['weekly_target'],
        'done_week'     => $a['done_week'] + $a['routine_week'],
        'open'          => $a['open'],
    ], area_stats());

    $history = rows('SELECT c.day, c.energy, c.mood, r.rating FROM checkins c LEFT JOIN reflections r ON r.day = c.day WHERE c.day >= ? ORDER BY c.day', [date('Y-m-d', strtotime('-13 days'))]);
    $daily = row("SELECT content FROM coach_messages WHERE kind = 'daily' AND created_at >= ? ORDER BY id DESC LIMIT 1", [$day . ' 00:00:00']);

    return [
        'today'       => $day,
        'user_name'   => cfg('user_name'),
        'app_name'    => cfg('app_name'),
        'checkin'     => row('SELECT * FROM checkins WHERE day = ?', [$day]),
        'plan'        => array_map('action_row', $plan),
        'areas'       => $areas,
        'goals'       => $goals,
        'actions'     => array_map('action_row', rows("SELECT * FROM actions WHERE status = 'open' OR done_at >= ? ORDER BY must DESC, created_at", [week_start() . ' 00:00:00'])),
        'routines'    => $routines,
        'inbox'       => array_map(fn ($i) => ['id' => (int) $i['id'], 'text' => $i['text']], rows('SELECT * FROM inbox ORDER BY id DESC')),
        'streak'      => streak(),
        'history'     => $history,
        'reflection'  => row('SELECT * FROM reflections WHERE day = ?', [$day]),
        'reflections' => rows('SELECT * FROM reflections WHERE text IS NOT NULL AND text <> \'\' ORDER BY day DESC LIMIT 10'),
        'coach'       => [
            'enabled' => coach_enabled(),
            'daily'   => $daily['content'] ?? null,
            'chat'    => array_reverse(rows("SELECT role, content, created_at FROM coach_messages ORDER BY id DESC LIMIT 30")),
        ],
    ];
}
