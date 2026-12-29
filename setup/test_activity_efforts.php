<?php
/*
 * Tests of the best efforts that fitjson calculates, through `fitjson efforts`: the shared cases of setup/efforts_cases/,
 * and random activities against the slow calculation of efforts_reference.php. And of the rows that ActivityEfforts
 * (api/lib/ActivityEfforts.php) makes of them. No database.
 *
 *   php setup/test_activity_efforts.php [fitjson]     exit 0 when every check passes
 *
 * fitjson: the binary, by default the image's. Also run by `test.py full`.
 */

if( php_sapi_name() != 'cli' ){
    exit( 1 );
}
include_once( __DIR__ . '/../api/lib/ActivityMetrics.php' );
include_once( __DIR__ . '/../api/lib/ActivityEfforts.php' );
include_once( __DIR__ . '/efforts_reference.php' );

$failures = 0;
$checks = 0;
function check( $label, $ok, $detail = '' ){
    global $failures, $checks;
    $checks += 1;
    if( ! $ok ){
        $failures += 1;
        printf( "FAIL %s %s\n", $label, is_string( $detail ) ? $detail : json_encode( $detail ) );
    }
}

$fitjson = $argv[1] ?? '/usr/local/bin/fitjson';
if( ! is_executable( $fitjson ) ){
    fwrite( STDERR, "no fitjson at $fitjson: run it in the container, or give its path\n" );
    exit( 2 );
}

/** The document with its best efforts, as import gets it from a FIT file */
function calculated( array $doc ) : array {
    global $fitjson;
    $proc = proc_open( [ $fitjson, 'efforts', '-' ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ] ], $pipes );
    foreach( [ 'messages', 'records' ] as $part ){ // {}, not []
        $doc[$part] = isset( $doc[$part] ) ? (object) $doc[$part] : null;
    }
    if( isset( $doc['records']->columns ) ){
        $doc['records']->columns = (object) $doc['records']->columns;
    }
    fwrite( $pipes[0], json_encode( array_filter( $doc ) ) );
    fclose( $pipes[0] );
    $efforts = json_decode( stream_get_contents( $pipes[1] ), true );
    fclose( $pipes[1] );
    if( proc_close( $proc ) != 0 || ! is_array( $efforts ) ){
        echo "FAIL fitjson efforts gave no answer\n";
        exit( 1 );
    }
    return [ 'messages' => (array) ( $doc['messages'] ?? [] ), 'efforts' => $efforts ];
}

/** session index => metric => row */
function efforts( array $case ) : array {
    $rows = [];
    foreach( ActivityEfforts::from_fit( calculated( [ 'messages' => [ 'session' => $case['sessions'], 'event' => $case['events'] ], 'records' => [ 'columns' => $case['columns'] ] ] ) ) as $row ){
        $rows[$row['session_index']][$row['metric']] = $row;
    }
    return $rows;
}

/** Equal within the rounding: 0.1 of a value or a start, a second standing still or paused */
function same( ?array $got, ?array $expected ) : bool {
    if( $got === null || $expected === null || count( $got ) != count( $expected ) ){
        return $got === $expected;
    }
    foreach( $expected as $i => $point ){
        foreach( $point as $j => $v ){
            $w = $got[$i][$j] ?? null;
            if( $v === null || $w === null ? $v !== $w : abs( $w - $v ) > [ 0, 0.11, 0.11, 1, 1 ][$j] ){
                return false;
            }
        }
    }
    return true;
}

$files = glob( __DIR__ . '/efforts_cases/*.json' );
check( 'the shared cases are there', count( $files ) == 25, count( $files ) );
foreach( $files as $file ){
    $case = json_decode( file_get_contents( $file ), true );
    $rows = efforts( $case );
    check( basename( $file ) . ': one row per session and metric', count( $rows ) == count( $case['expected'] ) && count( $rows[0] ) == count( ActivityEfforts::METRICS ) );
    foreach( $case['expected'] as $index => $curves ){
        foreach( $curves as $metric => $curve ){
            foreach( $curve as $kind => $points ){
                check( sprintf( '%s: %s %s of session %d', basename( $file ), $metric, $kind, $index ), same( $rows[$index][$metric][$kind], $points ),
                       [ 'got' => $rows[$index][$metric][$kind], 'expected' => $points ] );
            }
        }
    }
}

