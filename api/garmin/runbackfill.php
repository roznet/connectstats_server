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
 *   usage: runbackfill.php backfill_id [backfill_id ...]   (queue task, from api/garmin)
 *
 *   Send the Garmin backfill request of each window still queued (lib/Backfill.php).
 *   Queued by Backfill::start, paced, one task per window; requeues itself to retry.
 */

include_once('../shared.php');

$process = new GarminProcess();
$process->set_verbose(true);
$process->ensure_commandline($argv ?? NULL, 1);
$process->ensure_schema();

array_shift($argv);
foreach ($argv as $arg) {
    $backfill_id = $process->validate_input_id($arg);
    $status = $process->backfill()->run($backfill_id);
    $process->log('BACKFILL', '%d: %s', $backfill_id, $status ?? 'no such backfill');
}
exit(0);
?>
