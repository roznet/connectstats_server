<?php
/**
 *  Integration tests for the best efforts of the app: the job for the last 12 months and the daily cleanup
 *  (api/lib/EffortsHistory.php), and what the app gets (api/lib/EffortsApp.php).
 *
 *      php setup/test_efforts_app_db.php [-v]   # exit code 0 when all pass, -v shows the server log
 *
 *  Needs config.php on the include path (test.py full runs it). Tasks are recorded instead of queued.
 *  Only touches its own rows (cs_user_id 990221-990226, file_id 990221000+, invented) and, in efforts_history,
 *  whoever is in the line. Local database only.
 */

chdir( __DIR__ . '/../api/garmin' );
include_once( '../shared.php' );

$failures = 0;
$count = 0;
$verbose = in_array( '-v', $argv );
function check( $cond, $name, $detail = '' ){
    global $failures, $count, $verbose;
    $logs = $verbose ? '' : ob_get_clean();
    $count++;
    if( $cond ){
        printf( "  ok   %s\n", $name );
    }else{
        $failures++;
        printf( "  FAIL %s %s\n%s", $name, is_string( $detail ) ? $detail : json_encode( $detail ), $logs );
    }
    if( ! $verbose ){
        ob_start();
    }
}

const OLD = 990221;      // there before, asks
const SECOND = 990222;   // asks after OLD
const FRESH = 990223;    // just signed up
const CLIENT = 990224;   // has an AI client
const QUIET = 990225;    // never asks
const BROKEN = 990226;   // files that the storage doesn't give
const FILE0 = 990221000;
const DAY = 86400;

/** Records the tasks and what is read from the storage */
class TestProcess extends GarminProcess {
    public $tasks = [];
    public $queue_down = false;
    public $parsed = [];
    /** Called before a file is parsed */
    public $before = NULL;
    /** @var array path => whether a copy was to be kept */
    public $read = [];
    function exec( $command, $logfile, $not_before_ts = NULL, $queue = NULL ){
        if( $this->queue_down ){
            return false;
        }
        $this->tasks[] = [ $command, $not_before_ts === NULL ? NULL : $not_before_ts - time() ];
        return true;
    }
    function reprocess_fit_file( $file_id, $with_fitsession, $sleep_ms = 0, $efforts = 'kept' ){
        $this->parsed[] = $file_id - FILE0;
        if( $this->before ){
            ( $this->before )( $file_id - FILE0 );
        }
        return parent::reprocess_fit_file( $file_id, $with_fitsession, $sleep_ms, $efforts );
    }
    function retrieve_from_s3_bucket( $bucket, $path, $cache = true ){
        $this->read[$path] = $cache;
        return NULL;
    }
    function taken(){
        $tasks = $this->tasks;
        $this->tasks = [];
        return $tasks;
    }
    function parsed(){
        $parsed = $this->parsed;
        $this->parsed = [];
        return $parsed;
    }
}

if( ! $verbose ){
    ob_start();
}
$p = new TestProcess();
$p->ensure_schema();
/** Who may ask. Everybody, but where it is tested */
$setting = function( $value ) use ( $p ){ $p->api_config[EffortsHistory::SETTING] = $value; };
$setting( 'all' );
if( ! $p->sql->table_exists( 'dev' ) ){
    fwrite( STDERR, "no `dev` table: local database only\n" );
    exit( 2 );
}
$sql = $p->sql;
$x = function( $s ) use ( $sql ){
    if( ! $sql->execute_query( $s ) ){
        fwrite( STDOUT, sprintf( "  SQL ERROR %s: %s\n", $s, $sql->lasterror ) );
    }
};
$one = function( $s ) use ( $sql ){ return array_values( $sql->query_first_row( $s ) ?? [ NULL ] )[0]; };
function cleanup(){
    global $x;
    $ids = join( ',', [ OLD, SECOND, FRESH, CLIENT, QUIET, BROKEN ] );
    foreach( [ 'efforts_history', 'mcp_connections', 'mcp_history', 'activities', 'fitfiles', 'fitsession', 'activity_metrics', 'activity_efforts', 'activity_tracks', 'users' ] as $table ){
        $x( "DELETE FROM `$table` WHERE cs_user_id IN ($ids)" );
    }
    $x( 'DELETE FROM assets WHERE asset_id BETWEEN ' . FILE0 . ' AND ' . ( FILE0 + 999 ) );
}
cleanup();
// Whoever logged in earlier in the suite: ready, and not in the way
$x( "DELETE FROM efforts_history WHERE history_state = 'processing'" );
foreach( [ OLD, SECOND, FRESH, CLIENT, QUIET, BROKEN ] as $id ){
    $x( "INSERT INTO users (cs_user_id, userId) VALUES ($id, 'efforts-app-$id')" );
}

