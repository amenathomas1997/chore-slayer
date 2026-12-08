<?php
/**
 * usage_feed.php: Chore Slayer usage totals for the owner's control panel at
 * fullcircleat.com (its "Chore Slayer usage" screen fetches this).
 *
 * Answers only with the secret key kept in app_kv 'usage_feed_key', sent as
 * "Authorization: Bearer <key>". Returns totals only: no names, family codes,
 * emails or ids.
 *
 * Left out of every count: the families listed in app_kv
 * 'stats_exclude_family_ids' (comma-separated: the owner's own family, the demo
 * family for app reviewers and test sign-ups), so the numbers are real people.
 *
 * ?days=7|30|90|365 sets how many days the totals and day-by-day table cover
 * (default 30). ?month=YYYY-MM instead returns that calendar month's totals
 * (the monthly email).
 */

define('CHORE_APP', true);
require __DIR__ . '/lib/helpers.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/push.php';
require __DIR__ . '/lib/usage.php';

// Days are counted in the app's own time zone, like everything else it stores.
date_default_timezone_set(config()['timezone'] ?? 'UTC');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$pdo = db();
push_install_schema();
usage_install_schema();

$key = (string) kv_get('usage_feed_key');
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$given = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : '';
if ($key === '' || $given === '' || !hash_equals($key, $given)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Not allowed.']);
    exit;
}

// Days of use are kept for 13 months, like the website's visitor counts.
try { $pdo->exec('DELETE FROM activity_days WHERE day < CURDATE() - INTERVAL 13 MONTH'); } catch (Throwable $e) {}

// Families that aren't real people (ids are UUIDs: keep only safe characters).
$ex = array_values(array_filter(array_map(
    fn ($v) => preg_replace('/[^0-9a-f-]/i', '', trim($v)),
    explode(',', (string) kv_get('stats_exclude_family_ids'))
)));
$q = fn (string $col) => $ex ? " AND $col NOT IN ('" . implode("','", $ex) . "')" : '';
$fam = $q('family_id');          // activity_days, push_devices
$famF = $q('f.id');              // families f
$famC = $q('c.family_id');       // children c

$one = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$range = fn (string $col, string $a, string $b) => "$col BETWEEN '$a' AND '$b 23:59:59'";
$d = fn (int $back) => date('Y-m-d', strtotime("-$back days"));
$today = date('Y-m-d');

// Families / kids active between two dates (inclusive).
$families = fn (string $a, string $b) => $one("SELECT COUNT(DISTINCT family_id) FROM activity_days WHERE " . $range('day', $a, $b) . $fam);
$kids = fn (string $a, string $b) => $one("SELECT COUNT(DISTINCT child_id) FROM activity_days WHERE child_id <> '' AND " . $range('day', $a, $b) . $fam);
$signups = fn (string $a, string $b) => $one("SELECT COUNT(*) FROM families f WHERE " . $range('f.created_at', $a, $b) . $famF);
$done = fn (string $a, string $b) => $one("SELECT COUNT(*) FROM completions x JOIN children c ON c.id = x.child_id WHERE " . $range('x.day', $a, $b) . $famC);
$added = fn (string $a, string $b) => $one("SELECT COUNT(*) FROM tasks t JOIN children c ON c.id = t.child_id WHERE t.parent_id IS NULL AND " . $range('t.created_at', $a, $b) . $famC);
$steps = fn (string $a, string $b) => $one("SELECT COUNT(*) FROM tasks t JOIN children c ON c.id = t.child_id WHERE t.parent_id IS NOT NULL AND " . $range('t.created_at', $a, $b) . $famC);
$reports = fn (string $a, string $b) => $one("SELECT COUNT(*) FROM reports r JOIN children c ON c.id = r.child_id WHERE " . $range('r.created_at', $a, $b) . $famC);
$platforms = function (string $a, string $b) use ($pdo, $range, $fam): array {
    $out = ['web' => 0, 'ios' => 0, 'android' => 0];
    $rows = $pdo->query("SELECT platform, COUNT(DISTINCT family_id) n FROM activity_days WHERE platform <> 'unknown' AND " . $range('day', $a, $b) . "$fam GROUP BY platform")->fetchAll();
    foreach ($rows as $r) {
        $out[$r['platform']] = (int) $r['n'];
    }
    return $out;
};
$leftOut = $ex ? $one("SELECT COUNT(*) FROM families WHERE id IN ('" . implode("','", $ex) . "')") : 0;

