<?php
/*
 * Unit tests of ActivityMetrics::from_fit (api/lib/ActivityMetrics.php) on small synthetic
 * `fitjson activity` documents. No database, no fitjson binary (a script stands in for it).
 *
 *   php setup/test_activity_metrics.php      exit 0 when every check passes
 *
 * Also run by `test.py full`. Real files are covered there (gearstest.fit through the import).
 */

if( php_sapi_name() != 'cli' ){
    exit( 1 );
}
include_once( __DIR__ . '/../api/lib/ActivityMetrics.php' );

$failures = 0;
$checks = 0;
function check( $label, $ok, $detail = '' ){
    global $failures, $checks;
    $checks += 1;
    if( ! $ok ){
        $failures += 1;
        printf( "FAIL %s %s\n", $label, $detail );
    }
}
function one( array $messages ){
    $rows = ActivityMetrics::from_fit( [ 'schema' => 1, 'messages' => $messages ] );
    return $rows[0] ?? [];
}

// No session: no row
check( 'no session', ActivityMetrics::from_fit( [ 'schema' => 1, 'messages' => [ 'file_id' => [ [ 'type' => 'activity' ] ] ] ] ) === [] );
check( 'empty document', ActivityMetrics::from_fit( [] ) === [] );

// Every column of the table, and only those, minus the ones the database fills
$row = one( [ 'session' => [ [ 'sport' => 'running', 'start_time' => 1000, 'total_timer_time' => 600 ] ] ] );
$expected = array_diff( array_keys( ActivityMetrics::COLUMNS ), [ 'file_id', 'cs_user_id', 'ts' ] );
check( 'row has the table columns', array_values( array_diff( $expected, array_keys( $row ) ) ) == [] && count( $row ) == count( $expected ),
       json_encode( array_keys( $row ) ) );
check( 'version', $row['metrics_version'] === ActivityMetrics::VERSION );
check( 'no heart rate: no hr_source', $row['hr_source'] === null );

// Wrist, strap over ANT+ and BLE, unknown
$wrist = [ [ 'device_index' => 'creator', 'garmin_product' => 'fenix9', 'source_type' => 'local' ],
           [ 'device_index' => 'device_index_4', 'local_device_type' => 'whr', 'source_type' => 'local' ] ];
$session_hr = [ [ 'sport' => 'running', 'start_time' => 1000, 'avg_heart_rate' => 150 ] ];
$row = one( [ 'session' => $session_hr, 'device_info' => $wrist ] );
check( 'wrist', $row['hr_source'] === 'wrist' && $row['device'] === 'fenix9' && $row['sensors'] === null, json_encode( $row ) );

$ble = array_merge( $wrist, [ [ 'device_index' => 'device_index_7', 'source_type' => 'bluetooth_low_energy', 'ble_device_type' => 'heart_rate', 'manufacturer' => 'polar' ] ] );
$row = one( [ 'session' => $session_hr, 'device_info' => $ble ] );
check( 'BLE strap wins over wrist', $row['hr_source'] === 'strap'
       && json_decode( $row['sensors'], true ) == [ [ 'type' => 'heart_rate', 'manufacturer' => 'polar' ] ], json_encode( $row ) );

$row = one( [ 'session' => $session_hr, 'device_info' => [ $wrist[0] ] ] );
check( 'HR without a listed sensor', $row['hr_source'] === 'unknown' );

$row = one( [ 'session' => [ [ 'sport' => 'running' ] ], 'device_info' => $ble ] );
check( 'strap that recorded nothing: no hr_source', $row['hr_source'] === null && $row['sensors'] !== null );

// Text the 3-byte utf8 table refuses: emoji dropped, cut between characters
$row = one( [ 'session' => [ [ 'sport' => 'cycling', 'sport_profile_name' => "Vélo \u{1F6B4}" ] ] ] );
check( 'emoji dropped from the profile name', $row['sport_name'] === 'Vélo', json_encode( $row['sport_name'] ) );
$row = one( [ 'session' => [ [ 'sport' => 'cycling', 'sport_profile_name' => "\u{1F6B4}" ] ] ] );
check( 'profile name with only an emoji is NULL', $row['sport_name'] === null );
$row = one( [ 'session' => [ [ 'sport' => 'cycling', 'sport_profile_name' => str_repeat( 'a', 63 ) . 'éé' ] ] ] );
check( 'long profile name cut at 64 characters', $row['sport_name'] === str_repeat( 'a', 63 ) . 'é', json_encode( $row['sport_name'] ) );

