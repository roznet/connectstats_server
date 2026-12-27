<?php
/**
 *  Integration tests for the import of old activities (api/lib/HistoryImport.php,
 *  api/connectstats/import_history.php) against the database.
 *
 *      php setup/test_import_history_db.php [-v]   # exit code 0 when all pass
 *
 *  Needs config.php on the include path (test.py full runs it). Only touches its own users
 *  (990301, 990302) and deletes their rows before and after.
 */

chdir( __DIR__ . '/../api/connectstats' );
include_once( '../shared.php' );
include_once( '../lib/HistoryImport.php' );

$failures = 0;
$count = 0;
function check( $cond, $name, $detail = '' ){
    global $failures, $count;
    $count++;
    $failures += $cond ? 0 : 1;
    printf( "  %s %s%s\n", $cond ? 'ok  ' : 'FAIL', $name, $cond ? '' : ' ' . json_encode( $detail ) );
}

const USER = 990301;
const OTHER = 990302;
const START = 1400000000;

$p = new GarminProcess();
$p->ensure_schema();
$sql = $p->sql;
$one = function( $query ) use ( $sql ){ $row = $sql->query_first_row( $query ); return $row ? reset( $row ) : NULL; };

function cleanup(){
    global $sql;
    $users = sprintf( '(%d,%d)', USER, OTHER );
    $files = array_column( $sql->query_as_array( "SELECT file_id FROM fitfiles WHERE cs_user_id IN $users" ), 'file_id' );
    if( $files ){
        foreach( [ 'assets', 'fitsession', 'activity_metrics', 'activity_efforts', 'activity_tracks' ] as $table ){
            $sql->execute_query( sprintf( 'DELETE FROM `%s` WHERE file_id IN (%s)', $table, join( ',', $files ) ) );
        }
    }
    foreach( [ 'activities', 'fitfiles', 'users', 'mcp_history' ] as $table ){
        $sql->execute_query( "DELETE FROM `$table` WHERE cs_user_id IN $users" );
    }
}

$work = sys_get_temp_dir() . '/cs_test_import_' . getmypid();
mkdir( "$work/files", 0700, true );
$fit = file_get_contents( __DIR__ . '/../docker/dev/mock/garmin/samples/gearstest.fit' );

/** An export: $with maps a summary id (start is START + id) to its file content, or NULL */
function export( array $with ){
    global $work;
    $activities = $files = '';
    foreach( $with as $id => $data ){
        $activities .= json_encode( [ 'summaryId' => "99030$id", 'startTimeInSeconds' => START + $id, 'startTimeOffsetInSeconds' => 3600,
                                      'durationInSeconds' => 100, 'activityType' => 'CYCLING', 'distanceInMeters' => 1000.5, 'deviceName' => "L'Edge" ] ) . "\n";
        if( $data !== NULL ){
            $type = substr( $data, 0, 5 ) == '<?xml' ? 'tcx' : 'fit';
            file_put_contents( "$work/files/99030$id.$type", $data );
            $files .= json_encode( [ 'summaryId' => "99030$id", 'startTimeInSeconds' => START + $id, 'fileType' => strtoupper( $type ),
                                     'path' => "files/99030$id.$type", 'bytes' => strlen( $data ), 'sha256' => hash( 'sha256', $data ) ] ) . "\n";
        }
    }
    file_put_contents( "$work/activities.jsonl", $activities );
    file_put_contents( "$work/files.jsonl", $files );
}

function fails( callable $f ){
    try {
        $f();
    } catch( RuntimeException $e ){
        return $e->getMessage();
    }
    return NULL;
}

