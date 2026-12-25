<?php
/*
 * Unit tests of ActivityTrack (api/lib/ActivityTrack.php): the shared cases of setup/track_cases/ and random
 * activities, against a plain sum over every record written here. No database, no fitjson binary.
 *
 *   php setup/test_activity_track.php      exit 0 when every check passes
 *
 * Also run by `test.py full`. The passes over the same cases are checked by mcp_server/tests/test_sections.py.
 */

if( php_sapi_name() != 'cli' ){
    exit( 1 );
}
include_once( __DIR__ . '/track_cases.php' );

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

function doc( array $input ) : array {
    return [ 'messages' => [ 'session' => $input['sessions'], 'event' => $input['events'] ], 'records' => [ 'columns' => $input['columns'] ] ];
}

/**
 * What every point must hold, from every record of the session, by the plain definition: a record stands for the
 * time since the one before, without the pauses, up to 30 s; moving is the timer's time for a run, at least
 * 0.5 m/s on a bike. Returns the problems found.
 */
function problems( array $input, int $index, array $points ) : array {
    $session = $input['sessions'][$index];
    $c = $input['columns'];
    $start = $session['start_time'];
    $end = count( $input['sessions'] ) == 1 ? INF : $start + $session['total_elapsed_time'];
    $pauses = [];
    $stopped = null;
    foreach( $input['events'] as $e ){
        if( $e['event_type'] == 'stop_all' ){
            $stopped = $e['timestamp'];
        }else if( $stopped !== null ){
            $pauses[] = [ $stopped, $e['timestamp'] ];
            $stopped = null;
        }
    }
    $sum = [ 'moving_s' => 0, 'hr' => 0, 'hr_s' => 0, 'power' => 0, 'power_s' => 0 ];
    $expected = [];
    $positions = [];
    $before = null;
    $has_power = max( array_map( 'floatval', array_filter( $c['power'] ?? [], 'is_numeric' ) ) ?: [ 0 ] ) > 0;
    foreach( $c['timestamp'] as $i => $t ){
        if( $t < $start || $t >= $end ){
            continue;
        }
        $step = $before === null ? 0 : $t - $before;
        foreach( $pauses as [ $from, $to ] ){
            $step -= max( 0, min( $t, $to ) - max( $before ?? $t, $from ) );
        }
        $weight = min( $step, 30 );
        if( ( $c['heart_rate'][$i] ?? null ) !== null ){
            $sum['hr'] += $c['heart_rate'][$i] * $weight;
            $sum['hr_s'] += $weight;
        }
        if( $has_power && ( $c['power'][$i] ?? null ) !== null ){
            $sum['power'] += $c['power'][$i] * $weight;
            $sum['power_s'] += $weight;
        }
        if( $session['sport'] == 'running' || ( $c['enhanced_speed'][$i] ?? 0 ) >= 0.5 ){
            $sum['moving_s'] += $step;
        }
        $before = $t;
        if( $c['position_lat'][$i] !== null ){
            $expected[$t - $start] = $sum + [ 'lat' => $c['position_lat'][$i], 'lon' => $c['position_long'][$i], 'distance_m' => $c['distance'][$i] ];
            $positions[] = [ $t - $start, $c['position_lat'][$i], $c['position_long'][$i] ];
        }
    }
    $found = [];
    // Half a step of each (ActivityTrack::FIELDS)
    $tolerance = [ 'lat' => 5.1e-6, 'lon' => 5.1e-6, 'distance_m' => 0.51, 'moving_s' => 0.51, 'hr' => 5.1, 'hr_s' => 0.51, 'power' => 5.1, 'power_s' => 0.51 ];
    foreach( $points as $k => $p ){
        $e = $expected[$p['offset_s']] ?? null;
        if( $e === null ){
            $found[] = "point $k at {$p['offset_s']} s is no record with a position";
            continue;
        }
        foreach( $tolerance as $field => $within ){
            if( abs( $p[$field] - $e[$field] ) > $within ){
                $found[] = sprintf( 'point %d %s: %s, not %s', $k, $field, $p[$field], $e[$field] );
            }
        }
        // Closer than the spacing only at a turn, and never closer than a turn
        $next = $points[$k+1] ?? null;
        if( $next !== null && $next['piece'] == $p['piece'] && $k + 2 < count( $points ) && $points[$k+2]['piece'] == $p['piece']
            && ActivityTrack::metres( $p['lat'], $p['lon'], $next['lat'], $next['lon'] ) < ActivityTrack::TURN_M ){
            $found[] = sprintf( 'point %d: the next one is %.1f m away, closer than a turn', $k, ActivityTrack::metres( $p['lat'], $p['lon'], $next['lat'], $next['lon'] ) );
        }
        if( $next !== null ){
            $hole = false;
            foreach( $positions as $j => [ $t ] ){
                $hole = $hole || ( $j && $t > $p['offset_s'] && $t <= $next['offset_s'] && $t - $positions[$j-1][0] > 30 );
            }
            if( ( $next['piece'] != $p['piece'] ) != $hole ){
                $found[] = "point $k: a new piece without a hole in the positions, or a hole without one";
            }
        }
    }
    // Every position is near the track, and the first and the last are on it
    foreach( $positions as [ $t, $lat, $lon ] ){
        $closest = min( array_map( function( $p ) use ( $lat, $lon ){ return ActivityTrack::metres( $lat, $lon, $p['lat'], $p['lon'] ); }, $points ) ?: [ INF ] );
        if( $closest >= ActivityTrack::SPACING_M + 1.5 ){ // positions are stored to 1.1 m
            $found[] = "the position at $t s is $closest m from the track";
        }
    }
    if( $positions && ( $points[0]['offset_s'] != $positions[0][0] || end( $points )['offset_s'] != end( $positions )[0] ) ){
        $found[] = 'the track does not start and end with the positions';
    }
    if( count( $positions ) == 0 && count( $points ) ){
        $found[] = 'points without a position';
    }
    return $found;
}

