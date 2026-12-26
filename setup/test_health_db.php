<?php
/**
 *  Integration tests for Garmin health data (api/lib/Health.php, the health kinds of
 *  api/lib/Backfill.php): the real server code against the database, with the backfill mock
 *  (docker/dev/mock/garmin/backfill.php) served by `php -S` on localhost.
 *
 *      php setup/test_health_db.php [-v]   # exit code 0 when all pass, -v shows the server log
 *
 *  Needs config.php on the include path, like every api script (test.py full runs it).
 *  It only touches its own rows (cs_user_id 990201-990206, the tasks it queues), deletes them
 *  before and after, and points the backfill URL at the mock in memory, so it never talks to
 *  Garmin. Fixtures are invented (setup/sample-health-pushes.json).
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

const ON = 990201;        // flag on
const OFF = 990202;       // flag never set
const OTHER = 990203;     // flag on, to check deletes stay per user
const NOHEALTH = 990204;  // flag on, Garmin answers 412 to health backfills
const GONE = 990205;      // flag on, no Garmin credentials (logged out)
const DISABLED = 990206;  // flag turned off
const PACE = 60;
$users = [ ON => 'hl-on', OFF => 'hl-off', OTHER => 'hl-other', NOHEALTH => 'nohealth-hl', GONE => 'hl-gone', DISABLED => 'hl-disabled' ];

// --- mock Garmin backfill endpoint

$work = sys_get_temp_dir() . '/cs_test_health_' . getmypid();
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
function mock_requests( string $userId ) : array {
    global $log;
    if( ! file_exists( $log ) ){
        return [];
    }
    $all = array_map( function( $l ){ return json_decode( $l, true ); }, file( $log, FILE_IGNORE_NEW_LINES ) );
    return array_values( array_filter( $all, function( $r ) use ( $userId ){ return $r['userId'] === $userId; } ) );
}

if( ! $verbose ){
    ob_start();
}
// Tasks queued as an echo of the command, so a worker on the same database changes nothing
$p = new class extends GarminProcess {
    function exec( $command, $logfile, $not_before_ts = NULL, $queue = NULL ){
        return parent::exec( "echo $command", $logfile, $not_before_ts, $queue );
    }
};
$p->verbose = false;
$p->use_queue = true;
$p->api_config = array_merge( $p->api_config, [
    'url_oauth2_backfill_health' => "http://127.0.0.1:$port/backfill?type=",
    'backfill_window_days' => 30,
    'backfill_pace_seconds' => PACE,
    'queue_autostart' => false,
] );
$p->ensure_schema();
$health = $p->health();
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
$first_error = intval( $sql->table_exists( 'error_health' ) ? ( $sql->query_first_row( 'SELECT COUNT(*) AS n FROM error_health' )['n'] ?? 0 ) : 0 );

function cleanup(){
    global $x, $users, $queue, $first_task;
    $ids = implode( ',', array_keys( $users ) );
    $names = implode( ',', array_map( function( $u ){ return "'$u'"; }, $users ) );
    foreach( [ 'health_summaries', 'health_daily', 'health_settings', 'backfills', 'users' ] as $table ){
        $x( "DELETE FROM `$table` WHERE cs_user_id IN ($ids)" );
    }
    $x( "DELETE FROM garmin_oauth2 WHERE userId IN ($names)" );
    $queue->sql->execute_query( sprintf( "DELETE FROM tasks WHERE task_id > %d AND task_command LIKE '%%runbackfill.php%%'", $first_task ) );
}
cleanup();

$now = time();
foreach( $users as $id => $userId ){
    $x( sprintf( "INSERT INTO users (cs_user_id, userId) VALUES (%d, '%s')", $id, $userId ) );
    if( $id != GONE ){
        $token = 'at.' . rtrim( strtr( base64_encode( $userId ), '+/', '-_' ), '=' ) . '.test';
        $x( sprintf( "INSERT INTO garmin_oauth2 (userId, access_token, refresh_token, access_expires_ts, refresh_expires_ts, source, permissions) VALUES ('%s', '%s', 'rt.none', %d, %d, 'login', '%s')",
                     $userId, $token, $now + 86400, $now + 80 * 86400, json_encode( [ 'ACTIVITY_EXPORT', 'HEALTH_EXPORT', 'HISTORICAL_DATA_EXPORT' ] ) ) );
    }
}

// Decoded to objects, so {"0": 55} and 51.0 are sent as Garmin sends them
$pushes = json_decode( file_get_contents( __DIR__ . '/sample-health-pushes.json' ) );
/** A copy of a record with changes */
function with( $record, array $changes ){
    $record = clone $record;
    foreach( $changes as $k => $v ){
        $record->$k = $v;
    }
    return $record;
}
/** The sample push of a type, for a user, with changes */
function push( string $type, string $userId, array $changes = [] ) : array {
    global $pushes;
    foreach( $pushes as $p ){
        if( isset( $p->$type ) ){
            return [ $type => [ with( $p->$type[0], array_merge( [ 'userId' => $userId ], $changes ) ) ] ];
        }
    }
    return [];
}
function store( array $push ){
    global $health;
    return $health->store_push( json_encode( $push, JSON_PRESERVE_ZERO_FRACTION ) );
}
function summaries( int $cs_user_id, string $type = '' ) : array {
    global $q;
    return $q( sprintf( "SELECT type, start_ts, calendar_date, duration_s, summary_id, received_ts FROM health_summaries WHERE cs_user_id = %d%s ORDER BY type, start_ts",
                        $cs_user_id, $type ? " AND type = '$type'" : '' ) );
}
function day( int $cs_user_id, string $date ) : ?array {
    global $sql;
    return $sql->query_first_row( sprintf( "SELECT * FROM health_daily WHERE cs_user_id = %d AND calendar_date = '%s'", $cs_user_id, $date ) );
}