$fit = file_get_contents( __DIR__ . '/../docker/dev/mock/garmin/samples/gearstest.fit' );
$doc = $p->fit_import_document( $fit );
/** A stored file with its activity, $days ago. $path: in the storage instead of the database */
$activity = [];
$file = function( $n, $user, $days, $data, $path = NULL, $linked = true ) use ( $sql, $x, &$activity ){
    $f = FILE0 + $n;
    $stmt = $sql->connection->prepare( 'INSERT INTO assets (asset_id, file_id, tablename, path, data) VALUES (?, ?, "fitfiles", ?, ?)' );
    $stmt->bind_param( 'iiss', $f, $f, $path, $data );
    $stmt->execute();
    $t = time() - $days * DAY;
    $x( sprintf( "INSERT INTO activities (cs_user_id, file_id, startTimeInSeconds, summaryId) VALUES (%d, %s, %d, 'efforts-app-%d')", $user, $linked ? $f : 'NULL', $t, $n ) );
    $activity[$n] = intval( $sql->connection->insert_id );
    $x( sprintf( "INSERT INTO fitfiles (file_id, cs_user_id, fileType, asset_id, activity_id, startTimeInSeconds) VALUES (%d, %d, 'FIT', %d, %s, %d)", $f, $user, $f, $linked ? $activity[$n] : 'NULL', $t ) );
};
$history = $p->efforts_history();
$app = $p->efforts_app();
$row = function( $id ) use ( $sql ){ return $sql->query_first_row( "SELECT * FROM efforts_history WHERE cs_user_id = $id" ); };
$have = function( $id, $table = 'activity_efforts' ) use ( $sql ){
    return array_map( function( $r ){ return $r['file_id'] - FILE0; }, $sql->query_as_array( "SELECT DISTINCT file_id FROM $table WHERE cs_user_id = $id ORDER BY file_id" ) );
};
/** All the pages of a sync: [files in the order they came, the last answer, pages] */
$sync = function( $id, $since = '', $limit = 200 ) use ( $app ){
    $files = [];
    for( $pages = 1; $pages < 50; $pages++ ){
        $a = $app->curves( $id, $since, $limit );
        $files = array_merge( $files, array_map( function( $c ){ return $c['file_id'] - FILE0; }, $a['curves'] ) );
        $since = $a['cursor'];
        if( ! $a['more'] ){
            break;
        }
    }
    return [ $files, $a, $pages ];
};
/** As if everything until now was written $s seconds ago */
$age = function( $id, $s ) use ( $x ){ $x( "UPDATE activity_efforts SET ts = ts - INTERVAL $s SECOND WHERE cs_user_id = $id" ); };
$run = [ EffortsHistory::TASK, NULL ];

fwrite( STDOUT, "Import\n" );
$file( 1, QUIET, 1, $fit );
check( $p->save_activity_efforts( FILE0 + 1, $doc ) === count( ActivityEfforts::METRICS ) && $p->save_activity_tracks( FILE0 + 1, $doc ) === 0 && $have( QUIET ) == [ 1 ] && $have( QUIET, 'activity_tracks' ) == [], 'without an AI client: curves, no track' );
$a = $app->curves( QUIET, '' );
check( $a['state'] == 'none' && $a['data_since'] === NULL && $a['files_total'] === NULL && count( $a['curves'] ) == 1 && $row( QUIET ) === NULL, 'never asked: none, with the curves of new files, and reading is not asking', $a );
$c = $a['curves'][0];
check( array_keys( $a ) == [ 'state', 'files_done', 'files_total', 'data_since', 'efforts_version', 'reset', 'curves', 'cursor', 'more' ] && $a['reset'] === true
       && array_keys( $c ) == [ 'file_id', 'activity_id', 'efforts_version', 'sessions' ] && $c['activity_id'] === $activity[1] && $c['efforts_version'] === ActivityEfforts::VERSION
       && array_keys( $c['sessions'][0] ) == [ 'session', 'start_ts', 'power', 'developer_power', 'hr', 'pace' ] && $c['sessions'][0]['start_ts'] === 1646136217, 'the shape of an answer', $a );
check( $c['sessions'][0]['power'] === [ 'points' => [], 'joined' => [] ] && $c['sessions'][0]['developer_power'] === [ 'points' => [], 'joined' => [] ] && $c['sessions'][0]['hr']['points'][0][0] === 60, 'not recorded is an empty list', $c );
$x( 'UPDATE activity_efforts SET points = NULL, joined = NULL WHERE file_id = ' . ( FILE0 + 1 ) );
$s = $app->curves( QUIET, '' )['curves'][0]['sessions'][0];
check( $s['power'] === NULL && $s['developer_power'] === NULL && $s['hr'] === NULL && $s['pace'] === NULL, 'not calculated is null', $s );