// Written by hand, so that a mistake in the reference shows too
$case = function( string $name ){ return efforts( json_decode( file_get_contents( __DIR__ . "/efforts_cases/$name.json" ), true ) ); };
$point = function( ?array $points, $key ){ return array_values( array_filter( $points ?? [], function( $p ) use ( $key ){ return $p[0] == $key; } ) )[0] ?? null; };
$interval = $case( 'one_hard_interval' )[0]['power']['points'];
check( 'the 5 min are the interval', $point( $interval, 300 ) == [ 300, 300, 400, 0 ], $point( $interval, 300 ) );
check( '10 min: half of it', $point( $interval, 600 ) == [ 600, 225, 100, 0 ], $point( $interval, 600 ) );
$pause = $case( 'pause' )[0];
check( 'unbroken: at most the 198 s after the pause at 320 W, then slower', $point( $pause['power']['points'], 300 )[1] < 300, $point( $pause['power']['points'], 300 ) );
check( 'joined: 5 min at 320 W with 100 s paused', $point( $pause['power']['joined'], 300 ) == [ 300, 320, 200, 0, 100 ], $point( $pause['power']['joined'], 300 ) );
check( 'joined pace: 1 km at 4.5 m/s', $point( $pause['pace']['joined'], 1000 )[1] == 222.2, $pause['pace']['joined'] );
check( 'the red light is in the 5 min', $point( $case( 'standing_still' )[0]['power']['points'], 300 ) == [ 300, round( 280 * 260 / 300, 1 ), 300, 40 ] );
$climb = $case( 'climb_and_cable_car' )[0]['climb_rate'];
check( 'climb: 600 m/h, the cable car left out', abs( $point( $climb['points'], 600 )[1] - 600 ) < 1 && $climb['joined'] === null, $climb );
$drive = $case( 'drive_in_a_hike' )[0];
check( 'drive: the best 400 m is on foot, after it', $point( $drive['pace']['points'], 400 )[1] == 266.7 && $point( $drive['pace']['points'], 400 )[2] > 2100, $drive['pace'] );
check( 'drive: so is the best climb', $point( $drive['climb_rate']['points'], 600 )[1] == 540 && $point( $drive['climb_rate']['points'], 1200 )[1] == 540, $drive['climb_rate'] );
check( 'drive: no window goes over it, not even joined', $drive['pace']['joined'] === null && $point( $drive['pace']['points'], 5000 ) === null, $drive['pace'] );
check( 'drive: the heart rate has its longest points', $point( $drive['hr']['points'], 3600 ) !== null );
check( 'a ride as a run: nothing for pace', $case( 'ride_as_a_run' )[0]['pace'] == [ 'points' => [], 'joined' => null ] + $case( 'ride_as_a_run' )[0]['pace'] );
$jump = $case( 'distance_jump' )[0]['pace'];
check( 'a jump of the distance: as if it were not there, up to 5 km', array_column( $jump['points'], 1 ) == [ 114.3, 285.7, 459.8, 1428.6 ], $jump );
$ahead = $case( 'distance_runs_ahead' )[0]['pace'];
check( 'the distance runs ahead: the best 400 m is the faster part, at 3.2 m/s', $point( $ahead['points'], 400 )[1] == 125 && $point( $ahead['points'], 400 )[2] >= 1200, $ahead );
$late = $case( 'distance_catches_up' )[0]['pace'];
check( 'the distance catches up: 1 km after it at 3.4 m/s, and no window over it', $point( $late['points'], 1000 )[1] == 294.1 && $point( $late['points'], 1000 )[2] >= 2000
    && $point( $late['points'], 10000 ) === null && $late['joined'] === null, $late );
