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
 *
 * This entry point should be called to get access to a list of activities for a given user
 *
 * GET Parameters:
 * REQUIRED:
 *   token_id: the token_id returned after the user_register call. the call will have to be authenticated
 *             with the paremeters used to register the token_id
 * OPTIONAL paging parameters:
 *   start: the offset from the latest activities to start the list from.
 *   limit: the maximum number of activities to return
 *   activity_id: the first activity_id to base the start of the list
 *   after_activity_id: sync cursor, returns the activities with activity_id > after_activity_id
 *             in activity_id order (limit default and max 100); paging.max_activity_id is the next
 *             cursor and paging.more says whether to call again. See designs/api-endpoints.md
 * OPTIONAL format parameters:
 *   activities_garmin_health: if set to 1, the output format will match the one of a backfill call from
 *                   the garmin health api for the API end point `activites`. This can be useful for testing.
 *   file_garmin_health: if set to 1, the output format will match the one of a backfill call from
 *                   the garmin health api for the API end point `file`. This can be useful for testing.
 *   
 */

include_once('../shared.php' );

$process = new GarminProcess();

if( isset( $_GET['token_id'] ) ){
    $token_id = intval($_GET['token_id']);

    $process->authenticate_header($token_id);

    $paging = new Paging( $_GET, $token_id, $process->sql );

    if( isset( $_GET['activities_garmin_health'] ) && $_GET['activities_garmin_health'] == 1 ){
        $process->query_activities_garmin_health_format( $paging );
    }else if( isset( $_GET['file_garmin_health'] ) && $_GET['file_garmin_health'] == 1 ){
        $process->query_file_garmin_health_format( $paging );
    }else{
        $process->query_activities( $paging );
    }
    $process->record_usage( $paging );
}
?>
