<?php
/*
 * Unit tests of ActivityEfforts (api/lib/ActivityEfforts.php): the shared cases of setup/efforts_cases/, and random
 * activities against the slow calculation of efforts_reference.php. No database, no fitjson binary.
 *
 *   php setup/test_activity_efforts.php      exit 0 when every check passes
 *
 * Also run by `test.py full`.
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

/** session index => metric => row */
function efforts( array $case ) : array {
    $rows = [];
    foreach( ActivityEfforts::from_fit( [ 'messages' => [ 'session' => $case['sessions'], 'event' => $case['events'] ], 'records' => [ 'columns' => $case['columns'] ] ] ) as $row ){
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
check( 'the shared cases are there', count( $files ) == 12, count( $files ) );
foreach( $files as $file ){
    $case = json_decode( file_get_contents( $file ), true );
    $rows = efforts( $case );
    check( basename( $file ) . ': one row per session and metric', count( $rows ) == count( $case['expected'] ) && count( $rows[0] ) == 4 );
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

// No record at all isn't a metric that wasn't recorded
$session = [ 'sport' => 'cycling', 'start_time' => 1000, 'total_elapsed_time' => 900 ];
$points = function( array $doc ){ return array_column( ActivityEfforts::from_fit( $doc ), 'points', 'metric' ); };
check( 'imported without its records: NULL', $points( [ 'messages' => [ 'session' => [ $session ] ] ] ) === array_fill_keys( ActivityEfforts::METRICS, null ) );
check( 'a file that holds no record: empty', $points( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => [] ] ] ) === array_fill_keys( ActivityEfforts::METRICS, [] ) );
check( 'no session: no row', ActivityEfforts::from_fit( [] ) === [] );
$zeros = [ 'timestamp' => range( 1000, 1900 ), 'power' => array_fill( 0, 901, 0 ) ];
check( '0 W all along: no power meter', $points( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => $zeros ] ] )['power'] === [] );
$row = ActivityEfforts::from_fit( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => [ 'power' => array_fill( 0, 901, 100 ) ] + $zeros ] ] )[0];
check( 'no speed: standing still is not known', $row['points'][0] === [ 5, 100, 0, null ] && $row['start_time'] === 1000 && $row['efforts_version'] === ActivityEfforts::VERSION, $row );
$back = [ 'timestamp' => [ 1000, 1100, 1090, 1110, 1130 ], 'power' => [ 9, 9, 900, 200, 200 ] ];
check( 'a clock set back: only forward', $point( $points( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => $back ] ] )['power'], 30 ) == [ 30, 200, 100, null ] );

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
            $level = [ mt_rand( 0, 5 ) ? mt_rand( 0, 500 ) : 2600, mt_rand( 90, 180 ), mt_rand( 0, 4 ) ? mt_rand( 31, 60 ) / 10 : 0.0, mt_rand( -3, 6 ) / 10 ];
        }
        return $level;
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

printf( "%d checks, %d failures\n", $checks, $failures );
exit( $failures > 0 ? 1 : 0 );
