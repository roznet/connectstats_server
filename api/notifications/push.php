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
 * usage: push.php cs_user_id [activity_id]
 * 
 *       Arg: cs_user_id should be a user for which some devices are registered in notifications_devices table
 *            activity_id (optional): send the push for this activity, with its text, ignoring
 *                        whether it was already pushed (for testing)
 *
 *       Description: Will loop through the device for the user and trigger notification for each devices in the table that have enabled = 1
 */

include_once('../shared.php');

$process = new GarminProcess();
$process->set_verbose(true);

$process->ensure_commandline($argv??NULL);
if( isset( $argv[1] ) ){
    $user = intval($argv[1]);
    if( $process->verbose ){
        $process->log('INFO','pushing notification for user %d', $user );
    }
    $activities = array();
    if( isset( $argv[2] ) ){
        $activity_id = intval( $argv[2] );
        $row = $process->sql->query_first_row( sprintf( 'SELECT json, startTimeInSeconds FROM activities WHERE activity_id = %d AND cs_user_id = %d', $activity_id, $user ) );
        if( $row ){
            $summary = json_decode( $row['json'] ?? '', true ) ?: array();
            $summary['startTimeInSeconds'] = intval( $row['startTimeInSeconds'] );
            $activities[ $activity_id ] = $summary;
        }else{
            $process->log( 'WARNING', 'activity %d not found for user %d, sending the generic text', $activity_id, $user );
        }
    }
    $rv = $process->notification_push_to_user( $user, $activities );
}

?>