check( $history->new_user( FRESH ) && $app->curves( FRESH, '' )['state'] == 'ready' && $p->taken() == [], 'a new user is ready from the start' );
$a = $app->curves( FRESH, '' );
check( $a['data_since'] === gmdate( 'Y-m-d', time() - $p->backfill()->initial_days() * DAY ) && $a['curves'] === [], 'complete from the first day of the first backfill', $a );

fwrite( STDOUT, "The job\n" );
// 10 to 14: OLD. 15 is too old, 16 not a FIT file
foreach( [ 15 => 500, 10 => 300, 11 => 200, 16 => 100, 12 => 50, 13 => 10 ] as $n => $days ){
    $file( $n, OLD, $days, $n == 16 ? 'not a FIT file' : $fit );
}
$p->save_activity_efforts( FILE0 + 13, $doc );
$p->save_activity_metrics( FILE0 + 13, $doc );
$file( 20, SECOND, 5, $fit );
$file( 21, SECOND, 6, $fit );
$a = $app->start( OLD );
check( $a == [ 'state' => 'processing', 'files_done' => 0, 'files_total' => 5, 'data_since' => NULL ] && $p->taken() == [ $run ], 'asked: processing, and queued', $a );
$before = $row( OLD );
check( $app->start( OLD ) == $a && $p->taken() == [] && $row( OLD ) == $before, 'asked again: nothing changes' );
$x( 'UPDATE efforts_history SET requested_at = requested_at - 5 WHERE cs_user_id = ' . OLD );
check( $app->start( SECOND )['files_total'] == 2 && $p->taken() == [ $run ], 'somebody else asks' );

$other = new TestProcess();
$other->sql->connection->query( "SELECT GET_LOCK(CONCAT('efforts_history.', DATABASE()), 0)" );
check( $history->run() && $p->parsed() == [] && $p->taken() == [], 'a second task at the same time does nothing' );
$other->sql->connection->query( "SELECT RELEASE_LOCK(CONCAT('efforts_history.', DATABASE()))" );

$p->before = function(){ usleep( 200000 ); };
check( $history->run( 0.1 ) && $p->taken() == [ $run ] && $p->parsed() == [ 16 ] && $row( OLD )['next_file_id'] == FILE0 + 16, 'newest first, and the next task goes on', $row( OLD ) );
$a = $app->curves( OLD, '' );
check( $a['state'] == 'processing' && $a['files_done'] == 1 && $a['files_total'] == 5 && $a['data_since'] === NULL && count( $a['curves'] ) == 1, 'the app sees how far it is, and the curves that are there', $a );
$x( 'RENAME TABLE activity_metrics TO activity_metrics_gone' );
$r = [ $history->run(), $row( OLD )['attempts'], $row( OLD )['next_file_id'], $p->taken(), $p->parsed() ];
$x( 'RENAME TABLE activity_metrics_gone TO activity_metrics' );
check( $r[0] === false && $r[1] == 1 && $r[2] == FILE0 + 14 && $r[3] == [ [ $run[0], 121 ] ] && $r[4] == [ 13 ], 'a failed write: the same file again, later', $r );
check( $history->run() && $p->parsed() == [] && $p->taken() == [], 'not before its time, and nobody passes in front' );
$x( 'UPDATE efforts_history SET retry_at = 1 WHERE cs_user_id = ' . OLD );
// A file comes in while the job runs: its import has the newest file_id, already behind the job
$p->before = function( $n ) use ( $p, $file, $fit, $doc ){
    if( $n == 11 ){
        $file( 17, OLD, 0, $fit );
        $p->save_activity_efforts( FILE0 + 17, $doc );
        $p->save_activity_metrics( FILE0 + 17, $doc );
    }
};
check( $history->run() && $p->taken() == [] && $p->parsed() == [ 12, 11, 10, 21, 20 ], 'then the rest, past the one that is up to date, and the next in line after the first is ready' );
$p->before = NULL;
$r = $row( OLD );
check( $r['history_state'] == 'ready' && $r['finished_at'] > 0 && $r['attempts'] == 0 && $have( OLD ) == [ 10, 11, 12, 13, 17 ] && $row( SECOND )['history_state'] == 'ready' && $have( SECOND ) == [ 20, 21 ], 'both ready, without the file that is too old', [ $r, $have( OLD ) ] );
check( $have( OLD, 'activity_metrics' ) == [ 10, 11, 12, 13, 17 ] && $have( OLD, 'activity_tracks' ) == [] && $have( OLD, 'fitsession' ) == [], 'metrics too, but no session and no track' );
$got = $sync( OLD );
$sorted = $got[0];
sort( $sorted );
check( $got[1]['state'] == 'ready' && $got[1]['files_done'] === NULL && $got[1]['data_since'] === gmdate( 'Y-m-d', EffortsHistory::months_ago() ) && $sorted == [ 10, 11, 12, 13, 17 ], 'the app has each once, and since when they are complete', $got );
$before = $row( OLD );
check( $app->start( OLD )['state'] == 'ready' && $p->taken() == [] && $row( OLD ) == $before && $app->start( FRESH )['state'] == 'ready' && $p->taken() == [], 'asked again when ready: nothing changes' );
check( EffortsHistory::months_ago( gmmktime( 15, 0, 0, 2, 28, 2027 ) ) == gmmktime( 0, 0, 0, 2, 28, 2026 ), '12 months are from the same day of last year' );

