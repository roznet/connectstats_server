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
 * Compare the best efforts that fitjson calculates with those of lib/ActivityEfforts.php, on a sample of the stored files
 * (issue #105, designs/best-efforts.md "One calculation instead of two"). To run on production before the server takes
 * fitjson's. Goes away with the PHP calculation.
 *
 * Usage: php compare_efforts.php [options]   (from api/connectstats)
 *
 *   --sample=N      How many files (default 200)
 *   --seed=N        Another sample (default 105). The same seed gives the same one, as long as no file is added
 *   --file=N        This file, not a sample (repeatable), with every value that differs
 *   --sleep-ms=N    Pause between files (default 50)
 *
 * Only reads: no table is written, and the files don't stay in the storage cache. It prints counts and, for what differs,
 * the file's number and the two values. Never a name, a user or a position.
 *
 * The sample is taken by primary key only, and is not representative on purpose: every sport comes in turn, and every
 * device within a sport, so that rare ones are in it.
 *
 * Exit code: 0 when everything is the same, 1 when something differs or nothing was compared.
 */

include_once('../shared.php');

const SHOWN = 20;
const MAX_SECONDS = 20;

$options = getopt('', ['sample:', 'seed:', 'file:', 'sleep-ms:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php compare_efforts.php [--sample=N] [--seed=N] [--file=N ...] [--sleep-ms=N]\n";
    exit(0);
}
$sample = max(1, intval($options['sample'] ?? 200));
$sleep_ms = max(0, intval($options['sleep-ms'] ?? 50));
$only = array_map('intval', (array) ($options['file'] ?? []));
mt_srand(intval($options['seed'] ?? 105));

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);

/** The files to compare, of about 8 times as many drawn at random: sports in turn, and devices in turn within a sport */
function drawn(GarminProcess $process, int $sample): array {
    $range = $process->sql->query_first_row('SELECT MIN(file_id) AS low, MAX(file_id) AS high FROM fitfiles');
    if (!isset($range['low'])) {
        return [];
    }
    $files = [];
    $add = function (string $which, int $limit) use ($process, &$files) {
        foreach ($process->sql->query_as_array("SELECT file_id, fileType, asset_id FROM fitfiles $which LIMIT $limit") as $row) {
            if (isset($row['asset_id']) && strtolower($row['fileType'] ?? 'fit') == 'fit') {
                $files[$row['file_id']] = $row;
            }
        }
    };
    for ($i = 0; $i < 8 * $sample; $i++) {
        $add(sprintf('WHERE file_id >= %d ORDER BY file_id', mt_rand(intval($range['low']), intval($range['high']))), 1);
    }
    if (count($files) < 2 * $sample) { // few files, or a wide gap in the numbers: most draws gave the same one
        $add('ORDER BY file_id DESC', 8 * $sample);
    }
    $sports = [];
    foreach (described($process, $files) as $row) {
        $sports[$row['sessions'] > 1 ? 'multisport' : $row['sport']][$row['device']][] = $row;
    }
    return array_slice(in_turn(array_map('in_turn', $sports)), 0, $sample);
}

/** With their sport, device and number of sessions. Apart from the files, so that each query can only go by its key */
function described(GarminProcess $process, array $files): array {
    $metrics = [];
    foreach (array_chunk(array_column($files, 'file_id'), 500) as $ids) {
        foreach ($process->sql->query_as_array(sprintf('SELECT file_id, session_index, sport, device FROM activity_metrics WHERE file_id IN (%s) ORDER BY file_id, session_index', join(',', $ids))) as $row) {
            $metrics[$row['file_id']][] = $row;
        }
    }
    return array_map(function ($file) use ($metrics) {
        $rows = $metrics[$file['file_id']] ?? [];
        return $file + ['sessions' => count($rows), 'sport' => $rows[0]['sport'] ?? 'not known', 'device' => $rows[0]['device'] ?? 'not known'];
    }, $files);
}

/** The first of each list, then the second of each, and so on */
function in_turn(array $lists): array {
    $rv = [];
    for ($i = 0; count($lists); $i++) {
        $lists = array_filter($lists, function ($list) use ($i) { return isset($list[$i]); });
        foreach ($lists as $list) {
            $rv[] = $list[$i];
        }
    }
    return $rv;
}

/** 'same': what would be stored is, to the last digit. 'rounding': within the last digit. 'different' */
function compared(?array $php, ?array $fitjson): string {
    if (json_encode($php) === json_encode($fitjson)) {
        return 'same';
    }
    if ($php === null || $fitjson === null || array_column($php, 0) != array_column($fitjson, 0)) {
        return 'different';
    }
    foreach ($php as $i => $point) {
        foreach ($point as $j => $v) {
            $w = $fitjson[$i][$j] ?? null;
            if ($v === null || $w === null ? $v !== $w : abs($w - $v) > [0, 0.11, 0.11, 1, 1][$j]) {
                return 'different';
            }
        }
    }
    return 'rounding';
}

/** Only the points that aren't in both */
function apart(?array $php, ?array $fitjson): string {
    $one = array_map('json_encode', $php ?? []);
    $two = array_map('json_encode', $fitjson ?? []);
    return sprintf('PHP %s, fitjson %s', $php === null ? 'null' : '[' . join(',', array_diff($one, $two)) . ']',
                   $fitjson === null ? 'null' : '[' . join(',', array_diff($two, $one)) . ']');
}

if (count($only)) {
    $files = described($process, $process->sql->query_as_array(sprintf('SELECT file_id, fileType, asset_id FROM fitfiles WHERE file_id IN (%s)', join(',', $only))));
} else {
    $files = drawn($process, $sample);
}

$read = ['compared' => 0, 'no session' => 0, 'no data' => 0, 'too large' => 0, 'unreadable' => 0];
$with = ['several sessions' => 0, 'a pause' => 0, 'missing bytes' => 0, 'not fully decoded' => 0];
$rows = array_fill_keys(ActivityEfforts::METRICS, ['rows' => 0, 'points' => 0, 'same' => 0, 'rounding' => 0, 'different' => 0]);
$seconds = ['fitjson' => 0, 'fitjson --efforts' => 0, 'PHP calculation' => 0];
$sports = [];
$devices = [];
$problems = 0;
$problem = function (string $text) use (&$problems, $only) {
    $problems += 1;
    if ($problems <= SHOWN || count($only)) {
        echo "$text\n";
    } elseif ($problems == SHOWN + 1) {
        echo "...\n";
    }
};
$timed = function (string $what, callable $run) use (&$seconds) {
    $start = microtime(true);
    try {
        return $run();
    } finally {
        $seconds[$what] += microtime(true) - $start;
    }
};

foreach ($files as $file) {
    usleep($sleep_ms * 1000);
    $id = intval($file['file_id']);
    $asset = $process->sql->query_first_row(sprintf('SELECT path, data FROM assets WHERE asset_id = %d', $file['asset_id']));
    $data = $asset ? $process->data_from_asset_row($asset, false) : NULL;
    if (!$data) {
        $read['no data'] += 1;
        continue;
    }
    if (strlen($data) > GarminProcess::FIT_RECORDS_MAX_BYTES) {
        $read['too large'] += 1; // the import doesn't read its records either
        continue;
    }
    try {
        $doc = $timed('fitjson', function () use ($process, $data) { return $process->fit_activity_summary($data, MAX_SECONDS, true); });
    } catch (\RuntimeException $e) {
        $read['unreadable'] += 1;
        continue;
    }
    if (count($doc['messages']['session'] ?? []) == 0) {
        $read['no session'] += 1;
        continue;
    }
    $read['compared'] += 1;
    $sports[$file['sport']] = ($sports[$file['sport']] ?? 0) + 1;
    $devices[$file['device']] = true;
    $with['several sessions'] += count($doc['messages']['session']) > 1 ? 1 : 0;
    $with['a pause'] += count(ActivityMetrics::pauses($doc['messages']['event'] ?? [])) > 0 ? 1 : 0;
    $with['missing bytes'] += GarminProcess::fit_missing_bytes($data) > 0 ? 1 : 0;
    $with['not fully decoded'] += isset($doc['incomplete']) ? 1 : 0;
    $php = $timed('PHP calculation', function () use ($doc) { return ActivityEfforts::from_fit($doc); });
    $sessions = count($doc['messages']['session']);
    // One document at a time in memory: a long activity takes 100 MB
    $rest = md5(json_encode($doc));
    unset($doc);

    try {
        $doc = $timed('fitjson --efforts', function () use ($process, $data) { return $process->fit_activity_summary($data, MAX_SECONDS, true, true); });
    } catch (\RuntimeException $e) {
        $problem(sprintf('file %d: only fails with --efforts: %s', $id, $e->getMessage()));
        continue;
    }
    $efforts = $doc['efforts'] ?? [];
    unset($doc['efforts']);
    if (md5(json_encode($doc)) !== $rest) {
        $problem(sprintf('file %d: --efforts changes the rest of the document', $id));
    }
    unset($doc);
    if (($efforts['version'] ?? NULL) !== ActivityEfforts::VERSION || count($efforts['sessions'] ?? []) != $sessions) {
        $problem(sprintf('file %d: version %s and %d sessions, PHP has version %d and %d sessions', $id, $efforts['version'] ?? 'none',
                         count($efforts['sessions'] ?? []), ActivityEfforts::VERSION, $sessions));
        continue;
    }
    foreach ($php as $row) {
        $metric = $row['metric'];
        $curve = $efforts['sessions'][$row['session_index']][$metric] ?? ['points' => NULL, 'joined' => NULL];
        $rows[$metric]['rows'] += 1;
        $rows[$metric]['points'] += count($row['points'] ?? []) + count($row['joined'] ?? []);
        $results = [];
        foreach (['points', 'joined'] as $kind) {
            $results[$kind] = compared($row[$kind], $curve[$kind]);
            if ($results[$kind] != 'same') {
                $problem(sprintf('file %d session %d, %s %s: %s. %s', $id, $row['session_index'], $metric, $kind, $results[$kind], apart($row[$kind], $curve[$kind])));
            }
        }
        $rows[$metric][in_array('different', $results) ? 'different' : (in_array('rounding', $results) ? 'rounding' : 'same')] += 1;
    }
}

$listed = function (array $counts) { return join(', ', array_map(function ($k, $n) { return "$k $n"; }, array_keys($counts), $counts)); };
arsort($sports);
printf("%d files: %s\n", count($files), $listed($read));
printf("With %s. %d devices\n", $listed($with), count($devices));
printf("Sports: %s\n", $listed($sports));
foreach ($rows as $metric => $counts) {
    printf("%-10s  %s\n", $metric, $listed($counts));
}
printf("Seconds: %s. Memory of PHP: at most %d MB\n", $listed(array_map(function ($s) { return sprintf('%.2f', $s); }, $seconds)), memory_get_peak_usage() / 1e6);
$points = array_sum(array_column($rows, 'points'));
echo $points == 0 ? "NOTHING COMPARED\n" : ($problems ? "$problems PROBLEMS\n" : "ALL THE SAME\n");
exit($problems || $points == 0 ? 1 : 0);
?>
