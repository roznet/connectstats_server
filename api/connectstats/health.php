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
 * Garmin health data of one user, by hand (designs/health-mcp.md, "Health ingestion").
 *
 * Usage (from api/connectstats):
 *   php health.php <cs_user_id>                     show the state: flag, permission, rows per type, backfills
 *   php health.php <cs_user_id> --enable            turn the flag on (source 'admin')
 *   php health.php <cs_user_id> --disable           turn it off, keep the user's health data
 *   php health.php <cs_user_id> --delete            turn it off and DELETE the user's health data
 *   php health.php <cs_user_id> --backfill=N        ask Garmin for N more days of every health type,
 *                                                   before what was already requested. Garmin's
 *                                                   limit: 30 days back from today
 *   php health.php <cs_user_id> --rebuild           recompute health_daily from health_summaries
 *   php health.php --cleanup [--days=30]            daily cleanup: disconnected users, then delete
 *                                                   after --days, and rows of users without settings
 *
 * Nothing changes without --execute: it shows what it would do.
 */

include_once('../shared.php');

$options = [];
$args = [];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (preg_match('/^--(execute|help|enable|disable|delete|rebuild|cleanup)$/', $arg, $m)) {
        $options[$m[1]] = true;
    } else if (preg_match('/^--(backfill|days)=(\d+)$/', $arg, $m)) {
        $options[$m[1]] = intval($m[2]);
    } else {
        $args[] = $arg;
    }
}
$actions = array_intersect(['enable', 'disable', 'delete', 'rebuild', 'backfill'], array_keys($options));
$usage = "Usage: php health.php <cs_user_id> [--enable | --disable | --delete | --backfill=N | --rebuild] [--execute]\n"
       . "       php health.php --cleanup [--days=30] [--execute]\n";
if (isset($options['help']) || count($actions) > 1 || (isset($options['cleanup']) ? count($args) != 0 || count($actions) : count($args) != 1)) {
    echo $usage;
    exit(isset($options['help']) ? 0 : 1);
}
$execute = isset($options['execute']);

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);
$process->ensure_schema();
$health = $process->health();

if (isset($options['cleanup'])) {
    $days = $options['days'] ?? Health::DISCONNECTED_DAYS;
    $report = $health->cleanup($execute, $days);
    $list = function ($ids) { return count($ids) ? implode(',', $ids) : 'none'; };
    printf("%sNewly disconnected (no Garmin credentials): %s\n", $execute ? '' : '[dry run] ', $list($report['disconnected']));
    printf("Back after a disconnection: %s\n", $list($report['reconnected']));
    printf("Disconnected for over %d days (data deleted, flag off): %s\n", $days, $list($report['expired']));
    printf("Health rows of users without settings (deleted): %s\n", $list($report['orphans']));
    if ($execute) {
        printf("Deleted %d summaries, %d daily rows\n", $report['deleted']['summaries'], $report['deleted']['daily']);
    } else {
        echo "Nothing changed: run with --execute\n";
    }
    exit($report['ok'] ? 0 : 1);
}

$cs_user_id = intval($args[0]);
$user = $process->sql->query_first_row(sprintf('SELECT cs_user_id, userId, created_ts FROM users WHERE cs_user_id = %d', $cs_user_id));
if (!$user) {
    printf("No user %d\n", $cs_user_id);
    exit(1);
}

