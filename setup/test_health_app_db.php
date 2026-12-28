<?php
/**
 *  Integration tests for health data as the app gets it (api/lib/HealthApp.php): the cursor, a day's
 *  state and detail, the switch and the backfill it starts. The real server code against the database.
 *
 *      php setup/test_health_app_db.php [-v]   # exit code 0 when all pass, -v shows the server log
 *
 *  Needs config.php on the include path, like every api script (test.py full runs it; the endpoints over
 *  HTTP are in connectstats_test/test_health_app.py). It only touches its own rows (cs_user_id
 *  990211-990213 and the tasks it queues, which are echoes), and deletes them before and after.
 *  Everything is invented (setup/health_cases/, setup/sample-health-pushes.json).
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

const A = 990211;
const B = 990212;
const CASES = 990213;
const USERS = [ A => 'ha-a', B => 'ha-b', CASES => 'ha-cases' ];
const OVERLAP = HealthApp::OVERLAP_S;

if( ! $verbose ){
    ob_start();
}
$p = new class extends GarminProcess {
    public $queue_down = false;
    function exec( $command, $logfile, $not_before_ts = NULL, $queue = NULL ){
        return parent::exec( "echo $command", $logfile, $not_before_ts, $queue );
    }
    function open_queue(){
        if( $this->queue_down ){
            throw new RuntimeException( 'queue down (test)' );
        }
        return parent::open_queue();
    }
};
$p->verbose = false;
$p->api_config = array_merge( $p->api_config, [ 'queue_autostart' => false, 'health_allowed_users' => [ A, (string)CASES ], 'health_permission' => 'HEALTH_EXPORT' ] );
$p->ensure_schema();
$sql = $p->sql;
$health = $p->health();
$app = $p->health_app();
$queue = new Queue();
$first_task = intval( $queue->sql->query_first_row( 'SELECT MAX(task_id) AS m FROM tasks' )['m'] ?? 0 );
$q = function( $s ) use ( $sql ){ return $sql->query_as_array( $s ); };
$x = function( $s ) use ( $sql ){
    if( ! $sql->execute_query( $s ) ){
        printf( "  SQL ERROR %s: %s\n", $s, $sql->lasterror );
    }
};
function cleanup(){
    global $x, $queue, $first_task;
    $ids = implode( ',', array_keys( USERS ) );
    foreach( [ 'health_summaries', 'health_daily', 'health_settings', 'backfills', 'mcp_connections', 'mcp_pairings', 'users' ] as $table ){
        $x( "DELETE FROM `$table` WHERE cs_user_id IN ($ids)" );
    }
    $x( sprintf( "DELETE FROM garmin_oauth2 WHERE userId IN ('%s')", implode( "','", USERS ) ) );
    $queue->sql->execute_query( sprintf( "DELETE FROM tasks WHERE task_id > %d AND task_command LIKE 'echo %%runbackfill.php%%'", $first_task ) );
}
cleanup();
foreach( USERS as $id => $userId ){
    $x( sprintf( "INSERT INTO users (cs_user_id, userId) VALUES (%d, '%s')", $id, $userId ) );
}
/** A row of health_daily, changed at $ts */
function row( int $user, string $date, int $ts, array $values = [] ) : void {
    global $x;
    $set = implode( ', ', array_map( function( $k ) use ( $values ){ return sprintf( '%s = %s', $k, $values[$k] === NULL ? 'NULL' : "'$values[$k]'" ); }, array_keys( $values ) ) );
    $x( sprintf( "INSERT INTO health_daily SET cs_user_id = %d, calendar_date = '%s', ts = FROM_UNIXTIME(%d)%s ON DUPLICATE KEY UPDATE ts = VALUES(ts)%s",
                 $user, $date, $ts, $set ? ", $set" : '', $set ? ", $set" : '' ) );
}
function dates( $answer ) : array { return array_column( $answer['days'], 'date' ); }

// --- the shared cases: night and day_complete