$files = glob( __DIR__ . '/track_cases/*.json' );
check( 'the shared cases are there', count( $files ) == 6, count( $files ) );
$generated = track_cases();
foreach( $files as $file ){
    $name = basename( $file, '.json' );
    $case = json_decode( file_get_contents( $file ), true );
    check( "$name: written by this version", ( $case['version'] ?? null ) === ActivityTrack::VERSION && isset( $generated[$name] ) && $generated[$name]['input'] == $case['input'],
           'php setup/track_cases.php --write' );
    check( "$name: the stored tracks are what is calculated now", stored_tracks( $case['input'] ) == $case['tracks'], 'a change needs a new VERSION and --write' );
    $rows = ActivityTrack::from_fit( doc( $case['input'] ) );
    check( "$name: one row per session", count( $rows ) == count( $case['input']['sessions'] ) );
    foreach( $rows as $row ){
        $points = ActivityTrack::decode( $row['points'] );
        check( "$name {$row['session_index']}: decoded as calculated", $points == ActivityTrack::session_points( $case['input']['sessions'][$row['session_index']], $case['input']['columns'], $case['input']['events'], count( $rows ) == 1 ) );
        check( "$name {$row['session_index']}: count and box", $row['point_count'] === count( $points ) && ( $points ? $row['min_lat'] == min( array_column( $points, 'lat' ) ) && $row['max_lon'] == max( array_column( $points, 'lon' ) ) : $row['min_lat'] === null && $row['points'] === '' ) );
        $found = problems( $case['input'], $row['session_index'], $points );
        check( "$name {$row['session_index']}: every point against every record", ! $found, array_slice( $found, 0, 5 ) );
    }
}

// What each case is about
$tracks = [];
foreach( $generated as $name => $case ){
    $tracks[$name] = array_map( function( $row ){ return ActivityTrack::decode( $row['points'] ); }, ActivityTrack::from_fit( doc( $case['input'] ) ) );
}
$pieces = function( array $points ){ return count( array_unique( array_column( $points, 'piece' ) ) ); };
check( 'a hole of 60 s in the positions: a new piece', $pieces( $tracks['loop_with_hole'][0] ) == 2 );
check( 'a pause of 25 s: no hole', $pieces( $tracks['hill_repeats'][0] ) == 1 );
$top = max( array_column( $tracks['hill_repeats'][0], 'lat' ) );
check( 'the top of a U-turn is kept, or a point closer to it than a turn', abs( ( $top - 10.5 ) * DEGREE_M - 600 ) < ActivityTrack::TURN_M, ( $top - 10.5 ) * DEGREE_M );
$hill = end( $tracks['hill_repeats'][0] );
check( 'standing still is not moving, pauses are neither', $hill['moving_s'] == 3 * 260 && $hill['offset_s'] == 3 * 290 + 25, $hill );
check( 'heart rate and power: totals of every second', $hill['hr_s'] == 3 * 290 && $hill['power_s'] == 3 * 290
       && $hill['hr'] == 200 * ( 151 + 152 + 153 ) + 3 * 60 * 130 + 3 * 30 * 110 && $hill['power'] == 3 * ( 200 * 250 + 60 * 20 ), $hill );
