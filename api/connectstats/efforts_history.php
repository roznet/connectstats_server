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
 * Best efforts of the last 12 months, for users who asked for them in the app (lib/EffortsHistory.php,
 * designs/best-efforts.md, "For the app").
 *
 * Usage (from api/connectstats, in the app or worker container):
 *   php efforts_history.php --run                   one task's work, for the first user in line (the queue runs this)
 *   php efforts_history.php --status                who may ask, users by state, and the line
 *   php efforts_history.php --start=N               as if user N had asked in the app, whether they may or not
 *   php efforts_history.php --cleanup [--execute]   daily cleanup (worker's crontab). Without --execute it only counts
 *
 * Exit code: 0 done, 1 something failed, 2 usage.
 */

if (PHP_SAPI !== 'cli') {
    // This folder is served: nothing here may run over the web
    http_response_code(403);
    die;
}

include_once('../shared.php');

$args = array_slice($argv ?? [], 1);
$execute = in_array('--execute', $args, true);
$args = array_values(array_diff($args, ['--execute']));
if (count($args) != 1 || !preg_match('/^--(run|status|cleanup|start=([1-9]\d*))$/D', $args[0], $m) || ($execute && $m[1] !== 'cleanup')) {
    fwrite(STDERR, "Usage: php efforts_history.php --run | --status | --start=N | --cleanup [--execute]\n");
    exit(2);
}

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL, 1);
$process->ensure_schema();
$history = $process->efforts_history();

function failed($message) {
    fwrite(STDERR, "$message\n");
    exit(1);
}

switch ($m[1]) {
case 'run':
    exit($history->run() ? 0 : 1);

case 'status':
    $states = $process->sql->connection->query('SELECT history_state, COUNT(*) AS n FROM efforts_history GROUP BY history_state');
    $line = $process->sql->connection->query("SELECT * FROM efforts_history WHERE history_state IN ('processing', 'failed') ORDER BY history_state DESC, requested_at, cs_user_id LIMIT 50");
    if (!$states || !$line) {
        failed('Reading efforts_history failed');
    }
    $allowed = $process->users_in_setting(EffortsHistory::SETTING);
    printf("%s: %s\n", EffortsHistory::SETTING, $allowed === true ? 'everybody' : (count($allowed) ? implode(', ', $allowed) : 'nobody'));
    foreach ($states as $r) {
        printf("%-10s %d users\n", $r['history_state'], $r['n']);
    }
    foreach ($line as $r) {
        printf("user %d: %s, %d of %d files, asked %sZ, last moved %sZ%s%s\n", $r['cs_user_id'], $r['history_state'], $r['files_done'], $r['files_total'],
               gmdate('Y-m-d H:i', $r['requested_at']), gmdate('Y-m-d H:i', $r['updated_at']), $r['attempts'] ? ", {$r['attempts']} failed writes" : '',
               intval($r['by_hand']) ? ', started by hand' : ($history->is_offered($r['cs_user_id']) ? '' : ', paused: not in the setting'));
    }
    exit(0);

case 'cleanup':
    $counts = $history->cleanup($execute);
    if ($counts === false) {
        failed('Cleanup failed');
    }
    foreach ($counts as $what => $n) {
        printf("%s%s: %d\n", $execute ? '' : '[dry run] ', $what, $n);
    }
    exit(0);
}

$id = intval($m[2]);
$user = $process->sql->connection->query("SELECT 1 FROM users WHERE cs_user_id = $id");
if (!$user || !$user->num_rows) {
    failed("no user $id");
}
$status = $process->efforts_app()->start($id, true);
if ($status === false) {
    failed('Starting failed');
}
print(json_encode($status) . "\n");