fwrite( STDOUT, "Shared cases\n" );
$health->enable( CASES );
$files = glob( __DIR__ . '/health_cases/*.json' );
check( count( $files ) == 6, 'the shared cases are there', $files );
$columns = [ 'sleep_utc_offset_s' => 'sleep_offset_s', 'hrv_ms' => 'hrv_avg', 'resting_hr_bpm' => 'resting_hr' ];
foreach( $files as $file ){
    $case = json_decode( file_get_contents( $file ), true );
    $x( 'DELETE FROM health_daily WHERE cs_user_id = ' . CASES );
    $x( 'DELETE FROM health_summaries WHERE cs_user_id = ' . CASES );
    $sent = [];
    foreach( $case['days'] as $r ){
        $date = $r['date'];
        $sent[$date] = $r;
        unset( $r['date'] );
        row( CASES, $date, 1000, array_combine( array_map( function( $k ) use ( $columns ){ return $columns[$k] ?? $k; }, array_keys( $r ) ), $r ) );
    }
    foreach( $case['dailies'] as $r ){
        $x( sprintf( "INSERT INTO health_summaries (cs_user_id, type, start_ts, calendar_date, duration_s, received_ts) VALUES (%d, 'dailies', %d, '%s', %d, 0)",
                     CASES, $r['start_ts'], $r['date'], $r['duration_s'] ) );
    }
    $got = $app->days( CASES, '', 200, $case['now'] );
    $recent = array_column( $got['recent'], NULL, 'date' );
    $full = array_column( $got['days'], NULL, 'date' );
    $wrong = [];
    foreach( $case['expected'] as $e ){
        if( ! isset( $e['night'] ) ){
            continue;
        }
        $day = $app->day( CASES, $e['date'] )['day'];
        foreach( [ $recent[$e['date']] ?? NULL, isset( $sent[$e['date']] ) ? $full[$e['date']] : $e, $day ] as $answer ){
            if( ! $answer || $answer['night'] !== $e['night'] || $answer['day_complete'] !== $e['day_complete'] ){
                $wrong[] = [ $e, $answer ];
            }
        }
    }
    foreach( $sent as $date => $values ){
        foreach( $values as $k => $v ){
            if( $full[$date][$k] !== $v ){
                $wrong[] = [ $date, $k, $v, $full[$date][$k] ];
            }
        }
    }
    check( ! $wrong && count( $full ) == count( $case['days'] ), basename( $file ) . ': in the list, in the recent days and alone', $wrong );
}

// --- the switch's state

fwrite( STDOUT, "State\n" );
check( $app->state( A ) === 'off' && $app->state( B ) === NULL && $app->state( 999999999 ) === NULL, 'offered to the list only' );
check( $app->turn_on( B, $error ) === false && $error === 'not_allowed' && ! $health->settings( B ), 'a user who isn\'t offered it can\'t turn it on', $error );
$allowed = $p->api_config['health_allowed_users'];
foreach( [ NULL, '990211', [] ] as $value ){
    $p->api_config['health_allowed_users'] = $value;
    check( $app->state( A ) === NULL, 'nobody when the list is ' . json_encode( $value ) );
}
$p->api_config['health_allowed_users'] = 'all';
check( $app->state( A ) === 'off' && $app->state( B ) === 'off' && $app->state( 999999999 ) === NULL && ! $app->is_offered( 0 ), 'every user with all' );
$p->api_config['health_allowed_users'] = $allowed;
check( $app->days( A, '' ) === NULL && $app->day( A, '2026-12-18' ) === NULL, 'off: an answer of its own, not an empty list' );

function backfills( int $user ) : array {
    global $q;
    return $q( sprintf( "SELECT kind, status, start_ts, end_ts FROM backfills WHERE cs_user_id = %d AND kind LIKE 'h\\_%%' ORDER BY backfill_id", $user ) );
}
// Garmin's user/permissions, on localhost: says what $says holds, a list or an HTTP error
$says = tempnam( sys_get_temp_dir(), 'ha' );
$router = $says . '.php';
file_put_contents( $router, '<?php $s = json_decode( file_get_contents( ' . var_export( $says, true ) . ' ), true );'
                            . ' file_put_contents( ' . var_export( "$says.log", true ) . ', "x", FILE_APPEND );'
                            . ' if( is_int( $s ) ){ http_response_code( $s ); }else{ print( json_encode( [ "permissions" => $s ] ) ); }' );