// --- flag

fwrite( STDOUT, "Flag\n" );
check( $health->enable( ON ) && $health->enable( OTHER ) && $health->enable( NOHEALTH ) && $health->enable( GONE ) && $health->enable( DISABLED ), 'enable' );
$s = $health->settings( ON );
check( $s && $s['enabled'] == 1 && $s['source'] == 'admin' && $s['userId'] == 'hl-on' && ! empty( $s['enabled_ts'] ), 'stored with source and time', $s );
check( ! $health->enable( 999999999 ), 'unknown user: refused' );
check( $health->disable( DISABLED ) !== false && $health->settings( DISABLED )['enabled'] == 0, 'disable' );

// --- pushes

fwrite( STDOUT, "Pushes\n" );
check( store( push( 'dailies', 'hl-off' ) ) == 200 && count( summaries( OFF ) ) == 0, 'flag never set: 200, nothing stored' );
check( store( push( 'dailies', 'hl-disabled' ) ) == 200 && count( summaries( DISABLED ) ) == 0, 'flag turned off: 200, nothing stored' );
check( store( push( 'dailies', 'hl-unknown-user' ) ) == 200, 'unknown user: 200' );
check( store( [ 'epochs' => [ [ 'userId' => 'hl-on', 'startTimeInSeconds' => 1797548400, 'calendarDate' => '2026-12-18' ] ] ] ) == 200
       && count( summaries( ON ) ) == 0, 'type we don\'t store: 200, dropped' );
check( $health->store_push( 'not json' ) == 400 && $health->store_push( '[1,2]' ) == 400 && $health->store_push( '' ) == 400, 'not a JSON object: 400' );

$mixed = push( 'dailies', 'hl-on' );
$mixed['dailies'][] = with( $mixed['dailies'][0], [ 'userId' => 'hl-off' ] );
$mixed['dailies'][] = with( $mixed['dailies'][0], [ 'userId' => 'hl-other', 'steps' => 100 ] );
check( store( $mixed ) == 200 && count( summaries( ON ) ) == 1 && count( summaries( OFF ) ) == 0 && count( summaries( OTHER ) ) == 1,
       'a push mixing users: only those with the flag stored' );
$d = day( ON, '2026-12-18' );
check( $d && $d['steps'] == 9120 && $d['resting_hr'] == 49 && $d['day_duration_s'] == 86400 && $d['stress_qualifier'] == 'balanced', 'health_daily filled', $d );
check( day( OTHER, '2026-12-18' )['steps'] == 100, 'each user their own row' );