$show = function () use ($process, $health, $cs_user_id, $user) {
    $settings = $health->settings($cs_user_id);
    $granted = $process->oauth2->has_permission($user['userId'], $health->permission_name());
    $history = $process->oauth2->has_permission($user['userId'], Backfill::PERMISSION);
    $yes = function ($v) { return $v === NULL ? 'unknown' : ($v ? 'yes' : 'no'); };
    printf("User %d, OAuth 2.0 credentials: %s, permissions as of the last login: %s %s, %s %s\n", $cs_user_id,
           $process->oauth2->has_credentials($user['userId']) ? 'yes' : 'no',
           $health->permission_name(), $yes($granted), Backfill::PERMISSION, $yes($history));
    if ($settings) {
        printf("Flag: %s (source %s, enabled %s, disabled %s, disconnected %s)\n", $settings['enabled'] ? 'ON' : 'off',
               $settings['source'] ?? '-', $settings['enabled_ts'] ?? '-', $settings['disabled_ts'] ?? '-', $settings['disconnected_ts'] ?? '-');
    } else {
        echo "Flag: off (never set)\n";
    }
    $rows = $health->stored_by_type($cs_user_id);
    if (!$rows) {
        echo "  no health summary\n";
    }
    foreach ($rows as $r) {
        printf("  %-20s %6d records %8.1f KB  %s to %s\n", $r['type'], $r['n'], intval($r['bytes']) / 1024, $r['first'], $r['last']);
    }
    $daily = $health->daily_range($cs_user_id);
    printf("  health_daily: %d days%s\n", intval($daily['n'] ?? 0),
           intval($daily['n'] ?? 0) ? sprintf(', %s to %s, last changed %s', $daily['first'], $daily['last'], $daily['changed']) : '');
    $backfills = $process->sql->query_as_array(sprintf("SELECT * FROM backfills WHERE cs_user_id = %d AND kind IN ('%s') ORDER BY kind, seq",
                                                       $cs_user_id, implode("','", array_keys(Backfill::HEALTH_KINDS))));
    foreach ($backfills ?: [] as $b) {
        printf("  backfill %d %s #%d %s to %s: %s http=%s attempts=%d %s\n", $b['backfill_id'], $b['kind'], $b['seq'],
               date('Y-m-d', intval($b['start_ts'])), date('Y-m-d', intval($b['end_ts'])), $b['status'],
               $b['http_status'] ?? '-', intval($b['attempts']), $b['message'] ?? '');
    }
};
$show();

if (count($actions) == 0) {
    exit(0);
}
$action = reset($actions);
if (!$execute) {
    $what = [
        'enable' => 'turn the flag on',
        'disable' => 'turn the flag off and keep the health data above',
        'delete' => 'turn the flag off and delete all the health data above',
        'rebuild' => 'recompute health_daily from health_summaries',
        'backfill' => sprintf('ask Garmin for %d more days of each health type, at most %d days back from today', $options['backfill'] ?? 0, Backfill::HEALTH_MAX_DAYS),
    ];
    printf("Would %s. Nothing changed: run with --execute\n", $what[$action]);
    exit(0);
}

$ok = true;
switch ($action) {
    case 'enable':
        $ok = $health->enable($cs_user_id, 'admin');
        echo $ok ? "Flag on\n" : "Failed (no Garmin userId, or the write failed)\n";
        if ($ok && !$process->oauth2->has_credentials($user['userId'])) {
            printf("WARNING: no OAuth 2.0 credentials. Unless the user logs in, the daily cleanup turns the flag off and deletes the data after %d days\n",
                   Health::DISCONNECTED_DAYS);
        }
        break;
    case 'disable':
        $ok = $health->disable($cs_user_id);
        echo $ok ? "Flag off, the data is kept\n" : "Failed, nothing changed\n";
        break;
    case 'delete':
        $deleted = $health->delete_users([$cs_user_id]);
        $ok = $deleted !== false;
        echo $ok ? sprintf("Flag off, deleted %d summaries and %d daily rows\n", $deleted['summaries'], $deleted['daily']) : "Failed, nothing deleted\n";
        break;
    case 'rebuild':
        $n = $health->rebuild($cs_user_id);
        $ok = $n !== false;
        echo $ok ? sprintf("Recomputed %d days\n", $n) : "Failed\n";
        break;
    case 'backfill':
        $settings = $health->settings($cs_user_id);
        if (!$settings || !$settings['enabled']) {
            echo "The flag is off: what Garmin would send would be dropped. Enable first.\n";
            exit(1);
        }
        if (!$process->oauth2->has_credentials($user['userId'])) {
            echo "No OAuth 2.0 credentials: Garmin needs a Bearer token\n";
            exit(1);
        }
        try {
            foreach ($process->backfill()->start_health($cs_user_id, $user['userId'], max(1, $options['backfill'])) as $kind => list($from, $to, $n)) {
                if ($from == $to) {
                    printf("  %-12s nothing left to ask: Garmin goes back %d days at most\n", $kind, Backfill::HEALTH_MAX_DAYS);
                } else {
                    printf("  %-12s %s to %s: %d windows queued\n", $kind, date('Y-m-d', $from), date('Y-m-d', $to), $n);
                }
            }
        } catch (RuntimeException $e) {
            // Types already queued stay queued: shown below
            printf("Queue not reachable, not every type was queued: %s\n", $e->getMessage());
            $ok = false;
        }
        break;
}
$show();
exit($ok ? 0 : 1);
?>