$beats = $case( 'heart_rate_error' )[0]['hr'];
check( 'a wrong heart rate: the best 3 min are the 195 of later', $point( $beats['points'], 180 )[1] == 195 && $point( $beats['points'], 180 )[2] >= 1500, $beats );
check( 'and no window over it', $point( $beats['points'], 1800 ) === null && $beats['joined'] === null, $beats );
$car = $case( 'cable_car_with_the_timer' )[0]['climb_rate'];
check( 'a cable car: the best 10 min are on foot, at 540 m/h', $point( $car['points'], 600 )[1] == 540 && $point( $car['points'], 3600 ) === null, $car );
$low = $case( 'altitude_jump' )[0]['climb_rate'];
check( 'a jump of the altitude: the climb is the one of later, at 360 m/h', $point( $low['points'], 600 )[1] == 360 && $point( $low['points'], 600 )[2] >= 1500, $low );
$fast = $case( 'fast_400' )[0];
check( 'a fast 400 m stays, and the runs over it', $point( $fast['pace']['points'], 400 )[1] == 57 && $point( $fast['pace']['points'], 1000 )[1] == 181.8, $fast['pace'] );
$long = $case( 'marathon' )[0];
check( 'marathon: before the stop, at 3.9 m/s', $point( $long['pace']['points'], 42195 )[1] == 10819.2, $long['pace'] );
check( 'marathon: joined, with 1600 s at 4.4 m/s', abs( $point( $long['pace']['joined'], 42195 )[1] - ( 1600 + ( 42195 - 1600 * 4.4 ) / 3.9 ) ) < 0.11 && $point( $long['pace']['joined'], 42195 )[4] == 60, $long['pace'] );
check( '3 h: 250 W, and joined with 1600 s at 290 W', $point( $long['power']['points'], 10800 )[1] == 250 && $point( $long['power']['joined'], 10800 )[1] == round( 250 + 40 * 1600 / 10800, 1 ), $long['power'] );
check( '2 h of climb at 360 m/h', $point( $long['climb_rate']['points'], 7200 )[1] == 360, $long['climb_rate'] );
$nothing = [ [], null ];
$curve = function( array $row ){ return [ $row['points'], $row['joined'] ]; };
$pod = $case( 'foot_pod_only' )[0];
check( 'a foot pod alone: its 5 min at 310 W, and no power', $point( $pod['developer_power']['points'], 300 ) == [ 300, 310, 400, 0 ] && $curve( $pod['power'] ) === $nothing, $pod['developer_power'] );
$two = $case( 'foot_pod_and_watch' )[0];
check( 'both: the watch has its own 5 min', $point( $two['power']['points'], 300 ) == [ 300, 400, 1000, 0 ], $two['power'] );
check( 'both: and the foot pod its own, joined over the pause', $point( $two['developer_power']['joined'], 300 ) == [ 300, 280, 200, 0, 100 ] && $point( $two['developer_power']['points'], 300 )[1] < 280, $two['developer_power'] );
$ride = $case( 'foot_pod_on_a_ride' );
check( 'on a ride: none, only on the run after it', $curve( $ride[0]['developer_power'] ) === $nothing && $point( $ride[0]['power']['points'], 300 )[1] == 210
    && $point( $ride[1]['developer_power']['points'], 300 )[1] == 260 && $curve( $ride[1]['power'] ) === $nothing, $ride );
check( 'no foot pod: empty, not NULL', $curve( $case( 'steady_effort' )[0]['developer_power'] ) === $nothing );

// No record at all isn't a metric that wasn't recorded
$session = [ 'sport' => 'cycling', 'start_time' => 1000, 'total_elapsed_time' => 900 ];
$points = function( array $doc ){ return array_column( ActivityEfforts::from_fit( calculated( $doc ) ), 'points', 'metric' ); };
check( 'imported without its records: NULL', $points( [ 'messages' => [ 'session' => [ $session ] ] ] ) === array_fill_keys( ActivityEfforts::METRICS, null ) );
check( 'a file that holds no record: empty', $points( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => [] ] ] ) === array_fill_keys( ActivityEfforts::METRICS, [] ) );
check( 'no session: no row', ActivityEfforts::from_fit( [] ) === [] && ActivityEfforts::from_fit( calculated( [ 'messages' => [ 'activity' => [] ], 'records' => [ 'columns' => [] ] ] ) ) === [] );
$zeros = [ 'timestamp' => range( 1000, 1900 ), 'power' => array_fill( 0, 901, 0 ) ];
check( '0 W all along: no power meter', $points( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => $zeros ] ] )['power'] === [] );
$row = ActivityEfforts::from_fit( calculated( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => [ 'power' => array_fill( 0, 901, 100 ) ] + $zeros ] ] ) )[0];
check( 'no speed: standing still is not known', $row['points'][0] === [ 5, 100, 0, null ] && $row['start_time'] === 1000 && $row['efforts_version'] === ActivityEfforts::VERSION, $row );
$back = [ 'timestamp' => [ 1000, 1100, 1090, 1110, 1130 ], 'power' => [ 9, 9, 900, 200, 200 ] ];
check( 'a clock set back: only forward', $point( $points( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => $back ] ] )['power'], 30 ) == [ 30, 200, 100, null ] );

// What isn't calculated, and what must not be stored
$made = calculated( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => $back ] ] );
check( 'fitjson has the version of ActivityEfforts', $made['efforts']['version'] === ActivityEfforts::VERSION, $made['efforts']['version'] );
$refused = function( array $change ) use ( $made ){
    try {
        ActivityEfforts::from_fit( $change + $made );
    } catch( \Exception $e ){
        return get_class( $e );
    }
    return null;
};
check( 'without its efforts: NULL', array_column( ActivityEfforts::from_fit( [ 'efforts' => null ] + $made ), 'points' ) === array_fill( 0, count( ActivityEfforts::METRICS ), null ) );
check( 'another version of the definition', $refused( [ 'efforts' => [ 'version' => 4 ] + $made['efforts'] ] ) === 'UnexpectedValueException'
    && $refused( [ 'efforts' => [ 'sessions' => $made['efforts']['sessions'] ] ] ) === 'UnexpectedValueException' );