// Repeated device_info (fitjson before 2.1.1): one device per index
$repeated = array_merge( $ble, $ble, $ble );
$row = one( [ 'session' => $session_hr, 'device_info' => $repeated ] );
check( 'repeated device_info counted once', count( json_decode( $row['sensors'], true ) ) == 1 );

// Out of range values become NULL instead of failing the insert
$row = one( [ 'session' => [ [ 'sport' => 'cycling', 'avg_heart_rate' => 300, 'total_training_effect' => 25.5,
                                'avg_power' => 70000, 'total_distance' => 1234.5 ] ] ] );
check( 'out of range is NULL', $row['avg_hr'] === null && $row['aerobic_te'] === null && $row['avg_power'] === null
       && $row['distance_m'] == 1234.5, json_encode( $row ) );

// Strings where numbers are expected are ignored
$row = one( [ 'session' => [ [ 'sport' => 'cycling', 'avg_power' => 'oops', 'total_ascent' => [ 1, 2 ] ] ] ] );
check( 'non numbers ignored', $row['avg_power'] === null && $row['ascent_m'] === null );

// Local offset from the activity message
$row = one( [ 'session' => $session_hr, 'activity' => [ [ 'timestamp' => 1000000, 'local_timestamp' => 1003600 ] ] ] );
check( 'local offset', $row['local_offset_s'] === 3600 );
$row = one( [ 'session' => $session_hr, 'activity' => [ [ 'timestamp' => 1000000, 'local_timestamp' => 1000000 + 86400 * 30 ] ] ] );
check( 'local offset of a clock not set', $row['local_offset_s'] === null );

// Climb splits: totals and time-weighted vertical speed
$splits = [
    [ 'split_type' => 'ascent_split', 'total_timer_time' => 1000, 'total_ascent' => 100, 'avg_vert_speed' => 0.1, 'avg_heart_rate' => 150, 'start_time' => 1000 ],
    [ 'split_type' => 'transition', 'total_timer_time' => 100, 'start_time' => 2000 ],
    [ 'split_type' => 'ascent_split', 'total_timer_time' => 3000, 'total_ascent' => 200, 'avg_vert_speed' => 0.05, 'avg_heart_rate' => 130, 'start_time' => 2100 ],
    [ 'split_type' => 'descent_split', 'total_timer_time' => 600, 'total_descent' => 300, 'avg_vert_speed' => -0.5, 'start_time' => 5100 ],
];
$row = one( [ 'session' => [ [ 'sport' => 'alpine_skiing', 'sub_sport' => 'backcountry', 'start_time' => 1000 ] ], 'split' => $splits ] );
check( 'climb totals', $row['climb_split_time_s'] == 4000 && $row['climb_split_m'] == 300 && $row['climb_split_rate_mh'] == 225,
       json_encode( [ $row['climb_split_time_s'], $row['climb_split_m'], $row['climb_split_rate_mh'] ] ) );
check( 'descent totals', $row['descent_split_m'] == 300 && $row['descent_split_rate_mh'] == -1800 );
$summary = json_decode( $row['splits'], true );
check( 'split summary', $summary['ascent_split']['count'] == 2 && $summary['ascent_split']['avg_hr'] == 135
       && $summary['transition']['time_s'] == 100 && ! isset( $summary['transition']['avg_hr'] ), $row['splits'] );

// Zones: the session's only, by session index
$zones = [
    [ 'reference_mesg' => 'lap', 'reference_index_value' => 0, 'time_in_hr_zone' => [ 1, 2 ] ],
    [ 'reference_mesg' => 'session', 'reference_index_value' => 0, 'hr_calc_type' => 'percent_max_hr',
      'hr_zone_high_boundary' => [ 100, 150, 200 ], 'time_in_hr_zone' => [ 10.04, 20, 30, null ],
      'power_zone_high_boundary' => [ 100, 200 ], 'time_in_power_zone' => [ 5, 6, 7 ], 'functional_threshold_power' => 250 ],
    [ 'reference_mesg' => 'session', 'reference_index_value' => 1, 'time_in_hr_zone' => [ 99, 99 ] ],
];
$row = one( [ 'session' => $session_hr, 'time_in_zone' => $zones ] );
$hr = json_decode( $row['hr_zones'], true );
$power = json_decode( $row['power_zones'], true );
check( 'hr zones', $hr == [ 'calc' => 'percent_max_hr', 'bounds' => [ 100, 150, 200 ], 'seconds' => [ 10.0, 20, 30, null ] ], $row['hr_zones'] );
check( 'power zones', $power['seconds'] == [ 5, 6, 7 ] && $power['functional_threshold_power'] == 250, $row['power_zones'] );