$probe = stream_socket_server( 'tcp://127.0.0.1:0' );
$port = intval( substr( strrchr( stream_socket_get_name( $probe, false ), ':' ), 1 ) );
fclose( $probe );
$server = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$port", $router ],
                     [ [ 'file', '/dev/null', 'r' ], [ 'file', '/dev/null', 'a' ], [ 'file', '/dev/null', 'a' ] ], $pipes );
register_shutdown_function( function() use ( $server, $says, $router ){
    proc_terminate( $server );
    array_map( 'unlink', array_filter( [ $says, $router, "$says.log" ], 'file_exists' ) );
} );
for( $i = 0; $i < 50 && ! ( $s = @fsockopen( '127.0.0.1', $port ) ); $i++ ){
    usleep( 100000 );
}
if( $s ){
    fclose( $s );
}
$p->api_config['url_oauth2_user_permissions'] = "http://127.0.0.1:$port/permissions";
$p->oauth2 = new GarminOAuth2( $sql, $p->api_config );
function garmin_says( $answer ) : void {
    global $says;
    file_put_contents( $says, json_encode( $answer ) );
    file_put_contents( "$says.log", '' );
}
function times_asked() : int {
    global $says;
    clearstatcache();
    return filesize( "$says.log" );
}
garmin_says( 503 );

function garmin( int $user, ?array $permissions ) : void {
    global $x, $sql;
    $x( sprintf( "REPLACE INTO garmin_oauth2 (userId, access_token, refresh_token, access_expires_ts, refresh_expires_ts, source, permissions) VALUES ('%s', 'at.x', 'rt.x', %d, %d, 'login', %s)",
                 USERS[$user], time() + 86400, time() + 80 * 86400, $permissions === NULL ? 'NULL' : "'" . $sql->escape( json_encode( $permissions ) ) . "'" ) );
}
check( $app->turn_on( A, $error ) === 'needs_permission', 'on, no Garmin login: needs_permission' );
$s = $health->settings( A );
check( $s['enabled'] == 1 && $s['source'] === 'app' && ! empty( $s['enabled_ts'] ), 'the consent is recorded', $s );
garmin( A, [ 'ACTIVITY_EXPORT', 'HISTORICAL_DATA_EXPORT' ] );
check( $app->state( A ) === 'needs_permission' && $p->maybe_start_health_backfill( A ) === 0 && backfills( A ) == [], 'login without health: needs_permission, nothing asked', backfills( A ) );
garmin( A, [ 'ACTIVITY_EXPORT', 'HEALTH_EXPORT' ] );
check( $app->state( A ) === 'on' && $p->maybe_start_health_backfill( A ) === 0 && backfills( A ) == [], 'health without historical data: on, no history asked' );
$history_missing = [ 'health' => 'on', 'health_history' => 'needs_permission' ];
check( $p->health_for_app( A ) === $history_missing, 'and the app is told that the month isn\'t coming', $p->health_for_app( A ) );
$x( 'UPDATE health_settings SET enabled_ts = NOW() - INTERVAL 31 DAY WHERE cs_user_id = ' . A );
check( $p->health_for_app( A ) === [ 'health' => 'on' ], 'but not a month later' );
$x( 'UPDATE health_settings SET enabled_ts = NOW() WHERE cs_user_id = ' . A );

// Permissions never read: a login exchanged from OAuth 1.0, most of the users
garmin( A, NULL );
check( $p->health_for_app( A ) === [ 'health' => 'needs_permission' ], 'permissions never read: needs_permission' );
$received = fn( string $when ) => $x( sprintf( "REPLACE INTO health_summaries (cs_user_id, type, start_ts, calendar_date, duration_s, received_ts) VALUES (%d, 'dailies', 1, '2026-01-01', 1, UNIX_TIMESTAMP(NOW() + INTERVAL %s) * 1000)", A, $when ) );
$received( '-1 DAY' );
check( $app->state( A ) === 'needs_permission', 'data from before they turned it on proves nothing' );
$received( '1 MINUTE' );
check( $app->state( A ) === 'on', 'data that came since does' );
$x( 'DELETE FROM health_summaries WHERE cs_user_id = ' . A );

