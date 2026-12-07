<?php
/*
 *  MIT Licence
 *
 *  Copyright (c) 2019 Brice Rosenzweig.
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
 *
 * usage: php activity.php MODE activity_id [activity_id ...]
 *
 *   MODE ready     push the activities whose FIT file is already saved (the others wait for
 *                  run_file_callback, which pushes them once their FIT is in)
 *   MODE fallback  push the activities still not pushed, FIT or not (scheduled
 *                  notification_fallback_minutes after the summary arrived)
 *   MODE activities  tasks queued before this change: same as fallback
 *
 *   One push per user, at most once per activity: see notification_push_for_activities
 */

include_once('../shared.php');

$process = new GarminProcess();
$process->set_verbose(true);
$process->ensure_commandline($argv??NULL);

if( isset( $argv[1] ) ){
    array_shift( $argv ); // get rid of 0
    $mode = array_shift( $argv );
    $require_ready = ( $mode == 'ready' );
    $process->notification_push_for_activities( array_map( 'intval', $argv ), $require_ready );
}
?>