// every type of the samples
$all = 0;
foreach( $pushes as $push ){
    foreach( get_object_vars( $push ) as $type => $records ){
        $all += store( push( $type, 'hl-on' ) ) == 200 ? 1 : 0;
    }
}
check( $all == 9 && count( summaries( ON ) ) == 9, 'the nine types stored', summaries( ON ) );
$d = day( ON, '2026-12-18' );
check( $d['sleep_score'] == 84 && $d['hrv_avg'] == 52 && $d['bb_high'] == 55 && $d['vo2max'] == 51.0 && $d['skin_temp_dev_c'] == -0.40
       && $d['breathing_variation'] == 'MINIMAL' && $d['weight_g'] == 72400 && $d['bp_systolic'] == 121, 'one row with every type', $d );

// same push twice
$x( sprintf( "UPDATE health_daily SET ts = '2026-01-01 00:00:00' WHERE cs_user_id = %d", ON ) );
check( store( push( 'sleeps', 'hl-on' ) ) == 200 && count( summaries( ON, 'sleeps' ) ) == 1, 'same push twice: one record' );
check( day( ON, '2026-12-18' )['ts'] == '2026-01-01 00:00:00', 'same push twice: health_daily.ts unchanged', day( ON, '2026-12-18' )['ts'] );

// objects stay objects; no userId
$json = $health->summary_json( ON, 'stressDetails', 1797548400 );
check( strpos( $json, '"timeOffsetBodyBatteryValues":{"0":55}' ) !== false && strpos( $json, 'userId' ) === false, '{"0": 55} comes back as an object, no userId', $json );
store( push( 'hrv', 'hl-on', [ 'hrvValues' => new stdClass() ] ) );
$json = $health->summary_json( ON, 'hrv', 1797546600 );
check( strpos( $json, '"hrvValues":{}' ) !== false, '{} comes back as an object', $json );
check( strpos( $health->summary_json( ON, 'userMetrics', gmmktime( 0, 0, 0, 12, 18, 2026 ) ), '"vo2Max":51.0' ) !== false, 'numbers as sent' );

// dailies grow
check( store( push( 'dailies', 'hl-on', [ 'durationInSeconds' => 43200, 'steps' => 4000 ] ) ) == 200 && day( ON, '2026-12-18' )['steps'] == 9120,
       'dailies: a shorter one arriving later is ignored' );
store( push( 'dailies', 'hl-on', [ 'durationInSeconds' => 86400, 'steps' => 9500, 'summaryId' => 'x1-day-v2' ] ) );
$s = summaries( ON, 'dailies' );
check( count( $s ) == 1 && $s[0]['summary_id'] == 'x1-day-v2' && day( ON, '2026-12-18' )['steps'] == 9500, 'dailies: equal or longer replaces', $s );

// sleep tentative then final, another start
store( push( 'sleeps', 'hl-on', [ 'startTimeInSeconds' => 1797546000, 'validation' => 'ENHANCED_FINAL', 'deepSleepDurationInSeconds' => 6000, 'summaryId' => 'x1-sleep-final' ] ) );
$d = day( ON, '2026-12-18' );
check( count( summaries( ON, 'sleeps' ) ) == 2 && $d['sleep_validation'] == 'ENHANCED_FINAL' && $d['sleep_start_ts'] == 1797546000 && $d['deep_s'] == 6000,
       'tentative then final with another start: the day shows the final', $d );

// Body Battery at wake needs the sleep and the stress curve, whichever comes last. The sleep ends at 1797573600
$curve = function( int $end_value, int $length = 86400 ){
    return [ 'durationInSeconds' => $length, 'timeOffsetBodyBatteryValues' => [ '0' => 20, '25200' => $end_value ] ];
};
check( day( ON, '2026-12-18' )['bb_wake'] === NULL, 'no sample near the end of the sleep: no Body Battery at wake' );
store( push( 'stressDetails', 'hl-on', $curve( 81 ) ) );
check( day( ON, '2026-12-18' )['bb_wake'] == 81, 'Body Battery at wake when the curve comes after the sleep', day( ON, '2026-12-18' ) );
store( push( 'stressDetails', 'hl-other', $curve( 64 ) ) );
check( day( OTHER, '2026-12-18' )['bb_wake'] === NULL, 'nothing without a sleep' );
store( push( 'sleeps', 'hl-other' ) );
check( day( OTHER, '2026-12-18' )['bb_wake'] == 64 && day( OTHER, '2026-12-18' )['bb_high'] == 64, 'and when the sleep comes after the curve', day( OTHER, '2026-12-18' ) );
store( push( 'hrv', 'hl-on' ) );
check( day( ON, '2026-12-18' )['bb_wake'] == 81, 'another type leaves it alone' );

