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
 * Delete everything we hold about ONE user and disconnect them from Garmin, because they asked for it.
 * It can't be undone (designs/user-deletion.md).
 *
 * Usage (from api/connectstats, in the app or worker container):
 *   php delete_user.php <cs_user_id>
 *       Changes nothing: shows who it is, what would be deleted, and a confirmation code.
 *       Reads the largest tables from end to end: minutes on production.
 *   php delete_user.php <cs_user_id> --execute --confirm=<code>
 *       Deletes. The code is this user's only and works for an hour, two at most.
 *   ... --without-garmin
 *       With --execute: don't call Garmin. Only when Garmin can't be told (no credentials left), or
 *       confirmed it in an earlier run that then failed. Otherwise the deletion stops if Garmin
 *       doesn't confirm.
 *
 * One user per run, no list and no "all", on purpose. If it fails, run it again.
 * Exit code: 0 done, 1 refused or failed, 2 usage.
 */

if (PHP_SAPI !== 'cli') {
    // This folder is served: nothing here may run over the web
    http_response_code(403);
    die;
}

include_once('../shared.php');

$usage = "Usage: php delete_user.php <cs_user_id> [--execute --confirm=<code> [--without-garmin]]\n";
$execute = $without_garmin = false;
$code = NULL;
$ids = [];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--execute') {
        $execute = true;
    } else if ($arg === '--without-garmin') {
        $without_garmin = true;
    } else if (preg_match('/^--confirm=([0-9a-f]+)$/D', $arg, $m)) {
        $code = $m[1];
    } else if (preg_match('/^[1-9]\d*$/D', $arg)) {
        $ids[] = $arg;
    } else {
        fwrite(STDERR, $usage);
        exit(2);
    }
}
if (count($ids) != 1 || (!$execute && ($code !== NULL || $without_garmin))) {
    fwrite(STDERR, $usage);
    exit(2);
}

function say($line) {
    printf("%s %s\n", date('H:i:s'), $line);
}

$process = new GarminProcess();
$process->ensure_schema();
$deleting = false;
try {
    // A copy of real data can hold live Garmin credentials: it must not disconnect real people
    if ($process->sandbox() && !$process->sql->table_exists('dev')) {
        throw new RuntimeException('sandbox mode: this is a copy of real data');
    }
    if ($process->account_deletion()->row($ids[0])) {
        throw new RuntimeException('this user deleted their account in the app: delete_requested.php does it, and says what is wrong');
    }
    $deletion = new UserDeletion($process, $ids[0], 'say');
    foreach ($deletion->summary() as $name => $value) {
        printf("%-20s %s\n", $name, $value);
    }

    if (!$execute) {
        echo "\nCounting rows, this can take minutes\n";
        foreach ($deletion->count_rows() as $table => $n) {
            printf("  %-26s %s\n", $table, number_format($n));
        }
        printf("\nNothing was changed. To delete all of it for good:\n  php delete_user.php %s --execute --confirm=%s%s\n",
               $ids[0], $deletion->confirmation(), $deletion->garmin_method() === 'none' ? ' --without-garmin' : '');
        exit(0);
    }
    if ($code === NULL || !$deletion->is_confirmed($code)) {
        throw new RuntimeException('wrong or old confirmation code. Run it without --execute first, and read what it shows');
    }

    // One run at a time per user
    $lock = $process->sql->query_first_row(sprintf("SELECT GET_LOCK('cs_delete_user_%d', 0) AS l", min($deletion->ids)));
    if (intval($lock['l'] ?? 0) !== 1) {
        throw new RuntimeException('this user is being deleted by another run');
    }

    echo "\n";
    if ($without_garmin) {
        say('Garmin: NOT told');
    } else {
        $deletion->disconnect_garmin();
    }
    $deleting = true;
    $deletion->delete_all();

    say('Checking every table');
    $left = $deletion->count_rows();
} catch (RuntimeException $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    if ($deleting) {
        fwrite(STDERR, 'The deletion is NOT complete. Run it again' . ($without_garmin ? '' : ', with --without-garmin as Garmin has confirmed') . "\n");
    } else if ($execute) {
        fwrite(STDERR, "No data was deleted\n");
    }
    exit(1);
}
if (count($left)) {
    fwrite(STDERR, "ERROR: rows are left, look at them by hand:\n");
    foreach ($left as $table => $n) {
        fwrite(STDERR, "  $table: $n\n");
    }
    exit(1);
}
// The number only: it means nothing once the user is gone
error_log(sprintf('delete_user: user %s deleted%s', implode(',', $deletion->ids), $without_garmin ? ', Garmin not told' : ''));
say('Done: nothing is left in the database or the file storage');
echo "Not covered: bug reports they sent (find them by email), logs and backups until they expire\n";
exit(0);