$known = fn() => json_decode( $q( "SELECT permissions FROM garmin_oauth2 WHERE userId = 'ha-a'" )[0]['permissions'] ?? 'null', true );
check( $app->turn_on( A, $error ) === 'needs_permission' && times_asked() == 1 && $known() === NULL, 'turned on, Garmin doesn\'t answer: still unknown', $known() );
$x( "DELETE FROM backfills WHERE cs_user_id = " . A );
garmin_says( [ 'ACTIVITY_EXPORT' ] );
check( $app->turn_on( A, $error ) === 'needs_permission' && $known() === [ 'ACTIVITY_EXPORT' ] && backfills( A ) == [], 'turned on, Garmin says no: a login is needed, nothing asked', backfills( A ) );
garmin_says( [ 'ACTIVITY_EXPORT', 'HEALTH_EXPORT' ] );
check( $app->turn_on( A, $error ) === 'on' && $p->health_for_app( A ) === $history_missing && backfills( A ) == [], 'allowed in Garmin Connect since, without historical data', $p->health_for_app( A ) );
garmin_says( [ 'ACTIVITY_EXPORT', 'HEALTH_EXPORT', 'HISTORICAL_DATA_EXPORT' ] );
check( $app->turn_on( A, $error ) === 'on' && $p->health_for_app( A ) === [ 'health' => 'on' ] && count( backfills( A ) ) == 9, 'all of it: the month is asked for', backfills( A ) );
garmin_says( 503 );
check( $app->turn_on( A, $error ) === 'on' && times_asked() == 0, 'all known to be allowed: Garmin isn\'t asked' );
garmin( A, [ 'ACTIVITY_EXPORT', 'HEALTH_EXPORT' ] );
check( $p->health_for_app( A ) === [ 'health' => 'on' ], 'the month was asked for before: nothing is missing' );
$x( "UPDATE backfills SET status = 'no_permission' WHERE cs_user_id = " . A );
check( $p->health_for_app( A ) === $history_missing, 'refused by Garmin: missing' );
$x( "DELETE FROM backfills WHERE cs_user_id = " . A );
garmin( A, [ 'ACTIVITY_EXPORT', 'HEALTH_EXPORT', 'HISTORICAL_DATA_EXPORT' ] );
$p->queue_down = true;
check( $p->maybe_start_health_backfill( A ) === 0 && backfills( A ) == [], 'queue not reachable: the login goes on, nothing is marked as asked' );
$p->queue_down = false;
check( $p->maybe_start_health_backfill( A ) === 9, 'the login that grants it asks for every type' );
$asked = backfills( A );
check( count( $asked ) == 9 && $asked[0]['end_ts'] - $asked[0]['start_ts'] == 30 * 86400, 'a month back', $asked );
check( $p->maybe_start_health_backfill( A ) === 0 && backfills( A ) == $asked, 'the next login asks nothing again' );
$x( "UPDATE health_settings SET enabled_ts = '2026-01-02 03:04:05' WHERE cs_user_id = " . A );
check( $app->turn_on( A, $error ) === 'on' && $health->settings( A )['enabled_ts'] === '2026-01-02 03:04:05', 'on when it\'s already on: the consent keeps its time' );
$p->api_config['health_allowed_users'] = [];
check( $app->state( A ) === 'on' && $app->turn_on( A, $error ) === 'on', 'taken off the list with health on: still sees it, to turn it off' );
$p->api_config['health_allowed_users'] = $allowed;
$x( 'RENAME TABLE health_settings TO health_settings_gone' );
$failed = [ $app->state( A ), $app->days( A, '' ), $app->day( A, '2026-12-18' ), $app->turn_on( A, $error ), $error, $app->turn_off( A ), $app->delete( A ), $p->health_for_app( A ) ];
$x( 'RENAME TABLE health_settings_gone TO health_settings' );
check( $failed === [ false, false, false, false, 'database', false, false, [] ], 'a database failure is neither off nor an empty list', $failed );

// --- the cursor