// a day longer than 24 h
store( push( 'dailies', 'hl-other', [ 'startTimeInSeconds' => 1797807600, 'calendarDate' => '2026-12-21', 'durationInSeconds' => 34 * 3600 ] ) );
check( day( OTHER, '2026-12-21' )['day_duration_s'] == 122400, 'a day of 34 h keeps its duration' );

// The two at the same moment: the curve is stored by another process that hasn't finished. The
// sleep has to wait for it, or neither push sees the other's record. Its lock is a shared one,
// so this fails if ours is too.
$x( sprintf( "DELETE FROM health_summaries WHERE cs_user_id = %d AND type IN ('sleeps', 'stressDetails')", OTHER ) );
$x( sprintf( "UPDATE health_daily SET bb_wake = NULL WHERE cs_user_id = %d", OTHER ) );
$writer = <<<'PHP'
chdir( $argv[1] );
include_once( '../shared.php' );
$c = ( new GarminProcess() )->sql->connection;
$c->begin_transaction();
$c->query( sprintf( "SELECT cs_user_id FROM health_settings WHERE cs_user_id = %d FOR SHARE", $argv[2] ) );
$data = $c->real_escape_string( gzencode( $argv[3] ) );
$c->query( sprintf( "INSERT INTO health_summaries (cs_user_id, type, start_ts, calendar_date, duration_s, data, received_ts) VALUES (%d, 'stressDetails', 1797548400, '2026-12-18', 86400, '%s', 1)", $argv[2], $data ) );
echo "ready\n";
usleep( 700000 );
echo $c->commit() ? "done\n" : "failed\n";
PHP;
$record = json_encode( array_merge( [ 'startTimeInSeconds' => 1797548400 ], $curve( 66 ) ) );
$proc = proc_open( [ PHP_BINARY, '-r', $writer, '--', getcwd(), (string)OTHER, $record ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'file', "$work/server.log", 'a' ] ], $writer_pipes );
$ready = trim( (string)fgets( $writer_pipes[1] ) );
$code = store( push( 'sleeps', 'hl-other' ) );
$end = trim( (string)fgets( $writer_pipes[1] ) );
proc_close( $proc );
check( $ready == 'ready' && $end == 'done' && $code == 200 && day( OTHER, '2026-12-18' )['bb_wake'] == 66,
       'sleep and curve stored at the same moment: the second waits and sees both', [ $ready, $end, $code, day( OTHER, '2026-12-18' )['bb_wake'] ] );

// out of range, codes, records without a date or time
$bad = push( 'dailies', 'hl-on', [ 'startTimeInSeconds' => 1797634800, 'calendarDate' => '2026-12-19', 'averageStressLevel' => -1, 'restingHeartRateInBeatsPerMinute' => 0, 'steps' => 77777 ] );
$bad['dailies'][] = [ 'userId' => 'hl-on', 'calendarDate' => '2026-12-19', 'steps' => 99991 ];                 // no time
$bad['userMetrics'] = [ [ 'userId' => 'hl-on', 'vo2Max' => 55.5, 'fitnessAge' => 33 ] ];                       // no date
check( store( $bad ) == 200, 'records without a date or time: still 200' );
$d = day( ON, '2026-12-19' );
check( $d && $d['steps'] == 77777 && $d['avg_stress'] === NULL && $d['resting_hr'] === NULL, 'the other record stored; codes and impossible values NULL', $d );
$errors = $q( sprintf( 'SELECT json, message FROM error_health ORDER BY ts LIMIT 100 OFFSET %d', $first_error ) );
$text = json_encode( $errors );
check( count( $errors ) == 1 && strpos( $text, 'dailies' ) !== false && strpos( $text, 'userMetrics' ) !== false, 'skipped records noted in error_health', $errors );
check( strpos( $text, '99991' ) === false && strpos( $text, '55.5' ) === false && strpos( $text, 'hl-on' ) === false, 'no health value or userId in error_health', $text );

