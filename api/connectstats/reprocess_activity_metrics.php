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
 * Fill activity_metrics from the FIT files already stored (designs/health-mcp.md, step 8).
 * Import fills it for new files (runfitextract); this does the past ones, and refills rows
 * written by an older ActivityMetrics::VERSION.
 *
 * Usage: php reprocess_activity_metrics.php [options]   (from api/connectstats)
 *
 * Without --execute this only counts the files it would parse.
 *
 * Options:
 *   --execute           Parse the files and write activity_metrics
 *   --user=N            Only this cs_user_id (repeatable: --user=1 --user=2)
 *   --all-users         Every user with activities. Default: users active in the last
 *                       'active_user_days' (180), the same users whose FIT files are downloaded
 *   --limit=N           Max files to parse in this run (default: all). Files that give no row
 *                       don't count: they come back on every run, and would use up the limit
 *   --sleep-ms=N        Pause between files, to keep the load down on prod (default: 0)
 *   --fitsession        Also rewrite fitsession with the fitjson session, so old rows
 *                       (phpFITFileAnalysis: km, km/h, enums as numbers) get the format of
 *                       new ones. A file with current metrics is parsed too if its
 *                       fitsession is missing or in the old format. Never fetches weather
 *   --force             Parse files that already have current metrics
 *   --verbose           One line per file
 *
 * Files are reached through activities (indexed on cs_user_id on prod), then fitfiles and
 * assets by primary key: fitfiles and fitsession have no cs_user_id index (designs/health-mcp.md).
 * A file whose rows are at the current version is skipped, so a stopped run resumes where it
 * left off. Files without a session, or that fitjson can't read, give no row and are parsed
 * again on the next run. Damaged files (shorter than their header says) are read but never
 * parsed, also with --force: what was extracted from them before stays. The exit code is 1 only when a database write failed.
 */

include_once('../shared.php');

$options = getopt('', ['execute', 'user:', 'all-users', 'limit:', 'sleep-ms:', 'fitsession', 'force', 'verbose', 'help']);

if (isset($options['help'])) {
    echo "Usage: php reprocess_activity_metrics.php [--execute] [--user=N ...] [--all-users] [--limit=N] [--sleep-ms=N] [--fitsession] [--force] [--verbose]\n";
    echo "Without --execute, only counts the files to parse.\n";
    exit(0);
}

$execute = isset($options['execute']);
$users = isset($options['user']) ? array_map('intval', (array) $options['user']) : [];
$all_users = isset($options['all-users']);
$limit = isset($options['limit']) ? intval($options['limit']) : 0;
$sleep_ms = isset($options['sleep-ms']) ? intval($options['sleep-ms']) : 0;
$with_fitsession = isset($options['fitsession']);
/** True if fitsession has no row for the file, or one from phpFITFileAnalysis (sport is a number there, a name in fitjson) */
function needs_fitsession($process, $file_id) {
    $row = $process->sql->query_first_row(sprintf('SELECT json FROM fitsession WHERE file_id = %d', $file_id));
    $session = $row ? json_decode($row['json'], true) : NULL;
    return !is_array($session) || is_numeric($session['sport'] ?? NULL);
}

$force = isset($options['force']);
$verbose = isset($options['verbose']);

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);
$process->ensure_schema();

function log_msg($fmt, ...$args) {
    global $execute;
    printf("%s%s: %s\n", $execute ? '' : '[DRY-RUN] ', date('Y-m-d H:i:s'), count($args) ? vsprintf($fmt, $args) : $fmt);
}

if (count($users) == 0) {
    if ($all_users) {
        $rows = $process->sql->query_as_array('SELECT cs_user_id FROM users ORDER BY cs_user_id');
    } else {
        $rows = $process->sql->query_as_array(sprintf(
            'SELECT cs_user_id FROM users_usage WHERE last_ts > NOW() - INTERVAL %d DAY ORDER BY last_ts DESC',
            $process->active_user_days()));
    }
    $users = array_map(function ($r) { return intval($r['cs_user_id']); }, $rows);
}

log_msg('activity_metrics version %d, %d users, %s', ActivityMetrics::VERSION, count($users),
    $all_users ? 'all users' : (isset($options['user']) ? 'selected users' : sprintf('active in the last %d days', $process->active_user_days())));