// Strength sets
$sets = [ [ 'set_type' => 'active', 'repetitions' => 10 ], [ 'set_type' => 'rest' ], [ 'set_type' => 'active', 'repetitions' => 8 ], [ 'set_type' => 'active' ] ];
$row = one( [ 'session' => [ [ 'sport' => 'training', 'sub_sport' => 'strength_training' ] ], 'set' => $sets ] );
check( 'strength', $row['active_sets'] === 3 && $row['total_reps'] === 18, json_encode( [ $row['active_sets'], $row['total_reps'] ] ) );

// Multisport: one row per session, splits and sets by time, zones by index
$rows = ActivityMetrics::from_fit( [ 'schema' => 1, 'messages' => [
    'session' => [
        [ 'sport' => 'swimming', 'start_time' => 1000, 'total_elapsed_time' => 1000, 'avg_heart_rate' => 140 ],
        [ 'sport' => 'cycling', 'start_time' => 2000, 'total_elapsed_time' => 3000, 'avg_heart_rate' => 150 ],
    ],
    'sport' => [ [ 'sport' => 'swimming', 'name' => 'Swim' ], [ 'sport' => 'cycling', 'name' => 'Bike' ] ],
    'split' => [ [ 'split_type' => 'ascent_split', 'start_time' => 2500, 'total_timer_time' => 100, 'total_ascent' => 50 ],
                 [ 'split_type' => 'ascent_split', 'start_time' => 9999, 'total_timer_time' => 100, 'total_ascent' => 70 ] ],
    'time_in_zone' => $zones,
] ] );
check( 'multisport rows', count( $rows ) == 2 && $rows[0]['session_index'] == 0 && $rows[1]['session_index'] == 1 );
check( 'multisport names', $rows[0]['sport_name'] === 'Swim' && $rows[1]['sport_name'] === 'Bike' );
check( 'multisport splits by time', $rows[0]['climb_split_m'] === null && $rows[1]['climb_split_m'] == 50, json_encode( $rows[1]['climb_split_m'] ) );
check( 'multisport zones by index', json_decode( $rows[1]['hr_zones'], true )['seconds'] == [ 99, 99 ] );

// Moving time. Records every 1 to 6 s, as a watch writes them when it chooses
function moving( array $session, array $columns, array $events = [] ){
    $rows = ActivityMetrics::from_fit( [ 'messages' => [ 'session' => [ $session + [ 'start_time' => 1000, 'total_timer_time' => 100000 ] ], 'event' => $events ],
                                         'records' => [ 'columns' => $columns ] ] );
    return $rows[0]['moving_s'];
}
$timer = function( int $at, string $type ){ return [ 'event' => 'timer', 'event_type' => $type, 'timestamp' => $at ]; };
$bike = [ 'sport' => 'cycling' ];
$columns = [ 'timestamp' => [ 1000, 1001, 1005, 1011, 1012 ], 'speed' => [ 0, 5, 0.4, 0.5, null ], 'distance' => [ 0, 5, 7, 10, 14 ] ];
check( 'cycling: the time of the records that move', moving( $bike, $columns ) == 1 + 6 + 1, json_encode( moving( $bike, $columns ) ) );
check( 'running: the timer', moving( [ 'sport' => 'running', 'total_timer_time' => 600.5 ], $columns ) == 600.5 );
$trail = [ 'sport' => 'running', 'sub_sport' => 'trail' ];
check( 'trail running: the time of the records that move', moving( $trail, $columns ) == 1 + 6 + 1, json_encode( moving( $trail, $columns ) ) );
check( 'trail running without records: NULL, not the timer', moving( $trail, [] ) === null );
check( 'no rule for the sport, no record: NULL', moving( [ 'sport' => 'swimming' ], $columns ) === null && moving( $bike, [] ) === null );
check( 'no speed nor distance: NULL', moving( $bike, [ 'timestamp' => [ 1000, 1001 ], 'speed' => [ null, null ] ] ) === null );
$still = [ 'timestamp' => [ 1000, 1001, 1002 ], 'distance' => [ 0, 0, 0 ] ];
check( 'indoor ride without a sensor, distance 0 all along: NULL, not 0', moving( $bike, $still ) === null, json_encode( moving( $bike, $still ) ) );
check( 'nor with a speed of 0 all along', moving( $bike, $still + [ 'speed' => [ 0, 0, 0 ] ] ) === null );
check( 'nor when the distance stays at that of an earlier leg', moving( $bike, [ 'distance' => [ 1500, null, 1500 ] ] + $still ) === null );
check( 'a distance alone is enough', moving( $bike, [ 'distance' => [ 0, 5, 5 ] ] + $still ) == 1 );
$columns = [ 'timestamp' => [ 1000, 1010, 1100, 1110 ], 'speed' => [ 5, 5, 5, 5 ], 'distance' => [ 0, 50, 90, 140 ] ];
check( 'a pause is not moving', moving( $bike, $columns, [ $timer( 1000, 'start' ), $timer( 1015, 'stop_all' ), $timer( 1095, 'start' ), $timer( 1110, 'stop_all' ) ] ) == 30,
       json_encode( moving( $bike, $columns, [ $timer( 1015, 'stop_all' ), $timer( 1095, 'start' ) ] ) ) );