// local date
store( [ 'bloodPressures' => [ [ 'userId' => 'hl-on', 'measurementTimeInSeconds' => gmmktime( 23, 10, 0, 12, 20, 2026 ), 'measurementTimeOffsetInSeconds' => 3600, 'systolic' => 118 ] ] ] );
check( day( ON, '2026-12-21' )['bp_systolic'] == 118 && day( ON, '2026-12-20' ) === NULL, 'a measurement just after midnight local time: the local date' );
// latest measurement of the day wins, whatever the order received
store( [ 'bloodPressures' => [ [ 'userId' => 'hl-on', 'measurementTimeInSeconds' => gmmktime( 23, 5, 0, 12, 20, 2026 ), 'measurementTimeOffsetInSeconds' => 3600, 'systolic' => 140 ] ] ] );
check( day( ON, '2026-12-21' )['bp_systolic'] == 118, 'blood pressure: the latest measurement, not the last received' );

// database failure: nothing of the push stored
$before = count( summaries( ON ) );
$x( 'RENAME TABLE health_daily TO health_daily_off' );
$code = store( push( 'skinTemp', 'hl-on', [ 'startTimeInSeconds' => 1797700000, 'calendarDate' => '2026-12-20' ] ) );
$x( 'RENAME TABLE health_daily_off TO health_daily' );
check( $code == 503 && count( summaries( ON ) ) == $before, 'database failure: 503, nothing stored', [ $code, count( summaries( ON ) ), $before ] );

// Two pushes of a user colliding. Another process locks the day's row, then wants the settings
// row this push holds: a deadlock, every time. It has changed more rows, so MySQL ends ours.
$other = <<<'PHP'
chdir( $argv[1] );
include_once( '../shared.php' );
$c = ( new GarminProcess() )->sql->connection;
$c->begin_transaction();
for( $i = 1; $i <= 60; $i++ ){
    $c->query( sprintf( "INSERT INTO health_daily (cs_user_id, calendar_date, steps) VALUES (%d, DATE_ADD('2001-01-01', INTERVAL %d DAY), 1)", $argv[3], $i ) );
}
$c->query( sprintf( "UPDATE health_daily SET floors = 99 WHERE cs_user_id = %d AND calendar_date = '2026-12-18'", $argv[2] ) );
echo "ready\n";
usleep( 700000 );
$ok = $c->query( sprintf( "UPDATE health_settings SET source = 'other' WHERE cs_user_id = %d", $argv[2] ) );
$c->commit();
echo $ok ? "done\n" : "ended\n";
PHP;
$proc = proc_open( [ PHP_BINARY, '-r', $other, '--', getcwd(), (string)ON, (string)OTHER ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'file', "$work/server.log", 'a' ] ], $other_pipes );
$ready = trim( (string)fgets( $other_pipes[1] ) );
$code = store( push( 'dailies', 'hl-on', [ 'steps' => 9600 ] ) );
$end = trim( (string)fgets( $other_pipes[1] ) );
proc_close( $proc );
$source = $health->settings( ON )['source'];
check( $ready == 'ready' && $end == 'done' && $source == 'other', 'a deadlock was forced, the other side went through', [ $ready, $end, $source ] );
check( $code == 200 && day( ON, '2026-12-18' )['steps'] == 9600, 'deadlock: tried again at once, stored', [ $code, day( ON, '2026-12-18' )['steps'] ] );
$x( sprintf( "DELETE FROM health_daily WHERE cs_user_id = %d AND calendar_date < '2002-01-01'", OTHER ) );

// --- rebuild

fwrite( STDOUT, "Rebuild\n" );
$columns = array_diff( array_keys( HealthSummary::daily_columns() ), [ 'ts' ] );
$snapshot = function() use ( $q, $columns ){
    return $q( sprintf( 'SELECT %s FROM health_daily WHERE cs_user_id = %d ORDER BY calendar_date', implode( ',', $columns ), ON ) );
};
$before = $snapshot();
$x( sprintf( "UPDATE health_daily SET steps = 1, hrv_avg = NULL, bb_wake = NULL WHERE cs_user_id = %d", ON ) );
$x( sprintf( "INSERT INTO health_daily (cs_user_id, calendar_date, steps) VALUES (%d, '2020-01-01', 5)", ON ) );
check( $health->rebuild( ON ) !== false && $snapshot() == $before, 'health_daily rebuilt from health_summaries gives the same rows', [ $before, $snapshot() ] );