// unreadable: fitjson can't parse the file (broken or truncated download), a fact about the data.
// damaged: shorter than the size in its header, so not given to fitjson.
// errors: the database refused a write, the only failure that makes the exit code non-zero.
$counts = ['files' => 0, 'current' => 0, 'parsed' => 0, 'rows' => 0, 'no_session' => 0, 'no_data' => 0, 'damaged' => 0, 'unreadable' => 0, 'errors' => 0];
$start = microtime(true);
$stop = false;

foreach ($users as $cs_user_id) {
    // Newest first: the recent files matter most if a run is stopped
    $file_ids = $process->sql->query_as_array(sprintf(
        'SELECT DISTINCT file_id FROM activities WHERE cs_user_id = %d AND file_id IS NOT NULL ORDER BY file_id DESC', $cs_user_id));
    foreach ($file_ids as $f) {
        $file_id = intval($f['file_id']);
        $counts['files'] += 1;

        if (!$force) {
            $current = $process->sql->query_first_row(sprintf(
                'SELECT MIN(metrics_version) AS v FROM activity_metrics WHERE file_id = %d', $file_id));
            if (isset($current['v']) && intval($current['v']) >= ActivityMetrics::VERSION
                && !($with_fitsession && needs_fitsession($process, $file_id))) {
                $counts['current'] += 1;
                continue;
            }
        }
        if ($limit > 0 && $counts['parsed'] - $counts['no_session'] + $counts['errors'] >= $limit) {
            $stop = true;
            break;
        }
        if (!$execute) {
            $counts['parsed'] += 1;
            continue;
        }

        $file = $process->sql->query_first_row(sprintf(
            'SELECT f.file_id, f.cs_user_id, f.fileType, a.path, a.data FROM fitfiles f JOIN assets a ON a.asset_id = f.asset_id WHERE f.file_id = %d', $file_id));
        if (!$file || (isset($file['fileType']) && strtolower($file['fileType']) != 'fit')) {
            $counts['no_data'] += 1;
            continue;
        }
        // Before the read, so files that turn out unreadable are paced too
        if ($sleep_ms > 0) {
            usleep($sleep_ms * 1000);
        }
        $data = $process->data_from_asset_row($file);
        if (!$data || strlen($data) == 0) {
            $counts['no_data'] += 1;
            if ($verbose) {
                log_msg('file %d: no data', $file_id);
            }
            continue;
        }
        $missing = GarminProcess::fit_missing_bytes($data);
        if ($missing > 0) {
            $counts['damaged'] += 1;
            if ($verbose) {
                log_msg('file %d: damaged, %d bytes missing', $file_id, $missing);
            }
            continue;
        }
        try {
            $doc = $process->fit_activity_summary($data);
        } catch (\Throwable $e) {
            $counts['unreadable'] += 1;
            if ($verbose) {
                log_msg('file %d: %s', $file_id, $e->getMessage());
            }
            continue;
        }
        $saved = $process->save_activity_metrics($file_id, $doc, $file['cs_user_id']);
        if ($saved === false) {
            $counts['errors'] += 1;
            continue;
        }
        $counts['parsed'] += 1;
        $counts['rows'] += $saved;
        if ($saved == 0) {
            $counts['no_session'] += 1;
        }
        $sessions = $doc['messages']['session'] ?? [];
        if ($with_fitsession && count($sessions) > 0) {
            $process->fit_extract($file_id, ['session' => $sessions[0]], false);
        }
        if ($verbose) {
            log_msg('file %d (user %d): %d rows, %s', $file_id, $cs_user_id, $saved, $sessions[0]['sport'] ?? '-');
        }
        if ($counts['parsed'] % 500 == 0) {
            log_msg('%d files parsed, %.1f files/s', $counts['parsed'], $counts['parsed'] / max(0.001, microtime(true) - $start));
        }
    }
    if ($stop) {
        log_msg('stopped at --limit=%d', $limit);
        break;
    }
}

log_msg('files seen %d, already current %d, %s %d, rows %d, without session %d, without data %d, damaged %d, unreadable %d, errors %d, %.1f s',
    $counts['files'], $counts['current'], $execute ? 'parsed' : 'to parse', $counts['parsed'], $counts['rows'],
    $counts['no_session'], $counts['no_data'], $counts['damaged'], $counts['unreadable'], $counts['errors'], microtime(true) - $start);
if (!$execute) {
    log_msg('DRY RUN - nothing parsed or written. Add --execute to run.');
}
exit($counts['errors'] > 0 ? 1 : 0);
?>