fwrite( STDOUT, "What goes wrong\n" );
for( $n = 30; $n < 37; $n++ ){
    $file( $n, BROKEN, 40 - $n, NULL, "s3:efforts/$n.fit" );
}
$app->start( BROKEN );
$p->taken();
check( $history->run() === false && $row( BROKEN )['history_state'] == 'failed' && $p->parsed() == [ 36, 35, 34, 33, 32 ] && $app->curves( BROKEN, '' )['state'] == 'failed' && $p->taken() == [], 'the storage gives nothing: failed after five, not "ready" with nothing', $row( BROKEN ) );
check( count( $p->read ) == 5 && ! in_array( true, $p->read, true ), 'and what it reads is not kept in the cache', $p->read );
$p->queue_down = true;
check( $app->start( BROKEN )['state'] == 'processing' && $p->taken() == [], 'asked again: another try, also when the queue does not answer' );
$p->queue_down = false;
check( $app->curves( BROKEN, '' )['state'] == 'processing' && $p->taken() == [], 'a line that just moved is left alone' );
$x( 'UPDATE efforts_history SET updated_at = updated_at - 1900 WHERE cs_user_id = ' . BROKEN );
check( $app->curves( BROKEN, '' )['state'] == 'processing' && $p->taken() == [ $run ] && $app->curves( BROKEN, '' ) && $p->taken() == [], 'a line that stood still is woken up, once' );
$x( 'UPDATE assets SET path = NULL WHERE asset_id BETWEEN ' . ( FILE0 + 30 ) . ' AND ' . ( FILE0 + 36 ) );
$p->before = function( $n ) use ( $x ){
    if( $n == 34 ){
        $x( 'DELETE FROM efforts_history WHERE cs_user_id = ' . BROKEN );
    }
};
check( $history->run() && $p->parsed() == [ 36, 35, 34 ] && $row( BROKEN ) === NULL && $p->taken() == [], 'the request is gone: the job stops, and does not bring it back' );
$p->before = NULL;
$app->start( BROKEN );
$x( 'UPDATE efforts_history SET attempts = 4 WHERE cs_user_id = ' . BROKEN );
$p->taken();
$x( 'UPDATE assets SET data = ' . "X'" . bin2hex( $fit ) . "' WHERE asset_id = " . ( FILE0 + 36 ) );
$x( 'RENAME TABLE activity_metrics TO activity_metrics_gone' );
$r = [ $history->run(), $row( BROKEN )['history_state'], $p->taken() ];
$x( 'RENAME TABLE activity_metrics_gone TO activity_metrics' );
check( $r === [ false, 'failed', [] ], 'five failed writes: given up, for the next in line', $r );
$x( 'RENAME TABLE activities TO activities_gone' );
$x( "UPDATE efforts_history SET history_state = 'processing' WHERE cs_user_id = " . BROKEN );
$r = [ $history->run(), $row( BROKEN )['history_state'] ];
$x( 'RENAME TABLE activities_gone TO activities' );
check( $r === [ false, 'processing' ], 'activities can not be read: not "ready"', $r );
$x( 'DELETE FROM efforts_history WHERE cs_user_id = ' . BROKEN );
$x( 'RENAME TABLE efforts_history TO efforts_history_gone' );
$r = [ $app->curves( OLD, '' ), $app->start( OLD ), $history->run(), $history->cleanup( true ) ];
$x( 'RENAME TABLE efforts_history_gone TO efforts_history' );
check( $r === [ false, false, false, false ], 'a table that can not be read is a failure, never "none"', $r );
$p->taken();
$p->parsed();