cleanup();
$sql->insert_or_update( 'users', [ 'cs_user_id' => USER, 'userId' => 'import-test' ] );
$sql->insert_or_update( 'users', [ 'cs_user_id' => OTHER, 'userId' => 'import-other' ] );
// An AI client was connected: best efforts and tracks are kept
$sql->execute_query( sprintf( "INSERT INTO mcp_history (cs_user_id, history_state, started_at, updated_at) VALUES (%d, 'done', 1, 1)", USER ) );
// The server has 1 with no file, and 2, sent by Garmin, whose file was skipped as too old
foreach( [ 1, 2 ] as $id ){
    $sql->insert_or_update( 'activities', [ 'cs_user_id' => USER, 'userId' => 'import-test', 'summaryId' => "99030$id", 'startTimeInSeconds' => START + $id,
                                            'json' => json_encode( [ 'summaryId' => "99030$id", 'manual' => true ] ) ] );
}
$sql->insert_or_update( 'fitfiles', [ 'cs_user_id' => USER, 'userId' => 'import-test', 'summaryId' => '990302', 'startTimeInSeconds' => START + 2, 'fileType' => 'FIT', 'callbackURL' => 'https://example.com/x' ] );
$skipped_file = $sql->insert_id();
$last_id = intval( $one( 'SELECT MAX(activity_id) FROM activities' ) );

echo "plan\n";
export( [ 1 => $fit, 2 => $fit, 3 => $fit, 4 => NULL, 5 => "<?xml version='1.0'?><TrainingCenterDatabase/>" ] );
$logged = [];
$log = function( $entry ) use ( &$logged ){ $logged[] = $entry; };
$import = new HistoryImport( $p, USER, $work, $log );
list( $items, $counts ) = $import->plan();
check( $counts === [ 'in the export' => 5, 'too recent' => 0, 'already there' => 0, 'same activity' => 2, 'to add' => 3, 'to add without a file' => 1, 'to give a file' => 2 ], 'counts', $counts );
check( array_column( array_column( $items, 'activity' ), 'summaryId' ) === [ '990305', '990304', '990303', '990302', '990301' ], 'newest first' );
check( count( $import->plan( START + 3 )[0] ) == 2, 'before a date' );
check( intval( $one( 'SELECT MAX(activity_id) FROM activities' ) ) == $last_id && $logged === [], 'a plan writes nothing' );
check( str_contains( (string)fails( function() use ( $p, $work ){ ( new HistoryImport( $p, 99039999, $work ) )->plan(); } ), 'no user' ), 'unknown user refused' );

echo "import\n";
$status = array_map( [ $import, 'import' ], $items );
check( $status === [ 'not a FIT file', 'no file', 'parsed', 'parsed', 'parsed' ], 'every kind imported', $status );
$rows = array_column( $sql->query_as_array( sprintf( 'SELECT * FROM activities WHERE cs_user_id = %d', USER ) ), NULL, 'summaryId' );
check( count( $rows ) == 5 && $rows['990303']['activity_id'] > $last_id && $rows['990303']['userId'] == 'import-test', 'activities added after the ids the app has' );
check( json_decode( $rows['990303']['json'], true )['deviceName'] === "L'Edge" && json_decode( $rows['990303']['json'], true )['distanceInMeters'] === 1000.5, 'summary stored as exported', $rows['990303']['json'] );
check( json_decode( $rows['990301']['json'], true ) === [ 'summaryId' => '990301', 'manual' => true ], 'a summary the server has is not changed' );
check( $rows['990302']['file_id'] == $skipped_file, 'the skipped file row is filled, not doubled' );
check( $rows['990304']['file_id'] === NULL, 'no file, no file row' );
foreach( [ '990301', '990302', '990303' ] as $id ){
    $file_id = intval( $rows[$id]['file_id'] );
    $data = $p->query_file( new Paging( [ 'activity_id' => $rows[$id]['activity_id'] ], Paging::SYSTEM_TOKEN, $sql ) );
    check( $data === $fit, "$id: its file comes back by activity id" );
    $n = array_map( function( $t ) use ( $one, $file_id ){ return intval( $one( "SELECT COUNT(*) FROM `$t` WHERE file_id = $file_id AND cs_user_id = " . USER ) ) > 0; }, [ 'fitsession', 'activity_metrics', 'activity_efforts', 'activity_tracks' ] );
    check( $n === [ true, true, true, true ], "$id: session, metrics, efforts and track saved", $n );
    check( $one( "SELECT activity_id FROM fitfiles WHERE file_id = $file_id" ) == $rows[$id]['activity_id'], "$id: linked both ways" );
}
check( intval( $one( sprintf( 'SELECT COUNT(*) FROM weather WHERE cs_user_id = %d', USER ) ) ) == 0, 'no weather asked' );
$paging = new Paging( [ 'after_activity_id' => $last_id, 'limit' => 100 ], Paging::SYSTEM_TOKEN, $sql );
$paging->token_id = 1;
$paging->cs_user_id = USER;
ob_start();
$page = $p->query_activities( $paging );
ob_end_clean();
check( count( $page['activityList'] ) == 3 && $page['paging']['more'] === false, 'the app gets the new ones from its cursor', $page['paging'] );
check( $import->plan()[1]['already there'] == 5 && $import->plan()[0] === [], 'again: nothing left to do', $import->plan()[1] );

