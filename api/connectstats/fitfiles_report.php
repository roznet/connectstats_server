<?php
/*
 *  MIT Licence
 *
 *  Copyright (c) 2026 Brice Rosenzweig.
 *
 *  Permission is hereby granted, free of charge, to any person obtaining a copy
 *  of this software and associated documentation files (the "Software"), to deal
 *  in the Software without restriction, including without limitation the rights
 *  to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 *  copies of the Software, and to permit persons to whom the Software is
 *  furnished to do so, subject to the following conditions:
 *
 *  The above copyright notice and this permission notice shall be included in all
 *  copies or substantial portions of the Software.
 *
 *  THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 *  IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 *  FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 *  AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 *  LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 *  OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 *  SOFTWARE.
 *
 */

/*
 * FIT files we don't have: who misses some and why, and how long Garmin's links last.
 * Read only.
 *
 * Usage: php fitfiles_report.php [options]   (from api/connectstats)
 *
 *   (no option)         Users of the app (see active_user_days) with files missing, most first
 *   --user=N            One cs_user_id: files and missing ones per month, and the reasons
 *   --link-lifetime     Downloads by the time since Garmin's notification: done, refused with 410, failed otherwise
 *   --months=N          Activities of the last N months (default: 3)
 *   --limit=N           Users listed (default: 50)
 *
 * Without --user it can read all of fitfiles (no index on the start time in the schema): run it at a quiet time.
 *
 * A file is missing when its fitfiles row has no asset. The reasons are in error_fitfiles
 * (skipped) and error_assets (failed), which runmaintenance.php prunes: older files have none left.
 */

include_once('../shared.php');

$options = getopt('', ['user:', 'months:', 'limit:', 'link-lifetime', 'help']);
if (isset($options['help'])) {
    echo "Usage: php fitfiles_report.php [--user=N | --link-lifetime] [--months=N] [--limit=N]\n";
    echo "Without --user it is a heavy read on production: run it at a quiet time.\n";
    exit(0);
}
$months = max(1, intval($options['months'] ?? 3));
$limit = max(1, intval($options['limit'] ?? 50));
$since = time() - $months * 30 * 86400;

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);
$sql = $process->sql;

/** The rows of a query, or stop: an empty report must not hide a failed query */
function rows($sql, $query) {
    $result = $sql->connection->query($query);
    if (!$result) {
        fprintf(STDERR, "ERROR: %s\n", $sql->connection->error);
        exit(1);
    }
    return $result->fetch_all(MYSQLI_ASSOC);
}

/** The file an error row is about: file_callback_one writes file_id or cbid */
const ERROR_FILE_ID = "CAST(JSON_UNQUOTE(IF(JSON_VALID(json), COALESCE(JSON_EXTRACT(json, '$.file_id'), JSON_EXTRACT(json, '$.cbid')), NULL)) AS UNSIGNED)";

/** [file_id => reason], the skip or else the last failure */
function reasons($sql, array $file_ids) {
    $found = [];
    foreach (['error_assets', 'error_fitfiles'] as $table) {
        if (!$file_ids || !$sql->table_exists($table)) {
            continue;
        }
        // One pass over a small table without keys
        $query = sprintf('SELECT %s AS file_id, message FROM `%s` HAVING file_id IN (%s) ORDER BY ts', ERROR_FILE_ID, $table, implode(',', $file_ids));
        foreach (rows($sql, $query) as $row) {
            // The same message comes once per try
            $found[$row['file_id']] = implode(', ', array_unique(explode(', ', $row['message'])));
        }
    }
    return $found;
}