// --- deletes

fwrite( STDOUT, "Deletes\n" );
store( push( 'dailies', 'hl-gone' ) );
$other_rows = count( summaries( OTHER ) );
$kept = count( summaries( ON ) );
$days_kept = $snapshot();
check( $health->disable( ON ) && $kept > 0 && count( summaries( ON ) ) == $kept && $snapshot() == $days_kept && $health->settings( ON )['enabled'] == 0, 'disable keeps the user\'s rows' );
check( store( push( 'dailies', 'hl-on' ) ) == 200 && count( summaries( ON ) ) == $kept && $snapshot() == $days_kept, 'what comes while it is off is dropped' );
$cred = $q( "SELECT 1 FROM garmin_oauth2 WHERE userId = 'hl-on'" );
if( ! $cred ){
    $x( "INSERT INTO garmin_oauth2 (userId, access_token, refresh_token) VALUES ('hl-on', 'a', 'r')" );
}
$r = $health->cleanup( true );
check( $r['ok'] && ! in_array( ON, $r['orphans'] ) && count( summaries( ON ) ) == $kept, 'the daily cleanup keeps what a user who turned it off has', $r );
if( ! $cred ){
    $x( "DELETE FROM garmin_oauth2 WHERE userId = 'hl-on'" );
}
$x( sprintf( 'UPDATE health_settings SET disconnected_ts = NULL WHERE cs_user_id = %d', GONE ) ); // for the cleanup tests below
$deleted = $health->delete_users( [ ON ] );
check( $deleted !== false && $deleted['summaries'] == $kept && count( summaries( ON ) ) == 0 && day( ON, '2026-12-18' ) === NULL, 'delete deletes the user\'s rows, also when it is off', $deleted );
check( count( summaries( OTHER ) ) == $other_rows && $other_rows > 0 && day( OTHER, '2026-12-18' ) !== NULL, 'and nobody else\'s' );
check( store( push( 'dailies', 'hl-on' ) ) == 200 && count( summaries( ON ) ) == 0, 'after delete: dropped' );

// daily cleanup
$r = $health->cleanup( false );
check( $r['disconnected'] == [ GONE ] && count( summaries( GONE ) ) == 1 && $health->settings( GONE )['disconnected_ts'] === NULL, 'cleanup without --execute: shows only', $r );
$r = $health->cleanup( true );
$s = $health->settings( GONE );
check( $r['ok'] && in_array( GONE, $r['disconnected'] ) && ! empty( $s['disconnected_ts'] ) && $s['enabled'] == 1 && count( summaries( GONE ) ) == 1,
       'no Garmin credentials: marked disconnected, data kept', [ $r, $s ] );
$x( sprintf( "UPDATE health_settings SET disconnected_ts = DATE_SUB(NOW(), INTERVAL 29 DAY) WHERE cs_user_id = %d", GONE ) );
$r = $health->cleanup( true );
check( count( summaries( GONE ) ) == 1 && $health->settings( GONE )['enabled'] == 1, '29 days disconnected: kept' );
$x( sprintf( "UPDATE health_settings SET disconnected_ts = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE cs_user_id = %d", GONE ) );
$r = $health->cleanup( true );
check( in_array( GONE, $r['expired'] ) && count( summaries( GONE ) ) == 0 && $health->settings( GONE )['enabled'] == 0, '30 days disconnected: deleted, flag off', $r );
check( count( summaries( OTHER ) ) == $other_rows, 'cleanup left the connected users alone' );
// back after a disconnection
$x( sprintf( "UPDATE health_settings SET disconnected_ts = NOW() WHERE cs_user_id = %d", OTHER ) );
$r = $health->cleanup( true );
check( in_array( OTHER, $r['reconnected'] ) && $health->settings( OTHER )['disconnected_ts'] === NULL, 'back: unmarked' );
// off with data kept, and no Garmin credentials: not kept for ever
$health->enable( GONE );
store( push( 'dailies', 'hl-gone' ) );
$health->disable( GONE );
$r = $health->cleanup( true );
check( in_array( GONE, $r['disconnected'] ) && count( summaries( GONE ) ) == 1, 'off, no Garmin credentials: marked disconnected, data kept', $r );
$x( sprintf( "UPDATE health_settings SET disconnected_ts = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE cs_user_id = %d", GONE ) );
$r = $health->cleanup( true );
check( in_array( GONE, $r['expired'] ) && count( summaries( GONE ) ) == 0, 'off and 30 days disconnected: deleted', $r );
$r = $health->cleanup( true );
check( ! in_array( GONE, $r['expired'] ) && ! in_array( GONE, $r['disconnected'] ), 'and then left alone', $r );
// rows of a user without settings
$x( sprintf( "INSERT INTO health_daily (cs_user_id, calendar_date, steps) VALUES (%d, '2026-12-18', 5)", OFF ) );
$r = $health->cleanup( true );
check( in_array( OFF, $r['orphans'] ) && day( OFF, '2026-12-18' ) === NULL, 'rows of a user without settings: deleted' );