echo "a stop half way\n";
export( [ 1 => $fit, 6 => $fit ] );
$stopping = function( $key ) use ( $p, $work, &$logged ){
    $stop = new HistoryImport( $p, USER, $work, function( $entry ) use ( &$logged, $key ){
        $logged[] = $entry;
        if( isset( $entry[$key] ) ){
            throw new RuntimeException( 'stopped here' );
        }
    } );
    return fails( function() use ( $stop ){ $stop->import( $stop->plan()[0][0] ); } );
};
$items = ( new HistoryImport( $p, USER, $work ) )->plan()[0];
$n_files = "SELECT COUNT(*) FROM fitfiles WHERE summaryId = '990306'";
$n_activities = "SELECT COUNT(*) FROM activities WHERE summaryId = '990306'";
check( $stopping( 'file_id' ) == 'stopped here' && $one( $n_files ) == 0, 'stopped at the file row: no row that the log may not have' );
check( $stopping( 'activity_id' ) == 'stopped here' && $one( $n_files ) == 1 && $one( $n_activities ) == 0, 'stopped at the activity: its file is there, not the activity' );
$again = new HistoryImport( $p, USER, $work, $log );
check( $again->import( $again->plan()[0][0] ) == 'parsed' && $one( $n_files ) == 1 && $one( $n_activities ) == 1, 'goes on with the same file row' );
check( $one( "SELECT f.activity_id = a.activity_id FROM fitfiles f JOIN activities a ON a.file_id = f.file_id WHERE a.summaryId = '990306'" ) == 1, 'and both are linked' );
check( str_contains( (string)fails( function() use ( $again, $items ){ $again->import( $items[0] ); } ), 'already there' ), 'never twice' );

echo "refusals\n";
export( [ 1 => $fit, 8 => $fit ] );
$sql->insert_or_update( 'activities', [ 'cs_user_id' => USER, 'userId' => 'import-test', 'summaryId' => '990308', 'startTimeInSeconds' => START + 8, 'json' => '{}' ] );
$late_id = $sql->insert_id();
$items = $again->plan()[0];
$sql->execute_query( "UPDATE activities SET file_id = $skipped_file WHERE activity_id = $late_id" );
check( str_contains( (string)fails( function() use ( $again, $items ){ $again->import( $items[0] ); } ), 'already has a file' )
       && $one( "SELECT file_id FROM activities WHERE activity_id = $late_id" ) == $skipped_file
       && $one( "SELECT COUNT(*) FROM fitfiles WHERE summaryId = '990308'" ) == 0, 'a file that came since the plan is kept, no second one stored' );
$sql->execute_query( "DELETE FROM activities WHERE activity_id = $late_id" );
export( [ 7 => $fit ] );
check( str_contains( (string)fails( function() use ( $again ){ $again->plan(); } ), 'is it theirs' ), 'an export with nothing in common is refused' );
export( [ 1 => $fit, 7 => $fit ] );
file_put_contents( "$work/files/990307.fit", substr( $fit, 0, -10 ) );
$items = $again->plan()[0];
check( str_contains( (string)fails( function() use ( $again, $items ){ $again->import( $items[0] ); } ), 'not the one exported' ), 'changed file refused' );
export( [ 1 => $fit, 7 => substr( $fit, 0, -10 ) ] );
$items = $again->plan()[0];
check( str_contains( (string)fails( function() use ( $again, $items ){ $again->import( $items[0] ); } ), 'not a complete' ), 'damaged file refused' );
$other = new HistoryImport( $p, OTHER, $work );
export( [ 3 => $fit ] );
$items = $other->plan()[0];
check( str_contains( (string)fails( function() use ( $other, $items ){ $other->import( $items[0] ); } ), 'somebody else' ), "another user's file refused" );

