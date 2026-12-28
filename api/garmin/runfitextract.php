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
 */


/*
 *   
 *   usage: runfitextract.php file_id
 *       Arg: file_id should be a file_id from the table fitfiles, for which the asset was downloaded
 *
 *       Description: if the corresponding asset from the file_id is a fit file:
 *                            - parse the fit file with fitjson (GarminProcess::fit_activity_summary) and
 *                              extract the first session into the table fitsession
 *                            - if gps coordinate exist fetch weather information
 *                            - save one row per session in activity_metrics (lib/ActivityMetrics.php)
 *                            - save the best efforts (lib/ActivityEfforts.php) and, only for users who connected an
 *                              AI client, a light track (lib/ActivityTracks.php)
 */


include_once( "../shared.php" );

$process = new GarminProcess();

$process->ensure_commandline( $argv??NULL );

$process->set_verbose(true);

$debug = false;

if( isset( $argv[1] ) ){
    array_shift( $argv ); // get rid of 0
    $cbids = $argv ;
    
    foreach( $cbids as $arg_file_id ){
        $file_id = $process->validate_input_id($arg_file_id);
        //only extract if within 24h
        if( $process->should_fit_extract( $file_id ) ){
            $paging = new Paging( [ 'file_id' => $file_id ], Paging::SYSTEM_TOKEN, $process->sql );
            $data = $process->query_file( $paging );

            if( strlen( $data ) ){
                try {
                    // fitjson (FitFileParser); phpFITFileAnalysis is kept one release for rollback
                    $doc = $process->fit_import_document( $data );
                    // fitjson reads a damaged file as far as it can, and exits 0
                    $missing = GarminProcess::fit_missing_bytes( $data );
                    if( $missing > 0 ){
                        $process->log( 'ERROR', 'damaged fit file for id %d: %d bytes missing, its values may be partial', $file_id, $missing );
                    }else if( isset( $doc['incomplete'] ) ){
                        // Only a warning, and all is saved: some tools write a wrong CRC after good data
                        $process->log( 'WARNING', 'fit file for id %d not fully decoded (%s), its values may be partial', $file_id, $doc['incomplete'] );
                    }
                    $sessions = $doc['messages']['session'] ?? [];
                    if( count( $sessions ) > 0 ){
                        // multisport files have one session per leg: the first one, as before
                        $process->fit_extract( $file_id, [ 'session' => $sessions[0] ] );
                        // One row per session for stats over time (designs/health-mcp.md)
                        $saved = $process->save_activity_metrics( $file_id, $doc );
                        if( $saved === false ){
                            $process->log( 'ERROR', 'activity_metrics not saved for id %d', $file_id );
                        }
                        // Last, and they log their own failures: nothing above may depend on it
                        $process->save_activity_efforts( $file_id, $doc, NULL, $missing > 0 );
                        $process->save_activity_tracks( $file_id, $doc, NULL, $missing > 0 );
                    }else{
                        // Nothing saved, in either table: saving no session would delete the rows
                        // an intact copy of the file gave before
                        $process->log( 'INFO', 'no session in fit file for id %d', $file_id );
                    }
                }catch(\Throwable $e ){ // Throwable: PHP 8 TypeErrors are Errors, not Exceptions
                    $process->log( "ERROR", "can't process fit file for id %d. Error: %s", $file_id, $e->getMessage() );
                }
            }
        }else{
            $process->log( 'INFO', 'skipping extract for %d as appears too old or inactive', $file_id );
        }
    }
}
exit();
?>