fwrite( STDOUT, "Cursor\n" );
$health->enable( B );
$T = time() - 10 * 86400;
row( B, '2026-01-01', 1000, [ 'steps' => 1 ] );
// A rebuild: ten rows changed in the same second
$x( 'DELETE FROM health_daily WHERE cs_user_id = ' . A );
$same = [];
for( $i = 1; $i <= 10; $i++ ){
    $same[] = sprintf( '2026-11-%02d', $i );
    row( A, end( $same ), $T - 90000, [ 'steps' => $i ] );
}
row( A, '2026-10-01', $T - 80000, [ 'steps' => 0, 'sleep_score' => NULL ] );
$r = $app->days( A, '', 4, $T );
$pages = [ dates( $r ) ];
$resets = [ $r['reset'] ];
while( $r['more'] && count( $pages ) < 10 ){
    $r = $app->days( A, $r['cursor'], 4, $T );
    $pages[] = dates( $r );
    $resets[] = $r['reset'];
}
check( array_merge( ...$pages ) == array_merge( $same, [ '2026-10-01' ] ) && array_map( 'count', $pages ) == [ 4, 4, 3 ], 'first sync: every row once, in pages, though ten have the same time', $pages );
check( $resets == [ true, false, false ], 'only its first page starts from nothing', $resets );
$last = end( $r['days'] );
check( $last['steps'] === 0 && $last['sleep_score'] === NULL && $last['sleep_s'] === NULL && array_key_exists( 'hrv_ms', $last ), 'not measured is null, 0 is 0', $last );
$idle = $app->days( A, $r['cursor'], 4, $T + 60 );
check( $idle['days'] == [] && ! $idle['more'] && ! $idle['reset'] && $idle['cursor'] === $r['cursor'], 'nothing new: nothing sent, same cursor', $idle );
check( count( $idle['recent'] ) == 35, 'but the state of the last days, always', count( $idle['recent'] ) );

// An old day corrected
row( A, '2026-11-03', $T + 100, [ 'steps' => 33 ] );
$r = $app->days( A, $r['cursor'], 4, $T + 5000 );
check( dates( $r ) == [ '2026-11-03' ] && $r['days'][0]['steps'] === 33, 'a correction of an old day comes alone', $r['days'] );

// While paging, a push that started earlier commits, and the paging takes hours
$cursor = $r['cursor'];
$t = $T + 10000;
foreach( [ 1, 2, 3 ] as $i ){
    row( A, "2026-12-0$i", $t - 5 + $i, [ 'steps' => $i ] );                  // t-4 .. t-2
}
$one = $app->days( A, $cursor, 2, $t );
row( A, '2026-12-08', $t - 4, [ 'steps' => 8 ] );                             // committed late: before what was read
$x( "UPDATE health_daily SET ts = FROM_UNIXTIME(" . ( $t - 5 ) . ") WHERE cs_user_id = " . A . " AND calendar_date = '2026-12-08'" );
$two = $app->days( A, $one['cursor'], 2, $t + 7200 );
$next = $app->days( A, $two['cursor'], 200, $t + 7300 );
check( dates( $one ) == [ '2026-12-01', '2026-12-02' ] && $one['more'] && dates( $two ) == [ '2026-12-03' ] && ! $two['more'], 'two pages', [ dates( $one ), dates( $two ) ] );
check( in_array( '2026-12-08', dates( $next ) ), 'a push committed between two pages comes with the next sync, however long the paging took', dates( $next ) );
$later = $app->days( A, $next['cursor'], 200, $t + 7400 );
check( $later['days'] == [], 'and once is enough', dates( $later ) );

// The same with a real transaction, open while the app reads
$other = new GarminProcess();
$c = $other->sql->connection;
$now = $app->days( A, $later['cursor'] );
$c->begin_transaction();
$c->query( sprintf( "INSERT INTO health_daily (cs_user_id, calendar_date, steps) VALUES (%d, '2026-12-20', 20)", A ) );
sleep( 1 );
row( A, '2026-12-21', time(), [ 'steps' => 21 ] );
$during = $app->days( A, $now['cursor'] );
$c->commit();
$after = $app->days( A, $during['cursor'] );
check( dates( $during ) == [ '2026-12-21' ] && in_array( '2026-12-20', dates( $after ) ), 'a push not committed yet isn\'t passed over', [ dates( $during ), dates( $after ) ] );

foreach( [ 'x', '1.1.1', '2' . substr( $r['cursor'], 1 ), "$r[cursor]\n", str_repeat( '9', 500 ), "1' OR 1=1" ] as $bad ){
    $r2 = $app->days( A, $bad, 1 );
    check( $r2['reset'] && count( $r2['days'] ) == 1, 'a cursor we didn\'t give starts again: ' . substr( json_encode( $bad ), 0, 20 ) );
}
check( count( $app->days( A, '', 0 )['days'] ) == count( $app->days( A, '', 5000 )['days'] ), 'limit out of range: the maximum' );
check( dates( $app->days( B, '' ) ) == [ '2026-01-01' ], 'only the user\'s own' );