// ?month=YYYY-MM: totals for one calendar month (the monthly email).
$month = (string) ($_GET['month'] ?? '');
if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month)) {
    $first = "$month-01";
    $last = date('Y-m-t', strtotime($first));
    $prevFirst = date('Y-m-01', strtotime("$first -1 month"));
    $prevLast = date('Y-m-t', strtotime($prevFirst));
    $peak = $pdo->query("SELECT day, COUNT(DISTINCT family_id) n FROM activity_days WHERE " . $range('day', $first, $last) . "$fam GROUP BY day ORDER BY n DESC, day LIMIT 1")->fetch();
    echo json_encode([
        'ok' => true,
        'generated' => date('c'),
        'month' => $month,
        'families' => $families($first, $last),
        'families_before' => $families($prevFirst, $prevLast),
        'kids' => $kids($first, $last),
        'peak' => $peak ? ['day' => $peak['day'], 'families' => (int) $peak['n']] : null,
        'returning' => $one("SELECT COUNT(DISTINCT a.family_id) FROM activity_days a JOIN families f ON f.id = a.family_id
            WHERE f.created_at < '$first' AND " . $range('a.day', $first, $last) . $famF),
        'signed_up_before' => $one("SELECT COUNT(*) FROM families f WHERE f.created_at < '$first'" . $famF),
        'signups' => $signups($first, $last),
        'signups_before' => $signups($prevFirst, $prevLast),
        'families_end' => $one("SELECT COUNT(*) FROM families f WHERE f.created_at <= '$last 23:59:59'" . $famF),
        'done' => $done($first, $last),
        'added' => $added($first, $last),
        'steps_added' => $steps($first, $last),
        'reports' => $reports($first, $last),
        'platforms' => $platforms($first, $last),
    ]);
    exit;
}

$days = (int) ($_GET['days'] ?? 30);
$days = in_array($days, [7, 30, 90, 365], true) ? $days : 30;
$start = $d($days - 1);

$byDay = [];
$rows = fn (string $sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_KEY_PAIR);
$act = $rows("SELECT day, COUNT(DISTINCT family_id) FROM activity_days WHERE day >= '$start'$fam GROUP BY day");
$kidDay = $rows("SELECT day, COUNT(DISTINCT child_id) FROM activity_days WHERE child_id <> '' AND day >= '$start'$fam GROUP BY day");
$sign = $rows("SELECT DATE(f.created_at), COUNT(*) FROM families f WHERE f.created_at >= '$start'$famF GROUP BY DATE(f.created_at)");
$chk = $rows("SELECT x.day, COUNT(*) FROM completions x JOIN children c ON c.id = x.child_id WHERE x.day >= '$start'$famC GROUP BY x.day");
for ($i = 0; $i < $days; $i++) {
    $day = $d($i);
    $byDay[] = [
        'day' => $day,
        'families' => (int) ($act[$day] ?? 0),
        'kids' => (int) ($kidDay[$day] ?? 0),
        'signups' => (int) ($sign[$day] ?? 0),
        'done' => (int) ($chk[$day] ?? 0),
    ];
}

$devices = ['ios' => 0, 'android' => 0, 'web' => 0];
foreach ($pdo->query("SELECT platform, COUNT(DISTINCT family_id) n FROM push_devices WHERE 1=1$fam GROUP BY platform")->fetchAll() as $r) {
    $devices[$r['platform']] = (int) $r['n'];
}

echo json_encode([
    'ok' => true,
    'generated' => date('c'),
    'days' => $days,
    'active' => [
        'today' => $families($today, $today),
        'yesterday' => $families($d(1), $d(1)),
        'week' => $families($d(6), $today),
        'last_week' => $families($d(13), $d(7)),
        'month' => $families($d(29), $today),
        'last_month' => $families($d(59), $d(30)),
        'kids_today' => $kids($today, $today),
        'kids_week' => $kids($d(6), $today),
        'kids_month' => $kids($d(29), $today),
    ],
    'returning' => [
        'signed_up_before' => $one("SELECT COUNT(*) FROM families f WHERE f.created_at < '" . $d(6) . "'" . $famF),
        'active_this_week' => $one("SELECT COUNT(DISTINCT a.family_id) FROM activity_days a JOIN families f ON f.id = a.family_id
            WHERE f.created_at < '" . $d(6) . "' AND a.day >= '" . $d(6) . "'" . $famF),
    ],
    'accounts' => [
        'families' => $one("SELECT COUNT(*) FROM families f WHERE 1=1" . $famF),
        'kids' => $one("SELECT COUNT(*) FROM children c WHERE c.active = 1" . $famC),
        'new_today' => $signups($today, $today),
        'new_week' => $signups($d(6), $today),
        'new_last_week' => $signups($d(13), $d(7)),
        'new_month' => $signups($d(29), $today),
        'new_last_month' => $signups($d(59), $d(30)),
        'left_out' => $leftOut,
    ],
    'chores' => [
        'done_today' => $done($today, $today),
        'done_week' => $done($d(6), $today),
        'done_period' => $done($start, $today),
        'added_period' => $added($start, $today),
        'steps_added_period' => $steps($start, $today),
        'reports_period' => $reports($start, $today),
    ],
    'apps' => [
        'platforms_period' => $platforms($start, $today),
        'reminder_families' => $devices,
    ],
    'by_day' => $byDay,
]);
