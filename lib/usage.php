<?php
/**
 * Usage counts for the owner (totals only, read by usage_feed.php).
 *
 * One row per family, kid and kind of device per day: the day a parent or a kid
 * used Chore Slayer, and whether it was the website, the iPhone/iPad app or the
 * Android app. Nothing else is kept: no pages, no times, no IP addresses.
 * Rows older than 13 months are removed by usage_feed.php.
 */

if (!defined('CHORE_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

function usage_install_schema(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS activity_days (
        day DATE NOT NULL,
        family_id CHAR(36) NOT NULL,
        child_id CHAR(36) NOT NULL DEFAULT '',
        platform VARCHAR(10) NOT NULL DEFAULT 'web',
        PRIMARY KEY (day, family_id, child_id, platform),
        INDEX idx_act_family (family_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Once: days before this log existed, taken from chores that were checked off.
    if (kv_get('activity_backfilled') === null) {
        kv_set('activity_backfilled', date('c'));
        $pdo->exec("INSERT IGNORE INTO activity_days (day, family_id, child_id, platform)
            SELECT DISTINCT x.day, c.family_id, x.child_id, 'unknown'
            FROM completions x JOIN children c ON c.id = x.child_id
            WHERE c.family_id IS NOT NULL");
    }
}

/** Which kind of device sent this request: 'ios', 'android' or 'web'. */
function usage_platform(): string
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (stripos($ua, 'CFNetwork') !== false || stripos($ua, 'Darwin/') !== false) {
        return 'ios';
    }
    if (stripos($ua, 'Dalvik') !== false || stripos($ua, 'okhttp') !== false) {
        return 'android';
    }
    return 'web';
}

/** Note that this family (and kid, if a kid is using it) used Chore Slayer today. Never fails a request. */
function note_activity(string $familyId, string $childId = ''): void
{
    static $done = [];
    $k = $familyId . '|' . $childId;
    if ($familyId === '' || isset($done[$k])) {
        return;
    }
    $done[$k] = true;
    try {
        db()->prepare('INSERT IGNORE INTO activity_days (day, family_id, child_id, platform) VALUES (?, ?, ?, ?)')
            ->execute([today(), $familyId, $childId, usage_platform()]);
    } catch (Throwable $e) {
        // Counting must never get in the way of the app.
    }
}