check( 'a fitjson that does not know the option', $refused( [ 'efforts' => null, 'efforts_failed' => 'fitjson exit 1: fitjson: unknown option --efforts' ] ) === 'UnexpectedValueException' );
check( 'but one that fails on this file is NULL', $refused( [ 'efforts' => null, 'efforts_failed' => 'fitjson exit 132: ' ] ) === null );
check( 'curves of other sessions, or without a metric', $refused( [ 'efforts' => [ 'sessions' => [] ] + $made['efforts'] ] ) === 'RuntimeException'
    && $refused( [ 'efforts' => [ 'sessions' => [ [ 'power' => $made['efforts']['sessions'][0]['power'] ] ] ] + $made['efforts'] ] ) === 'RuntimeException' );

// Random activities against every window, one at a time
mt_srand( 2026 );
for( $r = 0; $r < 12; $r++ ){
    $level = [ 200, 140, 3.0, 0.1 ];
    $pauses = [];
    for( $at = mt_rand( 50, 500 ); $r % 3 && $at < 1100; $at += mt_rand( 120, 500 ) ){
        $pauses[] = [ $at, $at += mt_rand( 1, 90 ) ];
    }
    $random = invented( [ 'running', 'hiking', 'cycling' ][$r % 3], 1300, function() use ( &$level ){
        if( mt_rand( 0, 20 ) == 0 ){
            $level = [ mt_rand( 0, 5 ) ? mt_rand( 0, 500 ) : 2600, mt_rand( 0, 5 ) ? mt_rand( 90, 180 ) : mt_rand( 180, 240 ), mt_rand( 0, 4 ) ? mt_rand( 31, 60 ) / 10 : 0.0, mt_rand( -3, 6 ) / 10 ];
        }
        return $level + [ 5 => $level[1] * 13 % 600 ]; // a foot pod, which counts on the runs only
    }, function() use ( $r ){ return mt_rand( 0, 150 ) ? mt_rand( 1, $r % 2 ? 1 : 8 ) : mt_rand( 20, 50 ); }, $pauses );
    foreach( [ 'power', 'heart_rate', 'distance' ] as $c ){ // values missing here and there
        for( $n = 0; $n < 15; $n++ ){
            $random['columns'][$c][mt_rand( 1, count( $random['columns'][$c] ) - 1 )] = null;
        }
    }
    if( $r % 3 == 1 ){
        unset( $random['columns']['speed'], $random['columns']['distance'] ); // up and down counts as moving on a hike: not in the reference
    }
    $got = efforts( $random )[0];
    $expected = reference_curves( $random['sessions'][0], $random['columns'], $random['events'], true );
    foreach( $expected as $metric => $curve ){
        foreach( $curve as $kind => $wanted ){
            check( "random $r: $metric $kind", same( $got[$metric][$kind], $wanted ), [ 'got' => $got[$metric][$kind], 'expected' => $wanted ] );
        }
    }
}

// The same with vehicles, on foot. Standing still isn't compared: up and down counts as moving, not in the reference
for( $r = 0; $r < 18; $r++ ){
    $foot = [ 2.0, 0.1 ];
    $trip = 0;
    $pauses = $r % 2 ? [ [ $at = mt_rand( 100, 1200 ), $at + mt_rand( 5, 90 ) ] ] : [];
    $random = invented( [ 'running', 'hiking', 'walking' ][$r % 3], 1700, function() use ( &$foot, &$trip ){
        if( mt_rand( 0, $trip ? 60 : 250 ) == 0 ){
            $trip = $trip ? 0 : 1;
        }
        if( mt_rand( 0, 25 ) == 0 ){
            $foot = [ $trip ? mt_rand( 20, 160 ) / 10 : mt_rand( 5, 45 ) / 10, mt_rand( 0, 6 ) ? mt_rand( -3, 6 ) / 10 : mt_rand( 7, 25 ) / 10 ];
        }
        return [ null, 120, mt_rand( 0, 300 ) ? $foot[0] : 60.0, $foot[1] ];
    }, function() use ( $r ){ return mt_rand( 0, 150 ) ? mt_rand( 1, $r % 2 ? 1 : 8 ) : mt_rand( 20, 50 ); }, $pauses );
    for( $n = 0; $n < 10; $n++ ){
        $random['columns']['distance'][mt_rand( 1, count( $random['columns']['distance'] ) - 1 )] = null;
    }
    $got = efforts( $random )[0];
    $moves = function( ?array $points ){ return $points === null ? null : array_map( function( $p ){ $p[3] = null; return $p; }, $points ); };
    foreach( reference_curves( $random['sessions'][0], $random['columns'], $random['events'], true ) as $metric => $curve ){
        foreach( $curve as $kind => $wanted ){
            check( "vehicle $r: $metric $kind", same( $moves( $got[$metric][$kind] ), $moves( $wanted ) ), [ 'got' => $got[$metric][$kind], 'expected' => $wanted ] );
        }
    }
}

printf( "%d checks, %d failures\n", $checks, $failures );
exit( $failures > 0 ? 1 : 0 );