$plan = $q( sprintf( "EXPLAIN SELECT calendar_date FROM health_daily WHERE cs_user_id = %d AND ts >= FROM_UNIXTIME(%d) AND (ts > FROM_UNIXTIME(%d) OR CAST(calendar_date AS CHAR) > '2026-12-01') ORDER BY ts, calendar_date LIMIT 5", A, $T, $T ) )[0];
check( $plan['key'] === 'user_ts' && strpos( $plan['Extra'], 'filesort' ) === false, 'read through its index', $plan );

// --- one day

fwrite( STDOUT, "One day\n" );
$x( 'DELETE FROM health_daily WHERE cs_user_id = ' . A );
$midnight = 1797548400;                                                      // 2026-12-18 at +1
function push( string $type, array $changes = [] ) : void {
    global $health;
    static $samples = NULL;
    foreach( $samples ?? $samples = json_decode( file_get_contents( __DIR__ . '/sample-health-pushes.json' ), true ) as $push ){
        if( isset( $push[$type] ) ){
            $health->store_push( json_encode( [ $type => [ array_merge( $push[$type][0], [ 'userId' => 'ha-a' ], $changes ) ] ] ) );
        }
    }
}
push( 'dailies' );
push( 'sleeps' );                                                            // from 23:30 the evening before
push( 'hrv', [ 'hrvValues' => [ '600' => 55, '300' => 48, '900' => 0 ] ] );
push( 'stressDetails', [ 'durationInSeconds' => 86400, 'timeOffsetBodyBatteryValues' => [ '180' => 41, '360' => -1, '25200' => 81 ] ] );
push( 'stressDetails', [ 'calendarDate' => '2026-12-17', 'startTimeInSeconds' => $midnight - 86400, 'durationInSeconds' => 90000,
                         'timeOffsetBodyBatteryValues' => [ '1000' => 60, '84600' => 38, '85500' => 39, '86580' => 99 ] ] );
$d = $app->day( A, '2026-12-18' );
check( $d['body_battery'] === [ [ $midnight - 1800, 38 ], [ $midnight - 900, 39 ], [ $midnight + 180, 41 ], [ $midnight + 25200, 81 ] ],
       'Body Battery from the start of the night, no code, no sample twice', $d['body_battery'] );
check( $d['hrv_ms'] === [ [ 1797546900, 48 ], [ 1797547200, 55 ] ], 'overnight HRV in time order', $d['hrv_ms'] );
check( array_column( $d['sleep_stages'], 'stage' ) === [ 'deep', 'light', 'awake', 'rem' ] && $d['sleep_stages'][0] === [ 'stage' => 'deep', 'start_ts' => 1797546600, 'end_ts' => 1797552000 ],
       'stages in time order', $d['sleep_stages'] );
check( $d['day_start_ts'] === $midnight && $d['day_utc_offset_s'] === 3600 && $d['day_data_until_ts'] === $midnight + 86400, 'the hours of the day', $d );
check( $d['day'] == $app->days( A, '', 200 )['days'][array_search( '2026-12-18', dates( $app->days( A, '', 200 ) ) )] && $d['day']['sleep_quality'] === 'GOOD'
       && $d['day']['respiration_brpm'] === 14.2 && $d['day']['body_battery_at_wake'] === 81, 'the same row as in the list, types included', $d['day'] );
check( strpos( json_encode( $d ), 'summaryId' ) === false && strpos( json_encode( $d ), 'ha-a' ) === false, 'nothing of Garmin\'s raw record' );
$d = $app->day( A, '2026-12-17' );
check( count( $d['body_battery'] ) == 4 && $d['sleep_stages'] === [] && $d['hrv_ms'] === [] && $d['day_start_ts'] === NULL, 'a day without a night: the whole curve', $d );
$d = $app->day( A, '2020-01-01' );
check( $d['day']['date'] === '2020-01-01' && $d['day']['night'] === 'no_data' && $d['day']['steps'] === NULL && $d['body_battery'] === [], 'a date without anything has the same shape', $d );
check( HealthApp::stages( [ 'deep' => 'x', 'rem' => [ [ 'startTimeInSeconds' => 5 ], 7, [ 'startTimeInSeconds' => 9, 'endTimeInSeconds' => 9 ] ], 'other' => [ [ 'startTimeInSeconds' => 1, 'endTimeInSeconds' => 2 ] ] ] ) === []
       && HealthApp::stages( NULL ) === [], 'odd shapes ignored' );