// --- backfill

fwrite( STDOUT, "Backfill\n" );
$health->enable( ON );
$kinds = array_keys( Backfill::HEALTH_KINDS );
$started = $backfill->start_health( ON, 'hl-on', 20 );
$rows = $q( sprintf( 'SELECT * FROM backfills WHERE cs_user_id = %d ORDER BY backfill_id', ON ) );
check( count( $rows ) == 9 && array_column( $rows, 'kind' ) == $kinds && count( array_unique( array_column( $rows, 'start_ts' ) ) ) == 1
       && intval( $rows[0]['end_ts'] ) - intval( $rows[0]['start_ts'] ) == 20 * 86400, 'one window per type for 20 days', $rows );
$tasks = $queue->sql->query_as_array( sprintf( "SELECT task_command, not_before_ts FROM tasks WHERE task_id > %d AND task_command LIKE '%%runbackfill.php%%' ORDER BY task_id", $first_task ) );
$times = array_map( function( $t ){ return $t['not_before_ts'] ? strtotime( $t['not_before_ts'] ) : 0; }, $tasks );
check( count( $tasks ) == 9 && $times[0] == 0 && $times[1] >= $now + PACE && $times[8] >= $now + 8 * PACE, 'one task each, the types paced one after the other', $tasks );

$started = $backfill->start_health( ON, 'hl-on', 30 );
$rows = $q( sprintf( "SELECT * FROM backfills WHERE cs_user_id = %d AND kind = 'h_sleeps' ORDER BY seq", ON ) );
$reach = time() - intval( $rows[1]['start_ts'] ?? 0 ) - 30 * 86400;
check( count( $rows ) == 2 && $rows[1]['seq'] == 1 && $rows[1]['end_ts'] == $rows[0]['start_ts'] && $reach >= 0 && $reach < 60,
       'a second run extends further back, to 30 days ago and no more', $rows );
$started = $backfill->start_health( ON, 'hl-on', 30 );
check( array_unique( array_column( $started, 2 ) ) == [ 0 ] && count( $q( sprintf( 'SELECT backfill_id FROM backfills WHERE cs_user_id = %d', ON ) ) ) == 18,
       'a third run has nothing left to ask', $started );

$statuses = array_map( function( $r ) use ( $backfill ){ return $backfill->run( $r['backfill_id'] ); },
                       $q( sprintf( "SELECT backfill_id FROM backfills WHERE cs_user_id = %d AND seq = 0 ORDER BY backfill_id", ON ) ) );
$requests = mock_requests( 'hl-on' );
check( array_unique( $statuses ) == [ 'requested' ] && array_column( $requests, 'type' ) == array_values( Backfill::HEALTH_KINDS ),
       'each window sent to its type\'s URL', [ $statuses, $requests ] );

