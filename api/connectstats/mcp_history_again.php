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
 * Go through the FIT history again, of users who connected an AI client and whose history has ended
 * (lib/McpHistory.php). Once by hand after a deploy that calculates something new from the files, such as
 * a new ActivityEfforts::VERSION or ActivityTrack::VERSION, or the tracks' first deploy: a history that is `done` doesn't start again by itself.
 *
 * Usage (from api/connectstats, in the app or worker container):
 *   php mcp_history_again.php --user=N [--user=M ...] | --all [--execute]
 *
 * Without --execute this only says whose history it would start. The queue does the work, in tasks of a minute at
 * most: their logs give the files and the seconds. Files that are up to date are skipped. Until it ends, the tools
 * say that the history is being prepared. A history that is still running is left alone: its newest files may miss
 * what is new, so run this again for that user once it is done.
 * Exit code: 0 done, 1 something failed or was left alone, 2 usage.
 */

if (PHP_SAPI !== 'cli') {
    // This folder is served: nothing here may run over the web
    http_response_code(403);
    die;
}

include_once('../shared.php');

$execute = $all = false;
$ids = [];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--execute') {
        $execute = true;
    } else if ($arg === '--all') {
        $all = true;
    } else if (preg_match('/^--user=([1-9]\d*)$/D', $arg, $m)) {
        $ids[] = intval($m[1]);
    } else {
        $ids = [];
        $all = false;
        break;
    }
}
if ($all === (count($ids) > 0)) {
    fwrite(STDERR, "Usage: php mcp_history_again.php --user=N [--user=M ...] | --all [--execute]\n");
    exit(2);
}

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);
$process->ensure_schema();

$res = $process->sql->connection->query('SELECT cs_user_id, history_state FROM mcp_history' . ($all ? '' : ' WHERE cs_user_id IN (' . implode(',', $ids) . ')') . ' ORDER BY cs_user_id');
if (!$res) {
    fwrite(STDERR, "Reading mcp_history failed\n");
    exit(1);
}
$states = array_column($res->fetch_all(MYSQLI_ASSOC), 'history_state', 'cs_user_id');
$failed = false;
foreach ($all ? array_keys($states) : array_unique($ids) as $id) {
    $state = $states[$id] ?? NULL;
    if ($state !== 'done' && $state !== 'failed') {
        $said = $state === NULL ? 'never connected a client, nothing to do' : 'still running, left alone: run this again once it is done';
        $failed = true;
    } else if (!$execute) {
        $said = "$state, would start again";
    } else {
        $started = $process->mcp_history()->again($id);
        $said = $started ? 'started again' : 'NOT started';
        $failed = $failed || !$started;
    }
    printf("%sFIT history of user %d: %s\n", $execute ? '' : '[dry run] ', $id, $said);
}
printf("%d user(s)%s\n", count($all ? $states : array_unique($ids)), $execute ? '' : '. Nothing was changed: add --execute');
exit($failed ? 1 : 0);