echo "undo\n";
$paths = array_column( $sql->query_as_array( sprintf( 'SELECT a.path FROM assets a JOIN fitfiles f ON f.file_id = a.file_id WHERE f.cs_user_id = %d', USER ) ), 'path' );
check( $other->undo( $logged, true ) === [ 'activities' => 0, 'files' => 0 ], "nothing of another user's" );
check( $again->undo( $logged, false ) === [ 'activities' => 4, 'files' => 5 ], 'counted', $again->undo( $logged, false ) );
check( intval( $one( sprintf( 'SELECT COUNT(*) FROM activities WHERE cs_user_id = %d', USER ) ) ) == 6, 'counting removes nothing' );
$again->undo( $logged, true );
$rows = $sql->query_as_array( sprintf( 'SELECT summaryId,file_id FROM activities WHERE cs_user_id = %d ORDER BY summaryId', USER ) );
check( $rows == [ [ 'summaryId' => '990301', 'file_id' => NULL ], [ 'summaryId' => '990302', 'file_id' => NULL ] ], 'back to what was there', $rows );
$files = $sql->query_as_array( sprintf( 'SELECT file_id,asset_id FROM fitfiles WHERE cs_user_id = %d', USER ) );
check( $files == [ [ 'file_id' => $skipped_file, 'asset_id' => NULL ] ], 'the file row of Garmin stays, empty', $files );
$bucket = substr( $p->api_config['save_to_s3_bucket'] ?? '', 0, 10 ) == 'localhost:' ? substr( $p->api_config['save_to_s3_bucket'], 10 ) : NULL;
check( ! $bucket || array_filter( $paths, function( $path ) use ( $bucket ){ return is_file( $bucket . '/' . substr( $path, 3 ) ); } ) === [], 'files removed from storage' );

echo "command line\n";
export( [ 1 => $fit, 3 => $fit ] );
$run = function( $arguments ){ exec( PHP_BINARY . " import_history.php $arguments 2>&1", $out, $code ); return [ $code, join( "\n", $out ) ]; };
$user = '--user=' . USER;
check( $run( "$user" )[0] == 2 && $run( "$user --from=$work --execute" )[0] == 2, 'usage, and no import without a log' );
$r = $run( "$user --from=$work" );
check( $r[0] == 0 && str_contains( $r[1], 'DRY RUN - nothing imported, 2 would be' ), 'dry run by default', $r );
$r = $run( "$user --from=$work --execute --log=$work/log --limit=1 --sleep-ms=0" );
check( $r[0] == 0 && str_contains( $r[1], 'imported 1' ), 'limit', $r );
$r = $run( "$user --undo=$work/log --execute" );
check( $r[0] == 0 && str_contains( $r[1], '1 activities and 1 files removed' ), 'undo from the log', $r );

echo "wrong values\n";
$is = [ 'startTimeInSeconds' => 1, 'durationInSeconds' => 100, 'distanceInMeters' => 1000 ];
$right = $is + [ 'totalElevationGainInMeters' => 81.0, 'totalElevationLossInMeters' => 0.0, 'maxRunCadenceInStepsPerMinute' => 176.0, 'averageRunCadenceInStepsPerMinute' => 164.75 ];
$wrong = function( $stored ) use ( $is, $right ){ return HistoryImport::wrong_values( $stored + $is, $right ); };
check( $wrong( [ 'totalElevationGainInMeters' => 0.81, 'totalElevationLossInMeters' => 0, 'maxRunCadenceInStepsPerMinute' => 88, 'averageRunCadenceInStepsPerMinute' => 82 ] )
    === [ 'totalElevationGainInMeters' => 81.0, 'averageRunCadenceInStepsPerMinute' => 164.75, 'maxRunCadenceInStepsPerMinute' => 176.0 ], 'the known factors' );