if (isset($options['user'])) {
    $user = intval($options['user']);
    $use = rows($sql, sprintf('SELECT last_ts FROM users_usage WHERE cs_user_id = %d', $user));
    printf("User %d, last use of the app: %s\n", $user, $use[0]['last_ts'] ?? 'never');

    // Through activities, the table with an index on the user
    $files = rows($sql, sprintf(
        "SELECT f.file_id, f.asset_id, DATE_FORMAT(FROM_UNIXTIME(a.startTimeInSeconds), '%%Y-%%m') AS month
         FROM activities a JOIN fitfiles f ON f.file_id = a.file_id
         WHERE a.cs_user_id = %d AND a.startTimeInSeconds > %d ORDER BY a.startTimeInSeconds", $user, $since));
    $by_month = [];
    $missing = [];
    foreach ($files as $file) {
        $by_month[$file['month']] ??= [0, 0];
        $by_month[$file['month']][0]++;
        if (!$file['asset_id']) {
            $by_month[$file['month']][1]++;
            $missing[] = intval($file['file_id']);
        }
    }
    printf("%-8s %6s %8s\n", 'month', 'files', 'missing');
    foreach ($by_month as $month => [$n, $n_missing]) {
        printf("%-8s %6d %8d\n", $month, $n, $n_missing);
    }
    printf("%-8s %6d %8d\n", 'total', count($files), count($missing));

    $known = reasons($sql, $missing);
    $counts = [];
    foreach ($missing as $file_id) {
        $reason = $known[$file_id] ?? 'no reason recorded';
        $counts[$reason] = ($counts[$reason] ?? 0) + 1;
    }
    arsort($counts);
    foreach ($counts as $reason => $n) {
        printf("%6d  %s\n", $n, $reason);
    }
} elseif (isset($options['link-lifetime'])) {
    $bands = ['1 hour' => 3600, '6 hours' => 6 * 3600, '24 hours' => 86400, '2 days' => 2 * 86400, '3 days' => 3 * 86400,
              '7 days' => 7 * 86400, '14 days' => 14 * 86400, '30 days' => 30 * 86400];
    $case = 'CASE';
    foreach (array_values($bands) as $i => $seconds) {
        $case .= sprintf(' WHEN age <= %d THEN %d', $seconds, $i);
    }
    $case .= sprintf(' ELSE %d END', count($bands));

    $done = array_column(rows($sql, sprintf(
        "SELECT $case AS band, COUNT(*) AS n FROM (
             SELECT TIMESTAMPDIFF(SECOND, f.created_ts, a.created_ts) AS age
             FROM fitfiles f JOIN assets a ON a.asset_id = f.asset_id WHERE f.startTimeInSeconds > %d) t GROUP BY band", $since)), 'n', 'band');
    $failed = [];
    if ($sql->table_exists('error_assets')) {
        // Files we never got only: asking twice for a file we have can be refused for another reason
        $query = sprintf(
            "SELECT $case AS band, gone, COUNT(DISTINCT file_id) AS n FROM (
                 SELECT f.file_id, e.gone, TIMESTAMPDIFF(SECOND, f.created_ts, e.ts) AS age
                 FROM (SELECT %s AS file_id, ts, message LIKE '%%http=410%%' AS gone FROM error_assets) e
                 JOIN fitfiles f ON f.file_id = e.file_id WHERE f.asset_id IS NULL AND f.startTimeInSeconds > %d) t GROUP BY band, gone", ERROR_FILE_ID, $since);
        foreach (rows($sql, $query) as $row) {
            $failed[$row['gone']][$row['band']] = $row['n'];
        }
    }
    printf("%-14s %10s %10s %10s\n", 'after', 'done', '410', 'other');
    foreach (array_merge(array_keys($bands), ['']) as $i => $name) {
        printf("%-14s %10d %10d %10d\n", $name === '' ? 'later' : "up to $name", $done[$i] ?? 0, $failed[1][$i] ?? 0, $failed[0][$i] ?? 0);
    }
    echo "A file Garmin notified again has a newer link than its row says: a few late downloads don't show that links last.\n";
    echo "Failures of OAuth 1.0 downloads have no HTTP status: they are in 'other'.\n";
} else {
    $days = $process->active_user_days();
    $found = rows($sql, sprintf(
        'SELECT f.cs_user_id, COUNT(*) AS files, SUM(f.asset_id IS NULL) AS missing, MAX(u.last_ts) AS last_use
         FROM fitfiles f JOIN users_usage u ON u.cs_user_id = f.cs_user_id
         WHERE f.startTimeInSeconds > %d AND u.last_ts > NOW() - INTERVAL %d DAY
         GROUP BY f.cs_user_id HAVING missing > 0 ORDER BY missing DESC, f.cs_user_id', $since, $days));
    printf("%d users of the last %d days miss %d files of the last %d months\n", count($found), $days, array_sum(array_column($found, 'missing')), $months);
    printf("%10s %6s %8s  %s\n", 'cs_user_id', 'files', 'missing', 'last use');
    foreach (array_slice($found, 0, $limit) as $row) {
        printf("%10d %6d %8d  %s\n", $row['cs_user_id'], $row['files'], $row['missing'], $row['last_use']);
    }
}
exit(0);
?>