check( 'a hole in the recording: distance over time', moving( $bike, $columns ) == 20 );
$minutes = range( 0, 1200, 5 );
$climb = [ 'timestamp' => array_map( function( $t ){ return 1000 + $t; }, $minutes ), 'enhanced_speed' => array_fill( 0, count( $minutes ), 0.1 ),
           'enhanced_altitude' => array_map( function( $t ){ return 1500 + min( $t, 600 ) * 0.1; }, $minutes ) ];
$tour = [ 'sport' => 'alpine_skiing', 'sub_sport' => 'backcountry' ];
check( 'ski touring: a steep climb is moving, the rest after it is not', abs( moving( $tour, $climb ) - 600 ) <= 30, json_encode( moving( $tour, $climb ) ) );
check( 'ski touring without GPS, only the altitude changes: NULL, not the climb alone', moving( $tour, [ 'enhanced_speed' => [], 'distance' => array_fill( 0, count( $minutes ), 0 ) ] + $climb ) === null );
check( 'on a bike it would not be', moving( $bike, $climb ) === 0.0 );
check( 'nor on a trail run: a stop in a climb is a stop', moving( $trail, $climb ) === 0.0 );
check( 'downhill skiing: lifts, so no rule', moving( [ 'sport' => 'alpine_skiing' ], $climb ) === null );

// What import does with records: a script stands in for fitjson and says how it was called
include_once( __DIR__ . '/../api/shared.php' );
$fake = tempnam( sys_get_temp_dir(), 'fitjson' );
file_put_contents( $fake, <<<'SH'
#!/bin/sh
data=$(head -c 7); cat > /dev/null
case "$data $*" in
    "bad all"*) exit 3;;
    "records"*--no-records*) ;;
    "records"*) exit 3;;
    "curves "*--efforts*) echo "a trap" >&2; exit 132;;
    "too old"*--efforts*) echo "unknown option --efforts" >&2; exit 1;;
    "time ou"*--no-records*) ;;
    "time ou"*--efforts*) exit 124;;
    "time ou"*) exit 99;;
esac
echo "{\"schema\":1,\"messages\":{},\"args\":\"$*\"}"
SH );
chmod( $fake, 0755 );
$process = ( new ReflectionClass( 'GarminProcess' ) )->newInstanceWithoutConstructor();
$process->api_config = [ 'fitjson_path' => $fake ];
$args = function( string $data ) use ( $process ){
    try {
        return $process->fit_import_document( $data )['args'];
    } catch( RuntimeException $e ){
        return $e->getMessage();
    }
};
check( 'import parses the records, with the best efforts', $args( 'a normal file' ) === 'activity --efforts -', $args( 'a normal file' ) );
$failed = function( string $data ) use ( $process ){ return $process->fit_import_document( $data )['efforts_failed'] ?? null; };
check( 'without the best efforts when they fail, and says why', $args( 'curves fail' ) === 'activity -' && $failed( 'curves fail' ) === 'fitjson exit 132: a trap' && $failed( 'a normal file' ) === null, $failed( 'curves fail' ) );
check( 'or when fitjson does not know them', $args( 'too old for it' ) === 'activity -' && strpos( $failed( 'too old for it' ), 'unknown option' ) !== false );
check( 'after a timeout: at once without the records', $args( 'time out' ) === 'activity --no-records -', $args( 'time out' ) );
check( 'not those of a huge file', $args( str_repeat( 'x', GarminProcess::FIT_RECORDS_MAX_BYTES + 1 ) ) === 'activity --no-records -' );
check( 'nor when that fails: the rest is kept', $args( 'records fail' ) === 'activity --no-records -', $args( 'records fail' ) );
check( 'a file that never parses fails', strpos( $args( 'bad all' ), 'fitjson exit 3' ) === 0, $args( 'bad all' ) );
unlink( $fake );

printf( "%d checks, %d failures\n", $checks, $failures );
exit( $failures > 0 ? 1 : 0 );