check( $wrong( [ 'totalElevationGainInMeters' => 81, 'maxRunCadenceInStepsPerMinute' => 176 ] ) === [], 'right values stay' );
check( $wrong( [ 'totalElevationGainInMeters' => 40.5, 'maxRunCadenceInStepsPerMinute' => 120 ] ) === [], 'another difference is not ours to correct' );
check( $wrong( [] ) === [], 'nothing is added' );
check( $wrong( [ 'durationInSeconds' => 160, 'totalElevationGainInMeters' => 0.81 ] ) === [], 'a trimmed recording is left alone' );

echo "repair\n";
// 1: wrong climb, file damaged. 2: file announced, never stored. 3: all right. 8: only the summary is wrong
cleanup();
$sql->insert_or_update( 'users', [ 'cs_user_id' => USER, 'userId' => 'import-test' ] );
$sql->execute_query( sprintf( "INSERT INTO mcp_history (cs_user_id, history_state, started_at, updated_at) VALUES (%d, 'done', 1, 1)", USER ) );
export( [ 1 => $fit, 2 => $fit, 3 => $fit, 8 => NULL, 9 => $fit ] );
file_put_contents( "$work/activities.jsonl", str_replace( '"distanceInMeters"', '"totalElevationGainInMeters":81.5,"distanceInMeters"', file_get_contents( "$work/activities.jsonl" ) ) );
$damaged = str_replace( chr( 0x5C ), '', $fit );
foreach( [ 1 => 0.82, 2 => 81.5, 3 => 81.5, 8 => 0.81 ] as $id => $up ){
    $summary = [ 'summaryId' => "99030$id", 'startTimeInSeconds' => START + $id, 'durationInSeconds' => 100, 'activityType' => 'CYCLING', 'distanceInMeters' => 1000.5, 'totalElevationGainInMeters' => $up, 'deviceName' => 'as Garmin sent it' ];
    $row = [ 'cs_user_id' => USER, 'userId' => 'import-test', 'summaryId' => "99030$id", 'startTimeInSeconds' => START + $id, 'json' => json_encode( $summary ) ];
    if( $id != 8 ){
        // Garmin's file notifications have their own summaryId: the file is found by the activity's link
        $sql->insert_or_update( 'fitfiles', [ 'cs_user_id' => USER, 'userId' => 'import-test', 'summaryId' => "99030$id-file", 'startTimeInSeconds' => START + $id, 'callbackURL' => 'https://example.com/x' ] );
        $file_ids[$id] = $row['file_id'] = intval( $sql->insert_id() );
    }
    $sql->insert_or_update( 'activities', $row );
    if( $id == 1 || $id == 3 ){
        $p->status->clear( 'assets' );
        $p->save_file_data( 'fitfiles', $file_ids[$id], $p->file_path_for_file_row( [ 'file_id' => $file_ids[$id], 'cs_user_id' => USER ] ), $id == 1 ? $damaged : $fit );
    }
}
$p->reprocess_fit_file( $file_ids[3], true );
$sql->insert_or_update( 'fitsession', [ 'cs_user_id' => USER, 'file_id' => $file_ids[1], 'json' => '{"sport":2}' ] );
$summary_of = function( $id ) use ( $one ){ return json_decode( $one( "SELECT json FROM activities WHERE summaryId = '99030$id'" ), true ); };
$content = function( $id ) use ( $p, $sql, $one ){ return $p->query_file( new Paging( [ 'activity_id' => $one( "SELECT activity_id FROM activities WHERE summaryId = '99030$id'" ) ], Paging::SYSTEM_TOKEN, $sql ) ); };
$ids_before = $sql->query_as_array( sprintf( 'SELECT activity_id,file_id FROM activities WHERE cs_user_id = %d ORDER BY activity_id', USER ) );
$repairs = [];
$fix = new HistoryImport( $p, USER, $work, function( $entry ) use ( &$repairs ){ $repairs[] = $entry; } );
list( $items, $counts ) = $fix->plan_repair();
check( $counts === [ 'in the export' => 5, 'summaries to correct' => 2, 'files to restore' => 2, 'of them damaged' => 1, 'files to compute from' => 0, 'files wrong, not in the export' => 0 ], 'counts', $counts );
check( array_column( $items, 'summaryId' ) === [ '990308', '990302', '990301' ], 'only what is wrong, newest first', $items );
check( $summary_of( 1 )['totalElevationGainInMeters'] === 0.82 && $content( 1 ) === $damaged && $repairs === [], 'a plan writes nothing' );
mkdir( "$work/keep" );
$status = array_map( function( $item ) use ( $fix, $work ){ return $fix->repair( $item, "$work/keep" ); }, $items );
check( $status === [ 'summary', 'parsed', 'parsed' ], 'done', $status );
check( $summary_of( 1 ) == array_merge( $summary_of( 1 ), [ 'totalElevationGainInMeters' => 81.5, 'deviceName' => 'as Garmin sent it' ] ) && $summary_of( 8 )['totalElevationGainInMeters'] === 81.5, 'climb corrected, the rest as it was', $summary_of( 1 ) );
check( $content( 1 ) === $fit && $content( 2 ) === $fit, 'files restored' );
check( file_get_contents( "$work/keep/{$file_ids[1]}.fit" ) === $damaged && count( glob( "$work/keep/*" ) ) == 1, 'the damaged one is kept' );
foreach( [ 1, 2 ] as $id ){
    check( $p->fit_file_is_current( $file_ids[$id], true, true ), "$id: session, metrics, efforts and track are up to date" );
}
check( $sql->query_as_array( sprintf( 'SELECT activity_id,file_id FROM activities WHERE cs_user_id = %d ORDER BY activity_id', USER ) ) == $ids_before, 'no new activity, no new id' );
check( $repairs[0]['old'] === [ 'totalElevationGainInMeters' => 0.81 ] && array_column( $repairs, 'was' ) === [ 'absent', 'damaged' ], 'old values in the log', $repairs );
check( $fix->plan_repair()[0] === [], 'again: nothing left to do', $fix->plan_repair()[1] );
// As after a stop between storing a file and computing from it
$sql->execute_query( sprintf( 'DELETE FROM activity_metrics WHERE file_id = %d', $file_ids[1] ) );
$logged_before = count( $repairs );
list( $items, $counts ) = $fix->plan_repair();
check( array_column( $items, 'summaryId' ) === [ '990301' ] && $counts['files to compute from'] == 1 && $counts['files to restore'] == 0, 'stored but not computed from: planned again', $counts );
$status = array_map( function( $item ) use ( $fix, $work ){ return $fix->repair( $item, "$work/keep" ); }, $items );
check( $status === [ 'parsed' ] && $p->fit_file_is_current( $file_ids[1], true, true ) && count( $repairs ) == $logged_before, 'computed, the file not stored again', $status );
// A TCX has no size to check
$tcx = "<?xml version='1.0'?><TrainingCenterDatabase/>";
$sql->execute_query( sprintf( 'DELETE FROM activity_metrics WHERE file_id = %d', $file_ids[3] ) );
$sql->execute_query( sprintf( "UPDATE fitfiles SET fileType = 'TCX' WHERE file_id = %d", $file_ids[3] ) );
$p->save_file_data( 'fitfiles', $file_ids[3], $p->file_path_for_file_row( [ 'file_id' => $file_ids[3], 'cs_user_id' => USER, 'fileType' => 'tcx' ] ), $tcx );
check( $content( 3 ) === $tcx && $fix->plan_repair()[0] === [], 'a stored TCX is left alone', $fix->plan_repair()[1] );
check( $fix->undo( $repairs, false ) === [ 'activities' => 0, 'files' => 0 ], 'undo leaves corrections alone' );
$r = $run( "$user --from=$work --repair --execute --log=$work/log" );
check( $r[0] == 2, 'no repair without a folder for the old files' );
$r = $run( "$user --from=$work --repair" );
check( $r[0] == 0 && str_contains( $r[1], 'nothing repaired, 0 would be' ), 'command line', $r );
array_map( 'unlink', glob( "$work/keep/*" ) );
rmdir( "$work/keep" );

cleanup();
array_map( 'unlink', array_merge( glob( "$work/files/*" ), array_filter( glob( "$work/*" ), 'is_file' ) ) );
rmdir( "$work/files" );
rmdir( $work );
printf( "%d checks, %d failed\n", $count, $failures );
exit( $failures > 0 ? 1 : 0 );
?>