check( 'a run: moving is the timer', end( $tracks['loop_with_hole'][0] )['moving_s'] == end( $tracks['loop_with_hole'][0] )['offset_s'] );
check( 'no power meter: no seconds with power', end( $tracks['detour'][0] )['power_s'] == 0 && end( $tracks['detour'][0] )['hr_s'] > 0 );
check( 'multisport: one track per session, each from its own start', count( $tracks['multisport'] ) == 2 && $tracks['multisport'][1][0]['offset_s'] == 0
       && $tracks['multisport'][1][0]['hr'] == 0 && abs( end( $tracks['multisport'][0] )['lat'] - $tracks['multisport'][1][0]['lat'] ) < 1e-4 );
$m = $tracks['meridian'][0];
check( 'across the meridian: longitudes on both sides, no jump in the distance', min( array_column( $m, 'lon' ) ) < -179.99 && max( array_column( $m, 'lon' ) ) > 179.99
       && max( array_map( function( $k ) use ( $m ){ return $m[$k+1]['distance_m'] - $m[$k]['distance_m']; }, range( 0, count( $m ) - 2 ) ) ) < 40 );
check( 'indoor: a row without points, not a missing one', $tracks['indoor'] === [ [] ] );

// Without its records nothing is known, also for a session without a start
$rows = ActivityTrack::from_fit( [ 'messages' => [ 'session' => [ [ 'sport' => 'running', 'start_time' => 1 ], [ 'sport' => 'cycling' ] ] ] ] );
check( 'without records: NULL, not no position', count( $rows ) == 2 && $rows[0]['points'] === null && $rows[0]['point_count'] === null && $rows[1]['start_time'] === null );
$rows = ActivityTrack::from_fit( [ 'messages' => [ 'session' => [ [ 'sport' => 'running' ] ] ], 'records' => [ 'columns' => [ 'timestamp' => [ 1, 2 ] ] ] ] );
check( 'records without a position: no point', $rows[0]['point_count'] === 0 && $rows[0]['points'] === '' );
check( 'damaged binary: NULL, never a wrong track', ActivityTrack::decode( 'not zlib' ) === null && ActivityTrack::decode( gzcompress( pack( 'V', 3 ) ) ) === null
       && ActivityTrack::decode( '' ) === [] && ActivityTrack::decode( null ) === null );
check( 'an odd value in a position is left out', count( ActivityTrack::session_points( [ 'sport' => 'running', 'start_time' => 0 ], [ 'timestamp' => [ 0, 1, 2 ], 'position_lat' => [ 10.0, 'x', 0 ], 'position_long' => [ 20.0, 20.0, 0 ] ], [], true ) ) == 1 );

// Random activities: walking, riding, standing, pauses, holes in the positions and in the heart rate, smart recording
mt_srand( 86 );
for( $n = 0; $n < 40; $n++ ){
    $r = new Recording( mt_rand( -600, 600 ) / 10, mt_rand( -1790, 1790 ) / 10, mt_rand( 0, 1 ) == 1 );
    $r->session( mt_rand( 0, 1 ) ? 'running' : 'cycling' );
    for( $part = 0; $part < 12; $part++ ){
        $kind = mt_rand( 0, 9 );
        $speed = mt_rand( 5, 120 ) / 10;
        $angle = mt_rand( 0, 628 ) / 100;
        $hr = mt_rand( 0, 5 ) ? mt_rand( 90, 190 ) : null;
        if( $kind == 0 ){
            $r->pause( mt_rand( 5, 200 ) );
        }else if( $kind == 1 ){
            $r->stand( mt_rand( 5, 60 ), $hr );
        }else{
            $r->go( $speed * sin( $angle ), $speed * cos( $angle ), mt_rand( 10, 200 ), $hr, mt_rand( 0, 400 ), $kind != 2 );
        }
    }
    $input = $r->done();
    if( $n % 3 == 0 ){ // a record every few seconds, as smart recording writes them
        $keep = array_keys( array_filter( $input['columns']['timestamp'], function( $t ){ return mt_rand( 0, 3 ) == 0; } ) );
        $keep = array_values( array_unique( array_merge( [ 0 ], $keep ) ) );
        foreach( $input['columns'] as $name => $column ){
            $input['columns'][$name] = array_map( function( $i ) use ( $column ){ return $column[$i]; }, $keep );
        }
    }
    $points = ActivityTrack::decode( ActivityTrack::from_fit( doc( $input ) )[0]['points'] );
    $found = problems( $input, 0, $points );
    check( "random activity $n against every record", ! $found, array_slice( $found, 0, 5 ) );
}

printf( "%d checks, %d failures\n", $checks, $failures );
exit( $failures ? 1 : 0 );
