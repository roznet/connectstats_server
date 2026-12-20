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
 * Process again the Garmin pushes that are still in the cache tables without a processed_ts:
 * stored and answered 200, but their processing failed (designs/garmin-integration.md).
 *
 * Usage: php replay_failed_pushes.php [options]   (from api/garmin)
 *
 * Without --execute this only lists them. No personal data in the output: ids and counts.
 *
 * Options:
 *   --execute           Process them, oldest first, activities before files
 *   --min-age=N         Only pushes received more than N minutes ago (default 60), so that
 *                       one still waiting in the queue isn't processed twice
 *   --include-newer     Also the pushes skipped by default because an activity or file in them
 *                       was updated after the push: replaying could put back older data.
 *                       The check is on the row's ts, which any update changes (file link,
 *                       multisport parent), so a skipped push may hold nothing older
 *
 * Downloads and notifications go through the queue as usual. Garmin's callback URLs expire,
 * so the files of old pushes may not download; a backfill makes Garmin send them again.
 * The weekly maintenance deletes cache rows after 14 days: replay before that.
 * Exit code 1 if a push failed again.
 */

include_once('../shared.php');

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);

$options = getopt('', ['execute', 'min-age:', 'include-newer', 'help']);

if (isset($options['help'])) {
    echo "Usage: php replay_failed_pushes.php [--execute] [--min-age=MINUTES] [--include-newer]\n";
    echo "Without --execute, only lists the pushes.\n";
    exit(0);
}

$execute = isset($options['execute']);
$min_age = isset($options['min-age']) ? max(0, intval($options['min-age'])) : 60;
$include_newer = isset($options['include-newer']);

$process->ensure_schema();

// Same arguments as runactivities.php and runfitfiles.php
$tables = [
    'activities' => [['summaryId', 'startTimeInSeconds'], NULL],
    'fitfiles' => [['callbackURL', 'startTimeInSeconds', 'summaryId', 'fileType'], ['startTimeInSeconds', 'summaryId']],
];

function log_msg($fmt, ...$args) {
    global $execute;
    printf("%s%s: %s\n", $execute ? '' : '[DRY-RUN] ', date('Y-m-d H:i:s'), vsprintf($fmt, $args));
}

// The whole list first: replaying a push updates rows, which would make the next one look outdated
$pushes = [];
foreach (array_keys($tables) as $table) {
    $rows = $process->sql->query_as_array(sprintf(
        'SELECT cache_id, ts, json FROM cache_%s WHERE processed_ts IS NULL AND ts <= NOW() - INTERVAL %d MINUTE ORDER BY cache_id',
        $table, $min_age));
    foreach ($rows as $row) {
        $push = ['table' => $table, 'cache_id' => intval($row['cache_id']), 'ts' => $row['ts'], 'entries' => 0, 'present' => 0, 'newer' => 0];
        $data = json_decode($row['json'], true);
        foreach (is_array($data) ? $data : [] as $entries) {
            foreach (is_array($entries) ? $entries : [] as $entry) {
                $push['entries'] += 1;
                $found = $process->sql->query_first_row(sprintf(
                    "SELECT COUNT(*) AS n, SUM(ts > '%s') AS newer FROM `%s` WHERE summaryId = '%s'",
                    $process->sql->escape($row['ts']), $table, $process->sql->escape($entry['summaryId'] ?? '')));
                $push['present'] += intval($found['n']) > 0 ? 1 : 0;
                $push['newer'] += intval($found['newer']) > 0 ? 1 : 0;
            }
        }
        $pushes[] = $push;
    }
}

$counts = ['replayed' => 0, 'skipped' => 0, 'failed' => 0];
foreach ($pushes as $push) {
    $skip = $push['newer'] > 0 && !$include_newer;
    $result = $skip ? 'skipped, row updated since' : 'to replay';
    if ($skip) {
        $counts['skipped'] += 1;
    } else if (!$execute) {
        $counts['replayed'] += 1;
    } else {
        [$required, $unique_keys] = $tables[$push['table']];
        $ok = $process->process($push['table'], $push['cache_id'], $required, $unique_keys);
        $counts[$ok ? 'replayed' : 'failed'] += 1;
        $result = $ok ? 'replayed' : 'FAILED, see error_' . $push['table'];
    }
    log_msg('%s push %d of %s: %d entries, %d already stored: %s',
        $push['table'], $push['cache_id'], $push['ts'], $push['entries'], $push['present'], $result);
}

log_msg('%d pushes: %s %d, skipped %d, failed %d', count($pushes),
    $execute ? 'replayed' : 'to replay', $counts['replayed'], $counts['skipped'], $counts['failed']);
if ($counts['skipped'] > 0) {
    log_msg('Skipped: a row changed after the push, not always with newer data from Garmin. Check, then --include-newer replays them.');
}
if (!$execute) {
    log_msg('DRY RUN - nothing processed. Add --execute to run.');
}
exit($counts['failed'] > 0 ? 1 : 0);
?>