// --- off, and on again

fwrite( STDOUT, "Off and on\n" );
$cursor = $app->days( A, '' )['cursor'];
$rows_of = fn() => [ $q( 'SELECT COUNT(*) AS n FROM health_daily WHERE cs_user_id = ' . A )[0]['n'], $q( 'SELECT COUNT(*) AS n FROM health_summaries WHERE cs_user_id = ' . A )[0]['n'] ];
$stored = $rows_of();
check( $app->turn_off( A ) && $app->state( A ) === 'off' && $app->days( A, $cursor ) === NULL && $app->day( A, '2026-12-18' ) === NULL, 'off: nothing can be read' );
check( $stored[0] > 0 && $rows_of() == $stored && backfills( A ) == [], 'but it is kept', $rows_of() );
check( $app->delete( A ) && $app->state( A ) === 'off', 'delete, when it is off' );
check( ! $q( 'SELECT 1 FROM health_daily WHERE cs_user_id = ' . A ) && ! $q( 'SELECT 1 FROM health_summaries WHERE cs_user_id = ' . A ) && backfills( A ) == [], 'nothing left' );
check( dates( $app->days( B, '' ) ) == [ '2026-01-01' ], 'another user keeps theirs' );
check( $app->turn_off( A ), 'off twice' );
$x( 'UPDATE health_settings SET disabled_ts = NULL WHERE cs_user_id = ' . A );
// What the user allowed Claude before
$both = 'activities:read health:read';
foreach( [ [ A, $both ], [ A, 'activities:read' ], [ A, 'health:read' ], [ B, $both ] ] as $i => $c ){
    $x( sprintf( "INSERT INTO mcp_connections (cs_user_id, pairing_id, client_id, client_name, browser, scopes, created_at, expires_at) VALUES (%d, %d, 'c', 'c%d', '', '%s', 1, 4000000000)", $c[0], 990211000 + $i, $i, $c[1] ) );
}
$x( sprintf( "INSERT INTO mcp_pairings (cs_user_id, code_hash, scopes, pairing_state, created_at, expires_at) VALUES (%d, 'ha', '%s', 'allowed', 1, 4000000000)", A, $both ) );
$allowed = fn() => array_column( $q( 'SELECT client_name, CONCAT(scopes, IF(revoked_at IS NULL, \'\', \' ended\')) AS s FROM mcp_connections WHERE cs_user_id IN (' . A . ',' . B . ')' ), 's', 'client_name' );
sleep( 1 );
check( $app->turn_on( A, $error ) === 'on' && count( backfills( A ) ) == 9, 'on again: Garmin is asked again, at once as it\'s granted', backfills( A ) );
check( $allowed() == [ 'c0' => 'activities:read', 'c1' => 'activities:read', 'c2' => 'health:read ended', 'c3' => $both ], 'on again: Claude has to ask for health again, the rest and other users stay', $allowed() );
check( $q( 'SELECT scopes FROM mcp_pairings WHERE cs_user_id = ' . A )[0]['scopes'] === 'activities:read', 'nor does a code allowed before give it' );
$x( "UPDATE mcp_connections SET scopes = '$both' WHERE client_name = 'c0' AND cs_user_id = " . A );
check( $app->turn_on( A, $error ) === 'on' && $health->enable( A ) && $allowed()['c0'] === $both, 'on when it is on: what is allowed stays', $allowed() );
push( 'dailies' );
$r = $app->days( A, $cursor );
check( $r['reset'] && dates( $r ) == [ '2026-12-18' ], 'a phone with the older cursor is told to start again', $r );

// --- cleanup

if( ! $verbose ){
    ob_end_clean();
}
cleanup();
printf( "%d tests, %d failures\n", $count, $failures );
exit( $failures == 0 ? 0 : 1 );
?>