fwrite( STDOUT, "The cursor\n" );
$age( OLD, 5000 );
$x( 'UPDATE activity_efforts SET ts = NOW() - INTERVAL 4000 SECOND WHERE file_id IN (' . ( FILE0 + 10 ) . ',' . ( FILE0 + 13 ) . ')' );
$got = $sync( OLD, '', 2 );
$all = $got[0];
sort( $all );
check( $got[2] == 3 && $all == [ 10, 11, 12, 13, 17 ] && array_slice( $got[0], 3 ) == [ 10, 13 ], 'pages, in the order of the changes, files of one second included', $got[0] );
$cursor = $got[1]['cursor'];
$again = $sync( OLD, $cursor );
check( $again[0] == [] && $again[1]['reset'] === false, 'then only what is new', $again );
$file( 18, OLD, 0, $fit );
$p->save_activity_efforts( FILE0 + 18, $doc );
$x( 'UPDATE activity_efforts SET ts = NOW() - INTERVAL 120 SECOND WHERE file_id = ' . ( FILE0 + 18 ) );
check( $sync( OLD, $cursor )[0] == [ 18 ], 'also what was being written during the last sync' );
$age( OLD, 1000 );
$a = $app->curves( OLD, '', 2 );
$x( 'UPDATE activity_efforts SET ts = NOW() WHERE file_id = ' . ( FILE0 + 11 ) );
$got = $sync( OLD, $a['cursor'], 2 );
check( in_array( 11, $got[0] ) && $sync( OLD, $got[1]['cursor'] )[0] == [ 11 ], 'a file saved between two pages is not missed', $got );
// Linked to its activity later
$file( 19, OLD, 0, $fit, NULL, false );
$p->save_activity_efforts( FILE0 + 19, $doc );
$age( OLD, 5000 );
$got = $sync( OLD );
check( ! in_array( 19, $got[0] ), 'a file without its activity is not sent' );
$x( "UPDATE activities SET file_id = " . ( FILE0 + 19 ) . " WHERE activity_id = {$activity[19]}" );
$p->efforts_were_linked( FILE0 + 19 );
$a = $app->curves( OLD, $got[1]['cursor'] );
check( count( $a['curves'] ) == 1 && $a['curves'][0]['activity_id'] === $activity[19], 'but once it has one', $a['curves'] );
$x( "UPDATE activities SET parent_activity_id = {$activity[18]} WHERE activity_id = {$activity[19]}" );
check( $app->curves( OLD, $got[1]['cursor'] )['curves'][0]['activity_id'] === $activity[18], 'a leg of a multisport goes by its parent, as in search' );
$two = $doc;
$two['messages']['session'][] = [ 'start_time' => 1700000000 ] + $doc['messages']['session'][0];
$two['efforts']['sessions'][] = $doc['efforts']['sessions'][0];
$p->save_activity_efforts( FILE0 + 18, $two );
$s = array_column( $app->curves( OLD, $got[1]['cursor'] )['curves'], 'sessions', 'file_id' )[FILE0 + 18];
check( array_column( $s, 'session' ) === [ 0, 1 ] && array_column( $s, 'start_ts' ) === [ 1646136217, 1700000000 ], 'each session of a file', $s );
check( $app->curves( OLD, 'x' )['reset'] === true && $app->curves( SECOND, $cursor )['reset'] === ( $row( SECOND )['created_at'] != $row( OLD )['created_at'] )
       && array_unique( array_map( function( $c ) use ( $have ){ return in_array( $c['file_id'] - FILE0, $have( SECOND ) ); }, $app->curves( SECOND, '' )['curves'] ) ) == [ true ],
       'a cursor that makes no sense starts again, and nobody gets the files of others' );

fwrite( STDOUT, "A new version of the calculation\n" );
$x( 'UPDATE activity_efforts SET efforts_version = efforts_version - 1 WHERE cs_user_id = ' . SECOND );
$x( 'UPDATE efforts_history SET efforts_version = efforts_version - 1, since_ts = since_ts - 86400 * 100 WHERE cs_user_id = ' . SECOND );
$since = $row( SECOND )['since_ts'];
$old = preg_replace( '/^1\.\d+/', '1.' . ( ActivityEfforts::VERSION - 1 ), $sync( SECOND )[1]['cursor'] );
$p->taken();
check( $row( SECOND )['history_state'] == 'processing', 'the app opens it: they are calculated again without asking' );
$a = $app->curves( SECOND, $old );
check( $a['state'] == 'processing' && $a['files_total'] == 2 && $a['reset'] === true && $a['curves'] == [], 'until then it starts again, and no curve of the old version is sent', $a );
check( $history->run() && $p->parsed() == [ 21, 20 ] && $row( SECOND )['history_state'] == 'ready' && $row( SECOND )['since_ts'] == $since && count( $app->curves( SECOND, $a['cursor'] )['curves'] ) == 2, 'then all of them, as far back as before', $row( SECOND ) );
$x( "UPDATE efforts_history SET history_state = 'processing', efforts_version = efforts_version - 1, next_file_id = " . ( FILE0 + 1 ) . ', files_done = 9 WHERE cs_user_id = ' . SECOND );
$x( 'UPDATE activity_efforts SET efforts_version = efforts_version - 1 WHERE cs_user_id = ' . SECOND );
check( $history->run() && $p->parsed() == [ 21, 20 ] && $row( SECOND )['files_done'] == 2 && $row( SECOND )['efforts_version'] == ActivityEfforts::VERSION, 'a new version in the middle of the job: from the newest file again', $row( SECOND ) );
$p->taken();