$backfill->start_health( NOHEALTH, 'nohealth-hl', 30, [ 'h_sleeps' ] );
$row = $q( sprintf( "SELECT * FROM backfills WHERE cs_user_id = %d", NOHEALTH ) )[0] ?? NULL;
check( $row && $backfill->run( $row['backfill_id'] ) == 'no_permission', 'health 412: no_permission' );
check( $p->oauth2->has_permission( 'nohealth-hl', 'HISTORICAL_DATA_EXPORT' ) === true, 'a health 412 leaves the historical data permission alone' );
check( $backfill->backfill_end_for_users( [ ON, NOHEALTH ] ) == [], 'health backfills don\'t silence activity notifications' );
$x( sprintf( "INSERT INTO backfills (cs_user_id, userId, kind, seq, start_ts, end_ts, status) VALUES (%d, 'hl-on', 'initial', 0, 100, %d, 'requested')", ON, $now - 3600 ) );
check( $backfill->backfill_end_for_users( [ ON ] ) == [ ON => $now - 3600 ], 'activity backfills still do' );

// disable forgets the health backfills, so enabling again can ask for the deleted days
$health->disable( ON );
$kinds_left = array_column( $q( sprintf( 'SELECT kind FROM backfills WHERE cs_user_id = %d', ON ) ), 'kind' );
check( $kinds_left == [ 'initial' ] && count( $q( sprintf( 'SELECT kind FROM backfills WHERE cs_user_id = %d', NOHEALTH ) ) ) == 1,
       'disable removes the user\'s health backfills, not the activity one or another user\'s', $kinds_left );
$health->enable( ON );
$backfill->start_health( ON, 'hl-on', 30, [ 'h_sleeps' ] );
$row = $q( sprintf( "SELECT * FROM backfills WHERE cs_user_id = %d AND kind = 'h_sleeps'", ON ) );
check( count( $row ) == 1 && $row[0]['seq'] == 0 && intval( $row[0]['end_ts'] ) >= $now, 'a backfill after enabling again starts from now', $row );

// a refused window doesn't count as requested
$sleeps = function() use ( $q ){ return $q( sprintf( "SELECT * FROM backfills WHERE cs_user_id = %d AND kind = 'h_sleeps' ORDER BY start_ts DESC", ON ) ); };
$x( sprintf( "UPDATE backfills SET start_ts = %d, end_ts = %d WHERE backfill_id = %d", $now - 60 * 86400, $now - 30 * 86400, $row[0]['backfill_id'] ) );
check( $backfill->run( $row[0]['backfill_id'] ) == 'failed' && $sleeps()[0]['http_status'] == 400, 'a window that starts too long ago: 400, failed', $sleeps() );
$backfill->start_health( ON, 'hl-on', 90, [ 'h_sleeps' ] );
$row = $sleeps();
check( count( $row ) == 1 && $row[0]['status'] == 'queued' && intval( $row[0]['end_ts'] ) >= $now && intval( $row[0]['end_ts'] ) - intval( $row[0]['start_ts'] ) == 30 * 86400,
       'the next run asks again, 90 days cut to 30', $row );
check( $backfill->run( $row[0]['backfill_id'] ) == 'requested', 'and Garmin accepts it' );

// newest window failed, an older one went through: only the failed one is asked again
$middle = $now - 10 * 86400;
$x( sprintf( "UPDATE backfills SET end_ts = %d WHERE backfill_id = %d", $middle, $row[0]['backfill_id'] ) );
$x( sprintf( "INSERT INTO backfills (cs_user_id, userId, kind, seq, start_ts, end_ts, status) VALUES (%d, 'hl-on', 'h_sleeps', 1, %d, %d, 'failed')", ON, $middle, $now ) );
$backfill->start_health( ON, 'hl-on', 30, [ 'h_sleeps' ] );
$row = $sleeps();
check( count( $row ) == 2 && $row[0]['status'] == 'queued' && $row[0]['start_ts'] == $middle && $row[0]['end_ts'] == $now && $row[1]['status'] == 'requested',
       'a failed window newer than one that went through is asked again', $row );

// --- cleanup

if( ! $verbose ){
    ob_end_clean();
}
cleanup();
$sql->execute_query( sprintf( 'DELETE FROM error_health WHERE json LIKE \'%%"skipped"%%\' AND message LIKE \'%%2026-12-19%%\'' ) );
proc_terminate( $server );
proc_close( $server );
array_map( 'unlink', glob( "$work/*" ) );
@rmdir( $work );

printf( "%d tests, %d failures\n", $count, $failures );
exit( $failures == 0 ? 0 : 1 );
?>
