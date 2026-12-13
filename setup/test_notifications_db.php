<?php
/**
 *  Integration tests for push notifications: the real server code against the database,
 *  with a mock APNs (setup/mock/apns.php) served by `php -S` on localhost.
 *
 *      php setup/test_notifications_db.php [-v]   # exit code 0 when all pass, -v shows the server log
 *
 *  Needs config.php on the include path, like every api script (test.py full runs it).
 *  It only touches its own rows (cs_user_id 990001-990003, activity_id 99000000+,
 *  device tokens test-*), deletes them before and after, and overrides the apn_* config
 *  in memory, so it never talks to Apple.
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
        printf( "  FAIL %s %s\n", $name, $detail );
        // the server's own log lines since the last check, to see why
        echo $logs;
    }
    if( ! $verbose ){
        ob_start();
    }
}

const USER = 990001;          // active, three devices
const USER_INACTIVE = 990002; // last seen years ago
const USER_FAIL = 990003;     // active, its only device answers 500
const ID0 = 99000000;

// --- mock APNs

$work = sys_get_temp_dir() . '/cs_test_notifications_' . getmypid();
@mkdir( $work );
$log = "$work/apns.log";

$port = 0;
for( $try = 0; $try < 20 && $port == 0; $try++ ){
    $candidate = rand( 20000, 40000 );
    $sock = @stream_socket_server( "tcp://127.0.0.1:$candidate" );
    if( $sock ){
        fclose( $sock );
        $port = $candidate;
    }
}
$server = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/mock/apns.php' ],
                     [ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', "$work/server.log", 'a' ], 2 => [ 'file', "$work/server.log", 'a' ] ],
                     $pipes, NULL, [ 'MOCK_APNS_LOG' => $log ] );
for( $i = 0; $i < 50; $i++ ){
    if( $s = @fsockopen( '127.0.0.1', $port ) ){
        fclose( $s );
        break;
    }
    usleep( 100000 );
}

function mock_requests() : array {
    global $log;
    if( ! file_exists( $log ) ){
        return [];
    }
    return array_map( function( $l ){ return json_decode( $l, true ); }, file( $log, FILE_IGNORE_NEW_LINES ) );
}
function reset_mock(){
    global $log;
    @unlink( $log );
}
function requests_for( array $requests, string $token ) : array {
    return array_values( array_filter( $requests, function( $r ) use ( $token ){ return basename( $r['path'] ) == $token; } ) );
}

// --- server with the apn config pointing at the mock

$key = openssl_pkey_new( [ 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ] );
openssl_pkey_export( $key, $pem );
file_put_contents( "$work/key.p8", $pem );
$kid = 'TEST' . getmypid();

if( ! $verbose ){
    ob_start(); // the server logs every step: show it only for a failure (or with -v)
}
$p = new GarminProcess();
$p->verbose = false;
$p->api_config = array_merge( $p->api_config, [
    'apn_keyfile' => "$work/key.p8",
    'apn_keyid' => $kid,
    'apn_teamid' => 'TEAMTEST01',
    'apn_bundleid' => 'net.ro-z.connectstats',
    'apn_url' => "http://127.0.0.1:$port/production",
    'apn_url_sandbox' => "http://127.0.0.1:$port/sandbox",
    'apn_allow_in_sandbox' => true,
    'notification_max_age_hours' => 48,
    'notification_fallback_minutes' => 10,
    'tmp' => $work,
] );
$p->ensure_schema();

$sql = $p->sql;
$q = function( $s ) use ( $sql ){ return $sql->query_as_array( $s ); };
$x = function( $s ) use ( $sql ){
    if( ! $sql->execute_query( $s ) ){
        printf( "  SQL ERROR %s: %s\n", $s, $sql->lasterror );
    }
};

function cleanup(){
    global $x;
    $users = implode( ',', [ USER, USER_INACTIVE, USER_FAIL ] );
    $x( sprintf( 'DELETE FROM notifications_activities WHERE activity_id >= %d AND activity_id < %d', ID0, ID0 + 1000 ) );
    $x( sprintf( 'DELETE FROM activities WHERE activity_id >= %d AND activity_id < %d', ID0, ID0 + 1000 ) );
    $x( sprintf( 'DELETE FROM fitfiles WHERE file_id >= %d AND file_id < %d', ID0, ID0 + 1000 ) );
    $x( "DELETE FROM notifications WHERE cs_user_id IN ($users)" );
    $x( "DELETE FROM notifications_devices WHERE cs_user_id IN ($users)" );
    $x( "DELETE FROM users_usage WHERE cs_user_id IN ($users)" );
    $x( "DELETE FROM backfills WHERE cs_user_id IN ($users)" );
}
cleanup();

$now = time();
$x( sprintf( "INSERT INTO users_usage (cs_user_id, days, last_ts) VALUES (%d, 3, NOW()), (%d, 3, '2020-01-01'), (%d, 3, NOW())", USER, USER_INACTIVE, USER_FAIL ) );

$run = [ 'activityType' => 'RUNNING', 'activityName' => 'Morning Run', 'distanceInMeters' => 10000, 'durationInSeconds' => 3000 ];
$ride = [ 'activityType' => 'CYCLING', 'distanceInMeters' => 40000, 'durationInSeconds' => 4800 ];
$transition = [ 'activityType' => 'TRANSITION', 'durationInSeconds' => 60 ];

function add_activity( int $n, int $user, int $start, array $summary, bool $with_fit = false, ?int $parent = NULL ){
    global $x;
    $x( sprintf( "INSERT INTO activities (activity_id, cs_user_id, startTimeInSeconds, json, file_id, parent_activity_id, summaryId) VALUES (%d, %d, %d, '%s', NULL, %s, 'test%d')",
                 ID0 + $n, $user, $start, addslashes( json_encode( $summary ) ), $parent ? ID0 + $parent : 'NULL', ID0 + $n ) );
    if( $with_fit ){
        add_fit( $n, $user, $start );
    }
}
function add_fit( int $n, int $user, int $start ){
    global $x;
    // linked both ways, as process() does
    $x( sprintf( 'INSERT INTO fitfiles (file_id, cs_user_id, asset_id, startTimeInSeconds, activity_id) VALUES (%d, %d, %d, %d, %d)', ID0 + $n, $user, ID0 + $n, $start, ID0 + $n ) );
    $x( sprintf( 'UPDATE activities SET file_id = %d WHERE activity_id = %d', ID0 + $n, ID0 + $n ) );
}
function claim( int $n ){
    global $q;
    $rows = $q( sprintf( 'SELECT notification_id FROM notifications_activities WHERE activity_id = %d', ID0 + $n ) );
    return count( $rows ) ? intval( $rows[0]['notification_id'] ) : NULL;
}

fwrite( STDOUT, "Registration\n" );

$p->notification_register( USER, [ 'notification_enabled' => 1, 'notification_device_token' => 'test-prod', 'notification_push_type' => 1 ] );
$p->notification_register( USER, [ 'notification_enabled' => 1, 'notification_device_token' => 'test-sandbox', 'notification_push_type' => 1,
                                   'notification_environment' => 'sandbox', 'notification_units' => 'imperial' ] );
$p->notification_register( USER, [ 'notification_enabled' => 1, 'notification_device_token' => 'dead-test', 'notification_push_type' => 1,
                                   'notification_environment' => 'bogus', 'notification_units' => 'bogus' ] );
$p->notification_register( USER_INACTIVE, [ 'notification_enabled' => 1, 'notification_device_token' => 'test-inactive', 'notification_push_type' => 1 ] );
$p->notification_register( USER_FAIL, [ 'notification_enabled' => 1, 'notification_device_token' => 'fail-test', 'notification_push_type' => 1 ] );

$devices = [];
foreach( $q( sprintf( 'SELECT * FROM notifications_devices WHERE cs_user_id IN (%d,%d,%d)', USER, USER_INACTIVE, USER_FAIL ) ) as $row ){
    $devices[ $row['device_token'] ] = $row;
}
check( count( $devices ) == 5, 'five devices registered', json_encode( array_keys( $devices ) ) );
check( ( $devices['test-sandbox']['environment'] ?? '' ) == 'sandbox' && ( $devices['test-sandbox']['units'] ?? '' ) == 'imperial', 'environment and units stored' );
check( empty( $devices['dead-test']['environment'] ) && empty( $devices['dead-test']['units'] ), 'invalid environment and units ignored' );

fwrite( STDOUT, "Push when the FIT file is in\n" );

add_activity( 1, USER, $now - 3600, $run );
reset_mock();
check( $p->notification_push_for_activities( [ ID0 + 1 ], true ) == 0, 'summary alone: no push' );
check( count( mock_requests() ) == 0 && claim( 1 ) === NULL, 'summary alone: nothing sent, nothing claimed' );

add_fit( 1, USER, $now - 3600 );
check( $p->activity_ids_for_files( [ ID0 + 1, ID0 + 999 ] ) == [ ID0 + 1 ], 'FIT callback finds the activity of its file', json_encode( $p->activity_ids_for_files( [ ID0 + 1, ID0 + 999 ] ) ) );
check( $p->notification_push_for_activities( [ ID0 + 1 ], true ) == 1, 'FIT in: one push for the user' );
$requests = mock_requests();
check( count( $requests ) == 3, 'FIT in: one request per enabled device', count( $requests ) );

$prod = requests_for( $requests, 'test-prod' )[0] ?? NULL;
$sandbox = requests_for( $requests, 'test-sandbox' )[0] ?? NULL;
check( $prod && $prod['path'] == '/production/3/device/test-prod', 'production device goes to the production host', $prod['path'] ?? '' );
check( $sandbox && $sandbox['path'] == '/sandbox/3/device/test-sandbox', 'sandbox device goes to the sandbox host', $sandbox['path'] ?? '' );
check( ( requests_for( $requests, 'dead-test' )[0]['path'] ?? '' ) == '/production/3/device/dead-test', 'invalid environment defaults to production' );

$h = $prod['headers'] ?? [];
check( ( $h['apns-push-type'] ?? '' ) == 'alert' && ( $h['apns-topic'] ?? '' ) == 'net.ro-z.connectstats', 'push type and topic headers', json_encode( $h ) );
check( ( $h['apns-collapse-id'] ?? '' ) == strval( ID0 + 1 ) && isset( $h['apns-expiration'] ) && isset( $h['apns-priority'] ), 'collapse id, expiration and priority headers' );
check( strpos( $h['authorization'] ?? '', 'bearer ' ) === 0, 'bearer token sent' );

$aps = $prod['body']['aps'] ?? [];
check( ( $aps['alert']['title'] ?? '' ) == 'Running' && ( $aps['alert']['body'] ?? '' ) == 'Morning Run: 10.00 km in 50:00, 5:00 /km', 'text: type, distance, time', json_encode( $aps['alert'] ?? NULL ) );
check( ( $aps['content-available'] ?? 0 ) == 1, 'content-available set so the app downloads it' );
check( ( $prod['body']['activity_id'] ?? 0 ) == ID0 + 1, 'payload carries the activity_id' );
check( ( $sandbox['body']['aps']['alert']['body'] ?? '' ) == 'Morning Run: 6.21 mi in 50:00, 8:03 /mi', 'imperial device gets miles' );

check( claim( 1 ) > 0, 'activity marked as notified' );
$dead = $q( "SELECT enabled FROM notifications_devices WHERE device_token = 'dead-test'" );
check( intval( $dead[0]['enabled'] ?? 1 ) == 0, '410 disables the device' );
$status = $q( sprintf( "SELECT device_token, status, apnid FROM notifications WHERE cs_user_id = %d", USER ) );
$ok = array_filter( $status, function( $r ){ return $r['device_token'] == 'test-prod' && $r['status'] == 200 && $r['apnid'] == 'ID-test-prod'; } );
check( count( $ok ) == 1, 'result and apns-id recorded', json_encode( $status ) );

fwrite( STDOUT, "No repeat\n" );

reset_mock();
check( $p->notification_push_for_activities( [ ID0 + 1 ], true ) == 0, 'second FIT callback: no push' );
check( $p->notification_push_for_activities( [ ID0 + 1 ], false ) == 0, 'fallback after the push: no push' );
check( count( mock_requests() ) == 0, 'nothing sent again' );

fwrite( STDOUT, "Fallback and filters\n" );

add_activity( 2, USER, $now - 1800, $ride );                    // no FIT: manual activity
add_activity( 3, USER, $now - 600, $run );                      // no FIT yet
add_activity( 4, USER, $now - 5 * 86400, $run, true );          // too old
add_activity( 5, USER, $now - 500, $run, true, 3 );             // multisport leg
add_activity( 6, USER, $now - 400, $transition, true );         // transition
add_activity( 7, USER_INACTIVE, $now - 100, $run, true );       // inactive user
reset_mock();
check( $p->notification_push_for_activities( [ ID0 + 2, ID0 + 3, ID0 + 4, ID0 + 5, ID0 + 6, ID0 + 7 ], true ) == 0, 'ready mode: none of these is ready and notifiable' );
check( $p->notification_push_for_activities( [ ID0 + 2, ID0 + 3, ID0 + 4, ID0 + 5, ID0 + 6, ID0 + 7 ], false ) == 1, 'fallback: one coalesced push' );
$prod = requests_for( mock_requests(), 'test-prod' );
check( count( $prod ) == 1, 'one request to the device', count( $prod ) );
$alert = $prod[0]['body']['aps']['alert'] ?? [];
check( ( $alert['title'] ?? '' ) == '2 new activities', 'coalesced title', json_encode( $alert ) );
check( ( $prod[0]['body']['activity_id'] ?? 0 ) == ID0 + 3 && ( $prod[0]['headers']['apns-collapse-id'] ?? '' ) == strval( ID0 + 3 ), 'latest activity is the one opened' );
check( claim( 2 ) > 0 && claim( 3 ) > 0, 'both claimed' );
check( claim( 4 ) === NULL && claim( 5 ) === NULL && claim( 6 ) === NULL && claim( 7 ) === NULL, 'old, leg, transition and inactive user skipped' );
check( count( requests_for( mock_requests(), 'test-inactive' ) ) == 0, 'inactive user gets nothing' );

fwrite( STDOUT, "Failure releases the claim\n" );

add_activity( 8, USER_FAIL, $now - 300, $run, true );
reset_mock();
check( $p->notification_push_for_activities( [ ID0 + 8 ], true ) == 0, '500 from APNs: not counted as sent' );
check( claim( 8 ) === NULL, 'claim released, so the fallback can retry' );
$fail = $q( "SELECT enabled FROM notifications_devices WHERE device_token = 'fail-test'" );
check( intval( $fail[0]['enabled'] ?? 0 ) == 1, '500 keeps the device enabled' );
check( count( mock_requests() ) == 1, 'one attempt made' );

fwrite( STDOUT, "Backfill\n" );

// A new user's history arrives through the backfill: it must never push
for( $n = 100; $n < 300; $n++ ){
    add_activity( $n, USER, $now - ( 3 + $n ) * 86400, $run, true );
}
reset_mock();
$sent = $p->notification_push_for_activities( range( ID0 + 100, ID0 + 299 ), true )
      + $p->notification_push_for_activities( range( ID0 + 100, ID0 + 299 ), false );
check( $sent == 0 && count( mock_requests() ) == 0, '200 backfilled activities: no push' );

// Within 48 h but before the end of the user's backfill window: history, no push
$x( sprintf( "INSERT INTO backfills (cs_user_id, userId, kind, seq, start_ts, end_ts, status) VALUES (%d, 'test', 'initial', 0, %d, %d, 'requested')",
             USER, $now - 30 * 86400, $now - 1000 ) );
add_activity( 20, USER, $now - 2000, $run, true );
add_activity( 21, USER, $now - 500, $run, true );
reset_mock();
check( $p->notification_push_for_activities( [ ID0 + 20 ], true ) == 0 && claim( 20 ) === NULL, 'started before the backfill end: no push' );
check( $p->notification_push_for_activities( [ ID0 + 21 ], true ) == 1 && claim( 21 ) > 0, 'started after the backfill end: push' );
$x( sprintf( 'DELETE FROM backfills WHERE cs_user_id = %d', USER ) );

fwrite( STDOUT, "Provider token\n" );

add_activity( 9, USER, $now - 200, $ride, true );
add_activity( 10, USER, $now - 100, $run, true );
reset_mock();
$p->notification_push_for_activities( [ ID0 + 9 ], true );
$p->notification_push_for_activities( [ ID0 + 10 ], true );
$auth = array_unique( array_map( function( $r ){ return $r['headers']['authorization'] ?? ''; }, mock_requests() ) );
check( count( mock_requests() ) == 4 && count( $auth ) == 1, 'one JWT reused across pushes', count( $auth ) . ' tokens' );
check( file_exists( "$work/apns_token_$kid.json" ), 'JWT cached on disk for the next process' );

fwrite( STDOUT, "Queued tasks\n" );

$queue = new Queue();
$before = intval( $queue->sql->query_first_row( 'SELECT MAX(task_id) AS m FROM tasks' )['m'] ?? 0 );
$use_queue = $p->use_queue;
$p->use_queue = true;
$p->api_config['queue_autostart'] = false;
$p->exec_notification_cmd( [ ID0 + 11 ] );
$p->use_queue = $use_queue;
$tasks = $queue->sql->query_as_array( sprintf( 'SELECT task_id, task_command, not_before_ts FROM tasks WHERE task_id > %d', $before ) );
$ready = array_values( array_filter( $tasks, function( $t ){ return strpos( $t['task_command'], 'activity.php ready ' . ( ID0 + 11 ) ) !== false; } ) );
$fallback = array_values( array_filter( $tasks, function( $t ){ return strpos( $t['task_command'], 'activity.php fallback ' . ( ID0 + 11 ) ) !== false; } ) );
check( count( $ready ) == 1 && empty( $ready[0]['not_before_ts'] ), 'new activity: ready task queued now', json_encode( $tasks ) );
check( count( $fallback ) == 1 && strtotime( $fallback[0]['not_before_ts'] ) >= $now + 9 * 60, 'new activity: fallback queued 10 minutes later' );
foreach( $tasks as $t ){
    $queue->sql->execute_query( sprintf( 'DELETE FROM tasks WHERE task_id = %d', $t['task_id'] ) );
}

// --- cleanup

if( ! $verbose ){
    ob_end_clean();
}

cleanup();
proc_terminate( $server );
proc_close( $server );
array_map( 'unlink', glob( "$work/*" ) );
@rmdir( $work );

printf( "%d tests, %d failures\n", $count, $failures );
exit( $failures == 0 ? 0 : 1 );
?>