fwrite( STDOUT, "Who may ask\n" );
$state = function( $id ) use ( $app ){ return $app->curves( $id, '' )['state']; };
$x( 'DELETE FROM efforts_history WHERE cs_user_id IN (' . join( ',', [ QUIET, BROKEN ] ) . ')' );
unset( $p->api_config[EffortsHistory::SETTING] );
$a = $app->curves( QUIET, '' );
check( $a['state'] === 'not_offered' && $a['files_total'] === NULL && $a['data_since'] === NULL && count( $a['curves'] ) == 1, 'without the setting nobody: a state of its own, with the curves of new files', $a );
check( $app->start( QUIET ) === [ 'state' => 'not_offered', 'files_done' => NULL, 'files_total' => NULL, 'data_since' => NULL ] && $row( QUIET ) === NULL && $p->taken() == [], 'asking anyway starts nothing', $row( QUIET ) );
$file( 2, QUIET, 0, $fit );
$new_curves = $p->save_activity_efforts( FILE0 + 2, $doc );
check( $new_curves === count( ActivityEfforts::METRICS ) && $have( QUIET ) == [ 1, 2 ], 'and new files still get theirs', $new_curves );
foreach( [ NULL, [], '', 'ALL', (string)QUIET, QUIET, true, [ 'all' ], [ true, [ QUIET ] ], [ OLD ] ] as $value ){
    $setting( $value );
    check( $state( QUIET ) === 'not_offered', 'not with ' . json_encode( $value ) );
}
check( $p->users_in_setting( EffortsHistory::SETTING ) === [ OLD ], 'the list as numbers' );
foreach( [ 'all', [ OLD, QUIET ], [ (string)QUIET ] ] as $value ){
    $setting( $value );
    check( $state( QUIET ) === 'none', 'offered with ' . json_encode( $value ) );
}
$setting( [ QUIET ] );
check( $state( OLD ) === 'ready' && $state( FRESH ) === 'ready' && $app->start( OLD )['state'] === 'ready' && $p->taken() == [], 'who has a row keeps seeing their state' );
$x( "INSERT INTO efforts_history (cs_user_id, history_state, since_ts, efforts_version, created_at, requested_at, updated_at, used_at) VALUES (" . BROKEN . ", 'failed', 1, " . ActivityEfforts::VERSION . ', 1, 1, 1, UNIX_TIMESTAMP())' );
$before = $row( BROKEN );
check( $app->start( BROKEN )['state'] === 'failed' && $row( BROKEN ) == $before && $p->taken() == [], 'after a failure, no other try' );

fwrite( STDOUT, "Turned off while people wait\n" );
$setting( 'all' );
$x( 'DELETE FROM activity_efforts WHERE cs_user_id IN (' . SECOND . ',' . QUIET . ')' );
$x( 'DELETE FROM efforts_history WHERE cs_user_id IN (' . SECOND . ',' . QUIET . ')' );
$app->start( SECOND );
$x( 'UPDATE efforts_history SET requested_at = requested_at - 5 WHERE cs_user_id = ' . SECOND );
$app->start( QUIET );
$p->taken();
$p->parsed();
$setting( [ QUIET ] );
check( $history->run() && $p->parsed() == [ 2, 1 ] && $p->taken() == [] && $state( QUIET ) === 'ready', 'the job passes over the first in line, who is paused, and does not come back for them' );
$a = $app->curves( SECOND, '' );
check( $a['state'] === 'processing' && $a['files_done'] === 0 && $a['files_total'] === 2 && $a['data_since'] === NULL, 'who still sees where they were', $a );
$x( 'UPDATE efforts_history SET updated_at = updated_at - 1900 WHERE cs_user_id = ' . SECOND );
check( $state( SECOND ) === 'processing' && $history->wake() === false && $p->taken() == [], 'a line of paused ones only is not woken up' );
$setting( [ SECOND ] );
check( $state( SECOND ) === 'processing' && $p->taken() == [ $run ] && $history->run() && $p->parsed() == [ 21, 20 ] && $state( SECOND ) === 'ready', 'on again: it goes on without asking', $row( SECOND ) );

