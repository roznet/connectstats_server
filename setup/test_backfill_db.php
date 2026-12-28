<?php
/**
 *  Integration tests for the Garmin backfill (api/lib/Backfill.php): the real server code
 *  against the database, with the backfill mock (docker/dev/mock/garmin/backfill.php) served
 *  by `php -S` on localhost.
 *
 *      php setup/test_backfill_db.php [-v]   # exit code 0 when all pass, -v shows the server log
 *
 *  Needs config.php on the include path, like every api script (test.py full runs it).
 *  It only touches its own rows (cs_user_id 990101-990109, file_id 99100000+, the tasks it
 *  queues), deletes them before and after, and points url_oauth2_backfill_activities at the mock
 *  in memory, so it never talks to Garmin.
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
        printf( "  FAIL %s %s\n", $name, is_string( $detail ) ? $detail : json_encode( $detail ) );
        echo $logs;
    }
    if( ! $verbose ){
        ob_start();
    }
}

const NEW_USER = 990101;      // created today, OAuth 2.0
const OLD_USER = 990102;      // created years ago
const NO_CREDS = 990103;      // created today, OAuth 1.0 only
const NO_HISTORY = 990104;    // Garmin answers 412
const FLAKY = 990105;         // Garmin answers 503
const USAGE_USER = 990106;    // started through record_usage
const SMOKE = 990107;         // the smoke account
const GRANT_USER = 990108;    // permission missing at login, granted later
const RACE_USER = 990109;     // logs in again while a request is in flight
const FILE0 = 99100000;
const PACE = 60;
$users = [ NEW_USER => 'bf-new', OLD_USER => 'bf-old', NO_CREDS => 'bf-nocreds', NO_HISTORY => 'nohistory-bf',
           FLAKY => 'flaky-bf', USAGE_USER => 'bf-usage', GRANT_USER => 'bf-grant', RACE_USER => 'nohistory-race', SMOKE => GarminProcess::SMOKE_USER_ID ];

// --- mock Garmin backfill endpoint

$work = sys_get_temp_dir() . '/cs_test_backfill_' . getmypid();
@mkdir( $work );
$log = "$work/backfill.log";

$port = 0;
for( $try = 0; $try < 20 && $port == 0; $try++ ){
    $candidate = rand( 20000, 40000 );
    $sock = @stream_socket_server( "tcp://127.0.0.1:$candidate" );
    if( $sock ){
        fclose( $sock );
        $port = $candidate;
    }
}
$server = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/../docker/dev/mock/garmin/backfill.php' ],
                     [ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', "$work/server.log", 'a' ], 2 => [ 'file', "$work/server.log", 'a' ] ],
                     $pipes, NULL, [ 'MOCK_BACKFILL_LOG' => $log ] );
for( $i = 0; $i < 50; $i++ ){
    if( $s = @fsockopen( '127.0.0.1', $port ) ){
        fclose( $s );
        break;
    }
    usleep( 100000 );
}

function mock_requests( ?string $userId = NULL ) : array {
    global $log;
    if( ! file_exists( $log ) ){
        return [];
    }
    $all = array_map( function( $l ){ return json_decode( $l, true ); }, file( $log, FILE_IGNORE_NEW_LINES ) );
    return array_values( array_filter( $all, function( $r ) use ( $userId ){ return $userId === NULL || $r['userId'] === $userId; } ) );
}

// --- server pointing at the mock, tasks queued but not run

if( ! $verbose ){
    ob_start();
}
// A worker running on the same database (the local stack's) would run these tasks in the middle of
// a check: queued as an echo of the command, which changes nothing when it does
$p = new class extends GarminProcess {
    function exec( $command, $logfile, $not_before_ts = NULL, $queue = NULL ){
        return parent::exec( "echo $command", $logfile, $not_before_ts, $queue );
    }
};
$p->verbose = false;
$p->use_queue = true;
$p->api_config = array_merge( $p->api_config, [
    'url_oauth2_backfill_activities' => "http://127.0.0.1:$port/wellness-api/rest/backfill/activities",
    'backfill_initial_days' => 90,
    'backfill_window_days' => 30,
    'backfill_pace_seconds' => PACE,
    'backfill_new_user_days' => 7,
    'queue_autostart' => false,
] );
$p->ensure_schema();
$backfill = $p->backfill();
$queue = new Queue();

$sql = $p->sql;
$q = function( $s ) use ( $sql ){ return $sql->query_as_array( $s ); };
$x = function( $s ) use ( $sql ){
    if( ! $sql->execute_query( $s ) ){
        printf( "  SQL ERROR %s: %s\n", $s, $sql->lasterror );
    }
};
$first_task = intval( $queue->sql->query_first_row( 'SELECT MAX(task_id) AS m FROM tasks' )['m'] ?? 0 );

function cleanup(){
    global $x, $users, $queue, $first_task;
    $ids = implode( ',', array_keys( $users ) );
    $names = implode( ',', array_map( function( $u ){ return "'$u'"; }, array_diff( $users, [ GarminProcess::SMOKE_USER_ID ] ) ) );
    $x( "DELETE FROM backfills WHERE cs_user_id IN ($ids)" );
    $x( "DELETE FROM users WHERE cs_user_id IN ($ids)" );
    $x( "DELETE FROM users_usage WHERE cs_user_id IN ($ids)" );
    $x( "DELETE FROM `usage` WHERE cs_user_id IN ($ids)" );
    $x( "DELETE FROM garmin_oauth2 WHERE userId IN ($names)" );
    $x( sprintf( 'DELETE FROM fitfiles WHERE file_id >= %d AND file_id < %d', FILE0, FILE0 + 100 ) );
    $queue->sql->execute_query( sprintf( "DELETE FROM tasks WHERE task_id > %d AND task_command LIKE '%%runbackfill.php%%'", $first_task ) );
}
cleanup();

$now = time();
foreach( $users as $id => $userId ){
    $created = $id == OLD_USER ? '2020-01-01' : date( 'Y-m-d H:i:s', $now - 3600 );
    $x( sprintf( "INSERT INTO users (cs_user_id, userId, created_ts) VALUES (%d, '%s', '%s')", $id, $userId, $created ) );
    if( $id != NO_CREDS ){
        $token = 'at.' . rtrim( strtr( base64_encode( $userId ), '+/', '-_' ), '=' ) . '.test';
        $x( sprintf( "INSERT INTO garmin_oauth2 (userId, access_token, refresh_token, access_expires_ts, refresh_expires_ts, source) VALUES ('%s', '%s', 'rt.none', %d, %d, 'login')",
                     $userId, $token, $now + 86400, $now + 80 * 86400 ) );
    }
}

function rows( int $cs_user_id ) : array {
    global $q;
    return $q( sprintf( 'SELECT * FROM backfills WHERE cs_user_id = %d ORDER BY seq', $cs_user_id ) );
}
function tasks_for( array $rows ) : array {
    global $queue, $first_task;
    $rv = [];
    foreach( $rows as $r ){
        $rv[ intval( $r['backfill_id'] ) ] = $queue->sql->query_as_array( sprintf( "SELECT task_id, not_before_ts FROM tasks WHERE task_id > %d AND task_command LIKE '%%runbackfill.php %d'",
                                                                                   $first_task, $r['backfill_id'] ) );
    }
    return $rv;
}

fwrite( STDOUT, "Windows\n" );

$w = Backfill::windows( $now - 90 * 86400, $now, 30 * 86400 );
check( count( $w ) == 3 && $w[0][1] == $now && $w[2][0] == $now - 90 * 86400, '90 days: three windows, newest first', $w );
check( $w[0][0] == $w[1][1] && $w[1][0] == $w[2][1], 'windows are contiguous' );
$w = Backfill::windows( $now - 95 * 86400, $now, 30 * 86400 );
check( count( $w ) == 4 && $w[3][1] - $w[3][0] == 5 * 86400, 'remainder in a short last window', $w );

fwrite( STDOUT, "Initial backfill of a new user\n" );

check( $backfill->maybe_start_initial( NEW_USER ) == 3, 'new user: three windows queued' );
$rows = rows( NEW_USER );
check( count( $rows ) == 3 && count( array_filter( $rows, function( $r ){ return $r['status'] == 'queued' && $r['kind'] == 'initial'; } ) ) == 3, 'stored as queued', $rows );
check( intval( $rows[0]['end_ts'] ) >= $now && intval( $rows[2]['start_ts'] ) <= $now - 90 * 86400 + 5, 'covers the last 90 days' );
$tasks = tasks_for( $rows );
$first = $tasks[ intval( $rows[0]['backfill_id'] ) ][0] ?? NULL;
$second = $tasks[ intval( $rows[1]['backfill_id'] ) ][0] ?? NULL;
$third = $tasks[ intval( $rows[2]['backfill_id'] ) ][0] ?? NULL;
check( $first && empty( $first['not_before_ts'] ), 'newest window requested now', $tasks );
check( $second && $third && strtotime( $second['not_before_ts'] ) >= $now + PACE && strtotime( $third['not_before_ts'] ) >= $now + 2 * PACE,
       'the others paced', $tasks );

check( $backfill->maybe_start_initial( NEW_USER ) == 0 && count( rows( NEW_USER ) ) == 3, 'second start: nothing more' );
check( $backfill->start( NEW_USER, 'bf-new', Backfill::KIND_INITIAL, $now - 90 * 86400, $now ) == 0, 'concurrent start: same windows not queued again' );

fwrite( STDOUT, "Not started\n" );

check( $backfill->maybe_start_initial( OLD_USER ) == 0 && count( rows( OLD_USER ) ) == 0, 'existing user: not started' );
check( $backfill->maybe_start_initial( NO_CREDS ) == 0 && count( rows( NO_CREDS ) ) == 0, 'no OAuth 2.0 credentials: not started' );
check( $backfill->maybe_start_initial( SMOKE ) == 0 && count( rows( SMOKE ) ) == 0, 'smoke account: not started' );
check( $backfill->maybe_start_initial( 0 ) == 0, 'no user: not started' );
$p->api_config['backfill_initial_days'] = 0;
check( $p->backfill()->maybe_start_initial( USAGE_USER ) == 0, 'backfill_initial_days 0: off' );
$p->api_config['backfill_initial_days'] = 90;

fwrite( STDOUT, "Requests\n" );

$statuses = array_map( function( $r ) use ( $backfill ){ return $backfill->run( $r['backfill_id'] ); }, rows( NEW_USER ) );
check( $statuses == [ 'requested', 'requested', 'requested' ], '202: requested', $statuses );
$requests = mock_requests( 'bf-new' );
check( count( $requests ) == 3 && $requests[0]['start'] == intval( $rows[0]['start_ts'] ) && $requests[0]['end'] == intval( $rows[0]['end_ts'] ),
       'one Bearer request per window, with its range', $requests );
$rows = rows( NEW_USER );
check( intval( $rows[0]['http_status'] ) == 202 && intval( $rows[0]['attempts'] ) == 1 && ! empty( $rows[0]['requested_ts'] ), 'http status, attempts and time recorded', $rows[0] );
check( $backfill->run( $rows[0]['backfill_id'] ) == 'requested' && count( mock_requests( 'bf-new' ) ) == 3, 'task run again: not sent again' );
check( $backfill->run( 999999999 ) === NULL, 'unknown backfill_id: nothing' );

// The same range again (as a second kind, which the unique key allows): Garmin says 409
$x( sprintf( "INSERT INTO backfills (cs_user_id, userId, kind, seq, start_ts, end_ts) VALUES (%d, 'bf-new', 'test', 0, %d, %d)",
             NEW_USER, $rows[0]['start_ts'], $rows[0]['end_ts'] ) );
$dup = $q( sprintf( "SELECT backfill_id FROM backfills WHERE cs_user_id = %d AND kind = 'test'", NEW_USER ) )[0]['backfill_id'];
check( $backfill->run( $dup ) == 'duplicate', '409: duplicate, done' );

fwrite( STDOUT, "No historical data permission\n" );

check( $backfill->maybe_start_initial( NO_HISTORY ) == 3, 'started' );
$nh = rows( NO_HISTORY );
check( $backfill->run( $nh[0]['backfill_id'] ) == 'no_permission', '412: no_permission' );
$nh = rows( NO_HISTORY );
check( count( array_filter( $nh, function( $r ){ return $r['status'] == 'no_permission'; } ) ) == 3, 'the other windows stopped too', $nh );
check( $backfill->run( $nh[1]['backfill_id'] ) == 'no_permission' && count( mock_requests( 'nohistory-bf' ) ) == 1, 'their tasks send nothing' );

check( $backfill->needs_permission( NO_HISTORY ), 'the app is told' );
check( ! $backfill->has_backfill( NO_HISTORY, Backfill::KIND_INITIAL ), 'refused: not counted as done' );
check( $backfill->maybe_start_initial( NO_HISTORY ) == 0 && count( mock_requests( 'nohistory-bf' ) ) == 1, 'permission still unknown: not tried again' );

fwrite( STDOUT, "Permission known at login\n" );

$without = [ 'ACTIVITY_EXPORT' ];
$with = [ 'ACTIVITY_EXPORT', 'HISTORICAL_DATA_EXPORT' ];
$p->oauth2->store_permissions( 'bf-grant', $without );
check( $backfill->maybe_start_initial( GRANT_USER ) == 0, 'not granted: not started' );
$owed = rows( GRANT_USER );
check( count( $owed ) == 1 && $owed[0]['status'] == 'no_permission' && intval( $owed[0]['attempts'] ) == 0 && intval( $owed[0]['end_ts'] ) - intval( $owed[0]['start_ts'] ) == 90 * 86400,
       'the 90 days owed are kept in one row', $owed );
check( count( mock_requests( 'bf-grant' ) ) == 0 && tasks_for( $owed )[ intval( $owed[0]['backfill_id'] ) ] == [], 'nothing queued or sent' );
check( $p->backfill_for_app( GRANT_USER ) == [ 'backfill' => 'needs_permission' ], 'the app is told' );
check( $p->backfill_for_app( NEW_USER ) == [] && $p->backfill_for_app( OLD_USER ) == [] && $p->backfill_for_app( 0 ) == [], 'nothing for the other users' );
check( $backfill->maybe_start_initial( GRANT_USER ) == 0 && count( rows( GRANT_USER ) ) == 1, 'next day: same' );

// granted at a login months later, when the user isn't new any more
$x( sprintf( "UPDATE users SET created_ts = '2020-01-01' WHERE cs_user_id = %d", GRANT_USER ) );
$x( sprintf( 'UPDATE backfills SET start_ts = start_ts - %1$d, end_ts = end_ts - %1$d WHERE cs_user_id = %2$d', 200 * 86400, GRANT_USER ) );
$owed = rows( GRANT_USER )[0];
$p->oauth2->store_permissions( 'bf-grant', $with );
check( $backfill->maybe_start_initial( GRANT_USER ) == 3, 'granted later: started' );
$gr = rows( GRANT_USER );
check( count( $gr ) == 3 && array_unique( array_column( $gr, 'status' ) ) == [ 'queued' ] && $gr[0]['end_ts'] == $owed['end_ts'] && $gr[2]['start_ts'] == $owed['start_ts'],
       'same dates as first owed', $gr );
check( ! $backfill->needs_permission( GRANT_USER ), 'the app is no longer told' );
check( $backfill->run( $gr[0]['backfill_id'] ) == 'requested' && $backfill->maybe_start_initial( GRANT_USER ) == 0, 'requested, once' );

// stored as granted, but turned off in Garmin Connect since: 412
$x( sprintf( 'DELETE FROM backfills WHERE cs_user_id = %d', NO_HISTORY ) );
$p->oauth2->store_permissions( 'nohistory-bf', $with );
$sent = count( mock_requests( 'nohistory-bf' ) );
check( $backfill->maybe_start_initial( NO_HISTORY ) == 3 && $backfill->run( rows( NO_HISTORY )[0]['backfill_id'] ) == 'no_permission', 'turned off since: 412' );
check( $p->oauth2->has_permission( 'nohistory-bf', 'HISTORICAL_DATA_EXPORT' ) === false && $p->oauth2->has_permission( 'nohistory-bf', 'ACTIVITY_EXPORT' ) === true,
       'stored permissions corrected' );
check( $backfill->maybe_start_initial( NO_HISTORY ) == 0 && count( mock_requests( 'nohistory-bf' ) ) == $sent + 1, 'not asked again every day' );
$p->oauth2->store_permissions( 'nohistory-bf', $with );
check( $backfill->maybe_start_initial( NO_HISTORY ) == 3 && count( rows( NO_HISTORY ) ) == 3, 'granted again: refused windows replaced' );

fwrite( STDOUT, "Permissions not read at login\n" );

$login = [ 'access_token' => 'at.' . base64_encode( 'bf-grant' ) . '.login', 'refresh_token' => 'rt.none' ];
$x( sprintf( 'DELETE FROM backfills WHERE cs_user_id = %d', GRANT_USER ) );
$x( sprintf( 'UPDATE users SET created_ts = NOW() WHERE cs_user_id = %d', GRANT_USER ) );
$p->oauth2->store_permissions( 'bf-grant', $without );
$backfill->maybe_start_initial( GRANT_USER );
$p->oauth2->store( 'bf-grant', $login, 'refresh' );
check( $p->oauth2->has_permission( 'bf-grant', 'HISTORICAL_DATA_EXPORT' ) === false, 'refresh: stored permissions kept' );
$p->oauth2->store( 'bf-grant', $login, 'login', NULL );
check( $p->oauth2->has_permission( 'bf-grant', 'HISTORICAL_DATA_EXPORT' ) === NULL, 'login: unknown, not the old list' );
check( $backfill->maybe_start_initial( GRANT_USER ) == 0, 'refused before, first use of the day: not tried' );
check( $backfill->maybe_start_initial( GRANT_USER, true ) == 3, 'refused before, at that login: tried' );

fwrite( STDOUT, "Login while a request is in flight\n" );

// the user logs in again, allowing historical data, after the request left with the old token
$real_oauth2 = $p->oauth2;
$p->oauth2 = new class( $p->sql, $p->api_config ) extends GarminOAuth2 {
    public $login = NULL;
    function bearer_request( $method, $url, $userId, $body = null, $timeout = self::TIMEOUT_S ){
        $rv = parent::bearer_request( $method, $url, $userId, $body, $timeout );
        if( $this->login ){
            $this->store( $userId, $this->login, 'login', [ 'ACTIVITY_EXPORT', 'HISTORICAL_DATA_EXPORT' ] );
            $this->login = NULL;
        }
        return $rv;
    }
};
$p->oauth2->store_permissions( 'nohistory-race', $with );
check( $backfill->maybe_start_initial( RACE_USER ) == 3, 'started' );
$race = rows( RACE_USER );
$p->oauth2->login = [ 'access_token' => 'at.' . base64_encode( 'nohistory-race' ) . '.newlogin', 'refresh_token' => 'rt.none' ];
check( $backfill->run( $race[0]['backfill_id'] ) == 'queued', '412 for the old grant: asked again' );
check( $p->oauth2->has_permission( 'nohistory-race', 'HISTORICAL_DATA_EXPORT' ) === true, 'the new grant is kept' );
check( array_unique( array_column( rows( RACE_USER ), 'status' ) ) == [ 'queued' ], 'the windows too' );
check( count( tasks_for( $race )[ intval( $race[0]['backfill_id'] ) ] ) == 2, 'a new task for the window' );
check( $backfill->run( $race[0]['backfill_id'] ) == 'no_permission' && $p->oauth2->has_permission( 'nohistory-race', 'HISTORICAL_DATA_EXPORT' ) === false,
       '412 again without a new login: refused' );
$stale = [ 'access_token' => 'at.old' ] + $p->oauth2->credentials( 'nohistory-race' );
$stale['permissions'] = json_encode( $with );
$p->oauth2->store_permissions( 'nohistory-race', $with );
$p->oauth2->remove_permission( $stale, 'HISTORICAL_DATA_EXPORT' );
check( $p->oauth2->has_permission( 'nohistory-race', 'HISTORICAL_DATA_EXPORT' ) === true, 'tokens replaced since: nothing removed' );
$p->oauth2 = $real_oauth2;

fwrite( STDOUT, "Queue database down\n" );

$bad_config = array_merge( $p->api_config, [ 'db_password' => 'wrong' ] );
$thrown = false;
try {
    new Queue( $bad_config, true );
} catch( RuntimeException $e ){
    $thrown = true;
}
check( $thrown, 'connection failure throws when asked to' );
$down = new class extends GarminProcess {
    function open_queue(){
        throw new RuntimeException( 'queue down (test)' );
    }
};
$down->use_queue = true;
$down->api_config = $p->api_config;
$owed = rows( NO_HISTORY );
$x( sprintf( "UPDATE backfills SET status = 'no_permission' WHERE cs_user_id = %d", NO_HISTORY ) );
$error_log = ini_set( 'error_log', "$work/php_errors.log" );
check( $down->maybe_start_initial_backfill( NO_HISTORY, true ) === 0, 'the login goes on' );
ini_set( 'error_log', (string)$error_log );
check( array_column( rows( NO_HISTORY ), 'backfill_id' ) == array_column( $owed, 'backfill_id' ) && $backfill->needs_permission( NO_HISTORY ), 'the dates owed are kept' );
check( $backfill->maybe_start_initial( NO_HISTORY ) == 3, 'started the next time' );

fwrite( STDOUT, "By hand\n" );

$run_script = function( ...$args ){
    $cmd = implode( ' ', array_map( 'escapeshellarg', array_merge( [ PHP_BINARY, 'backfill.php' ], $args ) ) );
    exec( sprintf( 'cd %s && %s 2>&1', escapeshellarg( __DIR__ . '/../api/connectstats' ), $cmd ), $out, $code );
    return $code == 0 ? implode( "\n", $out ) : "exit $code: " . implode( "\n", $out );
};
foreach( [ [ [], 300 ], [ [ '--days=10' ], 10 ] ] as list( $extra, $days ) ){
    $x( sprintf( 'DELETE FROM backfills WHERE cs_user_id = %d', GRANT_USER ) );
    $x( sprintf( "INSERT INTO backfills (cs_user_id, userId, kind, seq, start_ts, end_ts, status) VALUES (%d, 'bf-grant', 'initial', 0, %d, %d, 'no_permission')",
                 GRANT_USER, $now - 300 * 86400, $now - 210 * 86400 ) );
    $out = $run_script( (string)GRANT_USER, '--execute', ...$extra );
    $starts = array_map( 'intval', array_column( rows( GRANT_USER ), 'start_ts' ) );
    check( $starts && abs( min( $starts ) - ( $now - $days * 86400 ) ) < 120, $extra ? 'explicit --days: those' : 'refused dates asked again', $out );
}

fwrite( STDOUT, "Retry\n" );

check( $backfill->maybe_start_initial( FLAKY ) == 3, 'started' );
$fl = rows( FLAKY )[0];
$before = intval( $queue->sql->query_first_row( 'SELECT MAX(task_id) AS m FROM tasks' )['m'] ?? 0 );
check( $backfill->run( $fl['backfill_id'] ) == 'queued', '503: stays queued' );
$retry = $queue->sql->query_as_array( sprintf( "SELECT not_before_ts FROM tasks WHERE task_id > %d AND task_command LIKE '%%runbackfill.php %d'", $before, $fl['backfill_id'] ) );
check( count( $retry ) == 1 && strtotime( $retry[0]['not_before_ts'] ) >= $now + PACE, 'retry queued later', $retry );
for( $i = 1; $i < Backfill::MAX_ATTEMPTS; $i++ ){
    $last = $backfill->run( $fl['backfill_id'] );
}
$fl = rows( FLAKY )[0];
check( $last == 'failed' && intval( $fl['attempts'] ) == Backfill::MAX_ATTEMPTS, 'failed after the last attempt', $fl );
check( count( mock_requests( 'flaky-bf' ) ) == Backfill::MAX_ATTEMPTS, 'one request per attempt' );

fwrite( STDOUT, "Trigger from app use\n" );

check( ! $p->user_is_active( USAGE_USER ) && $p->record_daily_use( USAGE_USER ) && $p->user_is_active( USAGE_USER ), 'recorded use: active' );
check( ! $p->record_daily_use( USAGE_USER ), 'once a day' );
$x( sprintf( "UPDATE users_usage SET last_ts = '2020-01-01' WHERE cs_user_id = %d", USAGE_USER ) );
check( $p->record_daily_use( USAGE_USER ) && $p->user_is_active( USAGE_USER ), 'back after years: active again' );
$x( sprintf( 'DELETE FROM users_usage WHERE cs_user_id = %d', USAGE_USER ) );

$paging = new stdClass();
$paging->cs_user_id = USAGE_USER;
$p->record_usage( $paging, 401 );
check( count( rows( USAGE_USER ) ) == 0, 'failed request: not started' );
$x( sprintf( 'DELETE FROM users_usage WHERE cs_user_id = %d', USAGE_USER ) );
ob_start();
$p->record_usage( $paging );
$output = ob_get_clean();
check( count( rows( USAGE_USER ) ) == 3, 'first use of the app: started' );
check( $output === '', 'nothing printed into the JSON answer', $output );
$p->record_usage( $paging );
check( count( rows( USAGE_USER ) ) == 3, 'later use: nothing more' );

fwrite( STDOUT, "FIT extract for history\n" );

$x( sprintf( 'INSERT INTO users_usage (cs_user_id, days, last_ts) VALUES (%d, 1, NOW()) ON DUPLICATE KEY UPDATE last_ts = NOW()', NEW_USER ) );
$x( sprintf( "INSERT INTO fitfiles (file_id, cs_user_id, fileType, startTimeInSeconds) VALUES (%d, %d, 'FIT', %d), (%d, %d, 'FIT', %d), (%d, %d, 'TCX', %d), (%d, %d, 'FIT', %d)",
             FILE0, NEW_USER, $now - 60 * 86400,
             FILE0 + 1, NEW_USER, $now - 3600,
             FILE0 + 2, NEW_USER, $now - 3600,
             FILE0 + 3, OLD_USER, $now - 3600 ) );
check( $p->should_fit_extract( FILE0 ), '60 day old FIT of an active user: extracted' );
check( $p->should_fit_extract( FILE0 + 1 ), 'recent FIT: extracted' );
check( ! $p->should_fit_extract( FILE0 + 2 ), 'TCX: not extracted' );
check( ! $p->should_fit_extract( FILE0 + 3 ), 'inactive user: not extracted' );

fwrite( STDOUT, "FIT download of old history\n" );

// a callback URL that isn't Garmin's is refused just after the age check: an error means it passed
// (the token row is stubbed: one inserted here would change the token_id test.py full expects)
$dl = new class extends GarminProcess {
    function user_info_for_notification( $row ){
        return [ 'cs_user_id' => $row['cs_user_id'], 'userId' => $row['userId'] ];
    }
};
$dl->api_config = $p->api_config;
$x( sprintf( 'DELETE FROM backfills WHERE cs_user_id = %d', GRANT_USER ) );
$x( sprintf( "INSERT INTO backfills (cs_user_id, userId, kind, seq, start_ts, end_ts, status) VALUES (%d, 'bf-grant', 'initial', 0, %d, %d, 'requested')",
             GRANT_USER, $now - 600 * 86400, $now - 570 * 86400 ) );
$x( sprintf( "INSERT INTO fitfiles (file_id, cs_user_id, userId, fileType, startTimeInSeconds, callbackURL) VALUES (%d, %d, 'bf-grant', 'FIT', %d, 'http://notgarmin.invalid/1'), (%d, %d, 'bf-grant', 'FIT', %d, 'http://notgarmin.invalid/2')",
             FILE0 + 4, GRANT_USER, $now - 580 * 86400, FILE0 + 5, GRANT_USER, $now - 500 * 86400 ) );
$dl->api_config['ignore_activities_months_threshold'] = 12;
$passes_age = function( $file_id ) use ( $dl ){
    $dl->file_callback_one( 'fitfiles', $file_id );
    return $dl->status->hasError();
};
check( $passes_age( FILE0 + 4 ), 'older than the threshold, in the initial backfill: downloaded' );
check( ! $passes_age( FILE0 + 5 ), 'older than the threshold, outside it: skipped' );
$x( sprintf( "UPDATE backfills SET status = 'no_permission' WHERE cs_user_id = %d", GRANT_USER ) );
check( ! $passes_age( FILE0 + 4 ), 'in a refused backfill: skipped' );

fwrite( STDOUT, "Notifications\n" );

$ends = $backfill->backfill_end_for_users( [ NEW_USER, OLD_USER, NEW_USER ] );
check( count( $ends ) == 1 && $ends[ NEW_USER ] == intval( rows( NEW_USER )[0]['end_ts'] ), 'backfill end per user', $ends );

fwrite( STDOUT, "Old-format table\n" );

// the pre-2020 backfills table (production had one, empty), under test names
$legacy_columns = 'backfill_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY, ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP, token_id BIGINT(20) UNSIGNED, '
                . 'summaryStartTimeInSeconds BIGINT(20) UNSIGNED, summaryEndTimeInSeconds BIGINT(20) UNSIGNED, backfillEndTime BIGINT(20) UNSIGNED';
$has_key = function( $table ) use ( $p ){
    $rows = $p->sql->query_as_array( "SHOW INDEX FROM `$table` WHERE Key_name = 'user_kind_seq'" ) ?: [];
    return count( $rows ) == 3;
};
foreach( [ 'backfills_t1', 'backfills_t2', 'backfills_t2_legacy' ] as $t ){
    $x( "DROP TABLE IF EXISTS `$t`" );
}
$x( "CREATE TABLE backfills_t1 ($legacy_columns)" );
Backfill::create_table( $p->sql, 'backfills_t1' );
check( $has_key( 'backfills_t1' ), 'empty old-format table: replaced, with its unique key' );

$x( "CREATE TABLE backfills_t2 ($legacy_columns)" );
$x( 'INSERT INTO backfills_t2 (token_id) VALUES (1)' );
Backfill::create_table( $p->sql, 'backfills_t2' );
$kept = $p->sql->query_first_row( 'SELECT COUNT(*) AS n FROM backfills_t2_legacy' );
check( $has_key( 'backfills_t2' ) && intval( $kept['n'] ?? 0 ) == 1, 'old-format table with rows: renamed _legacy, new one created', $kept );

$x( "INSERT INTO backfills_t1 (cs_user_id, kind, seq, start_ts, end_ts) VALUES (1, 'initial', 0, 1, 2)" );
Backfill::create_table( $p->sql, 'backfills_t1' );
$n = $p->sql->query_first_row( 'SELECT COUNT(*) AS n FROM backfills_t1' );
check( intval( $n['n'] ?? 0 ) == 1, 'current-format table: left alone', $n );

foreach( [ 'backfills_t1', 'backfills_t2', 'backfills_t2_legacy' ] as $t ){
    $x( "DROP TABLE IF EXISTS `$t`" );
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
