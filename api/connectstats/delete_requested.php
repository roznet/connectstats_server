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
 * Users who deleted their account in the app (designs/user-deletion.md, "From the app"). The work, from the worker's crontab.
 *
 * Usage (from api/connectstats, in the worker container):
 *   php delete_requested.php
 *       The requests that aren't finished. Changes nothing.
 *   php delete_requested.php --run [--now] [--user=N]
 *       Tells Garmin and deletes, for those that are due. Prints nothing when there are none.
 *       --now: without waiting for the time of their next try. --user: only that one.
 *   php delete_requested.php --check
 *       For the status check: exit code 1 with those that take too long.
 *   php delete_requested.php --give-up-garmin=N
 *       A user whose data is deleted, and that Garmin never confirmed: stop asking.
 *
 * Exit code: 0 done, 1 something failed, 2 usage.
 */

if (PHP_SAPI !== 'cli') {
    // This folder is served: nothing here may run over the web
    http_response_code(403);
    die;
}

include_once('../shared.php');

$options = ['run' => false, 'now' => false, 'check' => false, 'user' => NULL, 'give-up-garmin' => NULL];
$known = true;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (in_array($arg, ['--run', '--now', '--check'], true)) {
        $options[substr($arg, 2)] = true;
    } else if (preg_match('/^--(user|give-up-garmin)=([1-9]\d*)$/D', $arg, $m)) {
        $options[$m[1]] = intval($m[2]);
    } else {
        $known = false;
    }
}
$modes = intval($options['run']) + intval($options['check']) + intval($options['give-up-garmin'] !== NULL);
if (!$known || $modes > 1 || (!$options['run'] && ($options['now'] || $options['user'] !== NULL))) {
    fwrite(STDERR, "Usage: php delete_requested.php [--run [--now] [--user=N] | --check | --give-up-garmin=N]\n");
    exit(2);
}

$process = new GarminProcess();
$process->ensure_schema();
$deletion = $process->account_deletion();
$show = function (array $rows) {
    foreach ($rows as $row) {
        printf("user %d: %s, asked %s, %d tries%s\n", $row['cs_user_id'],
               $row['deletion_state'] === AccountDeletion::GARMIN ? 'our data is deleted, Garmin has not confirmed' : 'NOT deleted yet',
               date('Y-m-d H:i', intval($row['requested_at'])), $row['attempts'], $row['last_error'] ? ', ' . $row['last_error'] : '');
    }
};

try {
    if ($options['check']) {
        $late = $deletion->late();
        if (count($late)) {
            echo "Accounts deleted in the app that aren't finished (delete_requested.php):\n";
            $show($late);
        }
        exit(count($late) ? 1 : 0);
    }
    if (!$options['run'] && $options['give-up-garmin'] === NULL) {
        $show($deletion->requests());
        exit(0);
    }
    if (!$deletion->is_possible_here()) {
        throw new RuntimeException('sandbox mode: this is a copy of real data');
    }
    if ($options['run']) {
        $failed = $deletion->run(function ($line) { printf("%s %s\n", date('Y-m-d H:i:s'), $line); }, $options['now'], $options['user']);
        exit($failed ? 1 : 0);
    }
    if (!$deletion->give_up_garmin($options['give-up-garmin'])) {
        throw new RuntimeException('no such request, or the data is not deleted yet');
    }
    echo "Garmin is not asked any more\n";
} catch (RuntimeException $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
exit(0);