$setting( [] );
$x( 'UPDATE activity_efforts SET efforts_version = efforts_version - 1 WHERE cs_user_id = ' . SECOND );
$x( 'UPDATE efforts_history SET efforts_version = efforts_version - 1 WHERE cs_user_id = ' . SECOND );
$a = $app->curves( SECOND, '' );
check( $a['state'] === 'processing' && $a['curves'] === [] && $p->taken() == [] && $history->run() && $p->parsed() == [], 'a new version while it is off: never "ready" without the curves, and nothing is calculated', $a );
$other_app = $app->start( SECOND, true );
check( $other_app['state'] === 'processing' && $p->taken() == [ $run ] && $history->run() && $p->parsed() == [ 21, 20 ] && $state( SECOND ) === 'ready', 'started by hand: a paused one too, whatever the setting says', $row( SECOND ) );
$x( 'DELETE FROM efforts_history WHERE cs_user_id = ' . QUIET );
check( $app->start( QUIET, true )['state'] === 'processing' && $p->taken() == [ $run ] && $history->run() && $state( QUIET ) === 'ready' && $row( QUIET )['by_hand'] == 1, 'or one who never asked', $row( QUIET ) );
$x( 'UPDATE efforts_history SET efforts_version = efforts_version - 1 WHERE cs_user_id = ' . QUIET );
check( $state( QUIET ) === 'processing' && $row( QUIET )['by_hand'] == 0 && $p->taken() == [], 'by hand is for that time only' );
$x( 'DELETE FROM efforts_history WHERE cs_user_id IN (' . QUIET . ',' . BROKEN . ')' );
$x( 'INSERT INTO mcp_history (cs_user_id, started_at, updated_at) VALUES (' . QUIET . ', UNIX_TIMESTAMP(), UNIX_TIMESTAMP())' );
check( $state( QUIET ) === 'not_offered' && $row( QUIET ) === NULL && $p->taken() == [], 'connecting an AI client does not get around it' );
$x( "UPDATE mcp_history SET history_state = 'done', efforts_version = " . ActivityEfforts::VERSION . ' WHERE cs_user_id = ' . QUIET );
check( $state( QUIET ) === 'ready' && $p->taken() == [], 'but what was calculated for it is there' );
$x( 'DELETE FROM mcp_history WHERE cs_user_id = ' . QUIET );
$p->parsed();
$setting( 'all' );

fwrite( STDOUT, "With an AI client\n" );
$file( 41, CLIENT, 700, $fit );
$file( 42, CLIENT, 20, $fit );
$x( sprintf( "INSERT INTO mcp_connections (cs_user_id, pairing_id, client_id, client_name, browser, scopes, created_at, expires_at) VALUES (%d, 990224000, 'https://client.example', 'Claude', 'b', 'activities:read', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 86400)", CLIENT ) );
$p->mcp_history()->start( CLIENT );
$p->taken();
$a = $app->curves( CLIENT, '' );
check( $a['state'] == 'processing' && $p->taken() == [ $run ], 'connecting it was asking: the last 12 months are on their way', $a );
check( $p->mcp_history()->run( CLIENT ) && $have( CLIENT ) == [ 41, 42 ] && $have( CLIENT, 'activity_tracks' ) == [ 41, 42 ], 'its own job does the whole history, with tracks, as before' );
$x( 'UPDATE activity_efforts SET start_time = UNIX_TIMESTAMP() - 86400 * IF(file_id = ' . ( FILE0 + 41 ) . ', 700, 20) WHERE cs_user_id = ' . CLIENT );
$a = $app->curves( CLIENT, '' );
check( $a['state'] == 'ready' && $a['data_since'] === gmdate( 'Y-m-d', time() - 700 * DAY ) && count( $a['curves'] ) == 2, 'and the app has it all, before its own turn came', $a );
$p->parsed();
check( $history->run() && $p->parsed() == [] && $row( CLIENT )['history_state'] == 'ready', 'which then finds nothing to do' );
$x( 'DELETE FROM efforts_history WHERE cs_user_id = ' . CLIENT );
$p->taken();
check( $app->curves( CLIENT, '' )['state'] == 'ready' && $row( CLIENT )['history_state'] == 'ready' && $p->taken() == [], 'whole history before the app ever asked: ready at once' );
$x( 'UPDATE mcp_history SET efforts_version = NULL WHERE cs_user_id = ' . CLIENT );
$a = $app->curves( CLIENT, '' );
check( $a['state'] == 'ready' && $a['data_since'] === gmdate( 'Y-m-d', EffortsHistory::months_ago() ), 'a history from before the versions were noted promises no more than 12 months', $a );

