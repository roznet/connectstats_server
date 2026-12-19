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
 * Garmin backfill by hand, for users the automatic one doesn't cover (designs/backfill.md).
 *
 * Usage: php backfill.php <cs_user_id> [--days=N] [--execute]   (from api/connectstats)
 *
 * Shows the user's backfill windows. With --execute, and if the user has no initial backfill
 * yet, queues one over the last --days (default backfill_initial_days, 90), paced like the
 * automatic one. A user gets one initial backfill: run again, it changes nothing, unless it
 * was refused for lack of permission: then it's tried again, for the dates refused (or the
 * last --days if given, which replaces them).
 * The user needs OAuth 2.0 credentials, and Garmin's "historical data" permission for
 * Garmin to accept (412 otherwise). The permission shown is as of their last login.
 */

include_once('../shared.php');

// options before or after the user id (getopt stops at the first argument)
$options = [];
$args = [];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (preg_match('/^--(execute|help)$/', $arg, $m)) {
        $options[$m[1]] = true;
    } else if (preg_match('/^--days=(\d+)$/', $arg, $m)) {
        $options['days'] = $m[1];
    } else {
        $args[] = $arg;
    }
}
if (isset($options['help']) || count($args) != 1) {
    echo "Usage: php backfill.php <cs_user_id> [--days=N] [--execute]\n";
    exit(isset($options['help']) ? 0 : 1);
}

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);
$process->ensure_schema();
$backfill = $process->backfill();

$cs_user_id = intval($args[0]);
$user = $process->sql->query_first_row(sprintf('SELECT cs_user_id, userId, created_ts FROM users WHERE cs_user_id = %d', $cs_user_id));
if (!$user) {
    printf("No user %d\n", $cs_user_id);
    exit(1);
}
$oauth2 = $process->oauth2->has_credentials($user['userId']);
$granted = $process->oauth2->has_permission($user['userId'], Backfill::PERMISSION);
printf("User %d created %s, OAuth 2.0 credentials: %s, historical data permission: %s\n", $cs_user_id, $user['created_ts'],
       $oauth2 ? 'yes' : 'no', $granted === NULL ? 'unknown' : ($granted ? 'yes' : 'no'));

$print = function () use ($process, $cs_user_id) {
    $rows = $process->sql->query_as_array(sprintf('SELECT * FROM backfills WHERE cs_user_id = %d ORDER BY kind, seq', $cs_user_id));
    if (!$rows) {
        echo "  no backfill\n";
    }
    foreach ($rows as $r) {
        printf("  %d %s #%d %s to %s: %s http=%s attempts=%d %s\n", $r['backfill_id'], $r['kind'], $r['seq'],
               date('Y-m-d', intval($r['start_ts'])), date('Y-m-d', intval($r['end_ts'])), $r['status'],
               $r['http_status'] ?? '-', intval($r['attempts']), $r['message'] ?? '');
    }
};
$print();

if (!isset($options['execute'])) {
    exit(0);
}
if ($backfill->has_backfill($cs_user_id, Backfill::KIND_INITIAL)) {
    echo "Already has an initial backfill, nothing to do\n";
    exit(0);
}
if (!$oauth2) {
    echo "No OAuth 2.0 credentials: Garmin needs a Bearer token\n";
    exit(1);
}
$days = isset($options['days']) ? max(1, intval($options['days'])) : max(1, $backfill->initial_days());
$now = time(); // read once, so the range is exactly $days
$range = [$now - $days * 86400, $now];
if (!isset($options['days'])) {
    $range = $backfill->refused_range($cs_user_id, Backfill::KIND_INITIAL) ?? $range;
}
$n = $backfill->start($cs_user_id, $user['userId'], Backfill::KIND_INITIAL, $range[0], $range[1]);
printf("Queued %d windows from %s to %s\n", $n, date('Y-m-d', $range[0]), date('Y-m-d', $range[1]));
$print();
exit(0);
?>