fwrite( STDOUT, "Cleanup\n" );
$gone = function( $user, $days ) use ( $x ){
    $x( "UPDATE mcp_connections SET revoked_at = UNIX_TIMESTAMP() - 86400 * $days WHERE cs_user_id = $user" );
    $x( "UPDATE mcp_history SET updated_at = LEAST(updated_at, UNIX_TIMESTAMP() - 86400 * $days) WHERE cs_user_id = $user" );
};
$counted = function() use ( $have ){ return [ $have( OLD ), $have( SECOND ), $have( CLIENT ), $have( CLIENT, 'activity_tracks' ) ]; };
$start = function( $n, $days ) use ( $x ){ $x( "UPDATE activity_efforts SET start_time = UNIX_TIMESTAMP() - 86400 * $days WHERE file_id = " . ( FILE0 + $n ) ); };
foreach( [ OLD => 100, SECOND => 100, CLIENT => 100 ] as $user => $days ){
    $x( "UPDATE activity_efforts SET start_time = UNIX_TIMESTAMP() - 86400 * $days WHERE cs_user_id = $user" );
}
$start( 41, 700 );
$gone( CLIENT, 29 );
$before = $counted();
check( $history->cleanup( true ) !== false && $counted() == $before && $p->has_ai_client( CLIENT ) === true, 'disconnected for 29 days: all stays' );
$gone( CLIENT, 31 );
$x( sprintf( "INSERT INTO mcp_connections (cs_user_id, pairing_id, client_id, client_name, browser, scopes, created_at, expires_at) VALUES (%d, 990224001, 'https://client.example', 'Claude', 'b', 'activities:read', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 86400)", CLIENT ) );
check( $history->cleanup( true ) !== false && $counted() == $before, 'nor when another one is connected' );
$x( 'DELETE FROM mcp_connections WHERE pairing_id = 990224001' );
$dry = $history->cleanup( false );
check( $counted() == $before && $p->has_ai_client( CLIENT ) === true && $dry['AI clients disconnected'] >= 1 && $dry['tracks'] >= 2 && $dry['best efforts'] >= 4, 'a dry run counts and changes nothing', $dry );
$done = $history->cleanup( true );
check( $done == $dry && $p->has_ai_client( CLIENT ) === false && $have( CLIENT ) == [ 42 ] && $have( CLIENT, 'activity_tracks' ) == [], 'after 30 days: tracks and older curves go, the last 12 months stay for the app', [ $dry, $done ] );
$a = $app->curves( CLIENT, '' );
check( $a['state'] == 'ready' && $a['data_since'] === gmdate( 'Y-m-d', EffortsHistory::months_ago() ), 'which says so', $a );

$start( 10, 500 );
$start( 11, 380 );
$x( 'UPDATE efforts_history SET since_ts = UNIX_TIMESTAMP() - 86400 * 400 WHERE cs_user_id = ' . OLD );
$history->cleanup( true );
check( $have( OLD ) == [ 11, 12, 13, 17, 18, 19 ] && $row( OLD )['history_state'] == 'ready', 'who uses it keeps what the app was told is complete', $have( OLD ) );
$x( 'UPDATE efforts_history SET used_at = UNIX_TIMESTAMP() - 86400 * 364 WHERE cs_user_id = ' . OLD );
$history->cleanup( true );
check( $row( OLD ) !== NULL && in_array( 11, $have( OLD ) ), 'not used for 364 days: nothing' );
$cursor = $sync( OLD )[1]['cursor'];
check( $row( OLD )['used_at'] > time() - 60, 'opening it counts as using it' );
$x( 'UPDATE efforts_history SET used_at = UNIX_TIMESTAMP() - 86400 * 366, created_at = created_at - 1 WHERE cs_user_id = ' . OLD );
$history->cleanup( true );
$a = $app->curves( OLD, $cursor );
check( $row( OLD ) === NULL && $have( OLD ) == [ 12, 13, 17, 18, 19 ] && $a['state'] == 'none' && $a['reset'] === true && count( $a['curves'] ) == 5, 'for a year: back to none and the last 12 months, and the app starts again', [ $have( OLD ), $a['state'], $a['reset'] ] );
check( $app->start( OLD )['state'] == 'processing' && $p->taken() == [ $run ], 'and can ask again' );
$x( 'UPDATE efforts_history SET updated_at = updated_at - 1900 WHERE cs_user_id = ' . OLD );
$history->cleanup( true );
check( $p->taken() == [ $run ], 'the cleanup also wakes a line that stood still' );

// --- end

if( ! $verbose ){
    ob_end_clean();
}
cleanup();
printf( "\n%d checks, %d failed\n", $count, $failures );
exit( $failures ? 1 : 0 );
