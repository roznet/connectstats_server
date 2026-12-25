<?php
/*
 * Tests of ActivityTracks, the light track of an activity. No database, no fitjson:
 *   php setup/test_activity_tracks.php            exits non-zero on failure
 *   php setup/test_activity_tracks.php --write    puts the track in setup/tracks_cases/*.json (setup/tracks_reference.py runs it)
 *
 * The cases are shared with the reader in mcp_server/tests/test_tracks.py, which finds the passes in these tracks.
 */

include_once( __DIR__ . '/../api/lib/ActivityMetrics.php' );
include_once( __DIR__ . '/../api/lib/ActivityEfforts.php' );
include_once( __DIR__ . '/../api/lib/ActivityTracks.php' );

function tracks( array $case ) : array {
    return ActivityTracks::from_fit( [ 'messages' => [ 'session' => $case['sessions'], 'event' => $case['events'] ], 'records' => [ 'columns' => $case['columns'] ] ] );
}
/** As in a case file: the bytes in base64, and the box */
function stored( array $row ) : array {
    return [ 'points' => base64_encode( $row['points'] ), 'box' => $row['points'] === '' ? null : [ $row['min_lat'], $row['max_lat'], $row['min_lon'], $row['max_lon'] ] ];
}

$files = glob( __DIR__ . '/tracks_cases/*.json' );
if( ( $argv[1] ?? '' ) === '--write' ){
    foreach( $files as $file ){
        $text = file_get_contents( $file );
        $case = json_decode( $text, true );
        $text = preg_replace( '/(,\n "tracks": .*)?\n}\n$/', '', $text );
        file_put_contents( $file, $text . ",\n \"tracks\": " . json_encode( array_map( 'stored', tracks( $case ) ), JSON_UNESCAPED_SLASHES ) . "\n}\n" );
    }
    exit( 0 );
}

$checks = 0;
$failures = 0;
function check( string $label, bool $ok, $detail = '' ){
    global $checks, $failures;
    $checks += 1;
    if( ! $ok ){
        $failures += 1;
        printf( "FAIL %s %s\n", $label, is_string( $detail ) ? $detail : json_encode( $detail ) );
    }
}

/** How far each record is from the line at its time, the most, in metres. Records in a hole don't count. */
function furthest( array $case, int $index, array $nodes ) : float {
    $session = $case['sessions'][$index];
    $end = count( $case['sessions'] ) == 1 ? INF : $session['start_time'] + $session['total_elapsed_time'];
    $most = 0;
    $n = 0;
    foreach( $case['columns']['timestamp'] as $i => $at ){
        $lat = $case['columns']['position_lat'][$i];
        $t = $at - $session['start_time'];
        if( $lat === null || $t < $nodes[0]['t'] || $at >= $end ){
            continue;
        }
        while( $n < count( $nodes ) - 2 && $nodes[$n+1]['t'] < $t ){
            $n += 1;
        }
        [ $a, $b ] = [ $nodes[$n], $nodes[$n+1] ];
        $part = ( $t - $a['t'] ) / ( $b['t'] - $a['t'] );
        $lon = $case['columns']['position_long'][$i] - ( $a['lon'] + ( $b['lon'] - $a['lon'] ) * $part ) / 1e5;
        $lon -= 360 * round( $lon / 360 );
        $most = max( $most, hypot( ( $lat - ( $a['lat'] + ( $b['lat'] - $a['lat'] ) * $part ) / 1e5 ) * 111195, $lon * 111195 * cos( deg2rad( $lat ) ) ) );
    }
    return $most;
}

check( 'the shared cases are there', count( $files ) == 11, count( $files ) );
foreach( $files as $file ){
    $name = basename( $file );
    $case = json_decode( file_get_contents( $file ), true );
    $rows = tracks( $case );
    check( "$name: a row per session", array_column( $rows, 'session_index' ) === array_keys( $case['sessions'] ) );
    foreach( $rows as $i => $row ){
        $wanted = $case['tracks'][$i];
        $unzip = function( $s ){ return $s === '' ? '' : gzuncompress( $s ); };
        check( "$name: the same track as in the file", $unzip( $row['points'] ) === $unzip( base64_decode( $wanted['points'] ) ) && stored( $row )['box'] == $wanted['box'] );
        if( $row['points'] === '' ){
            check( "$name: no position", $name == 'no_position.json' && $row['min_lat'] === null );
            continue;
        }
        $nodes = ActivityTracks::session_track( $case['sessions'][$i], $case['columns'], $case['events'], count( $rows ) == 1 )['nodes'];
        $most = furthest( $case, $i, $nodes );
        check( "$name: no record is far from the line at its time", $most > 0 && $most < 5 * sqrt( 2 ) + 1, $most );
        $km = ( end( $nodes )['distance'] - $nodes[0]['distance'] ) / 1000;
        check( "$name: about a point every 25 m", count( $nodes ) < 60 * $km && ( $name == 'irregular_recording.json' || count( $nodes ) > 25 * $km || $name == 'tunnel.json' ), [ count( $nodes ), $km ] );
    }
}

/** A ride east from 10° N, 20° E: $at( second ) gives [metres east, metres north] or NULL without a position */
function ride( int $seconds, callable $at, array $more = [], array $session = [], array $events = [] ) : array {
    $columns = [ 'timestamp' => [], 'position_lat' => [], 'position_long' => [] ];
    for( $t = 0; $t <= $seconds; $t++ ){
        $p = $at( $t );
        $columns['timestamp'][] = 1000 + $t;
        $columns['position_lat'][] = $p === null ? null : 10 + $p[1] / 111195;
        $columns['position_long'][] = $p === null ? null : 20 + $p[0] / 111195 / cos( deg2rad( 10 ) );
    }
    return [ 'sessions' => [ $session + [ 'sport' => 'cycling', 'start_time' => 1000 ] ], 'events' => $events, 'columns' => $columns + $more ];
}
$track = function( array $case ){ return ActivityTracks::session_track( $case['sessions'][0], $case['columns'], $case['events'], true ); };
$column = function( array $track, string $c ){ return array_column( $track['nodes'], $c ); };

$east = function( $t ){ return [ 5 * $t, 0 ]; };
$got = $track( ride( 100, $east ) );
$times = $column( $got, 't' );
check( 'a point every 25 or 30 m, the first and the last record included', $times[0] == 0 && end( $times ) == 100 && count( $times ) >= 18 && count( $times ) <= 21, $times );
check( 'no distance recorded: along the line', abs( end( $got['nodes'] )['distance'] - 500 ) <= 2 && $got['flags'] == 0, end( $got['nodes'] ) );
check( 'a distance of 0 all along is none', abs( end( $track( ride( 100, $east, [ 'distance' => array_fill( 0, 101, 0 ) ] ) )['nodes'] )['distance'] - 500 ) <= 2 );
$got = $track( ride( 40, function( $t ){ return $t <= 20 ? [ 5 * $t, 0 ] : [ 100, 5 * ( $t - 20 ) ]; } ) );
check( 'a corner stays', in_array( 20, $column( $got, 't' ) ), $column( $got, 't' ) );
$got = $track( ride( 400, function( $t ){ return [ $t <= 22 ? 5 * $t : max( 110, 5 * ( $t - 300 ) ), 0 ]; } ) );
$times = $column( $got, 't' );
$around = array_values( array_filter( $times, function( $t ){ return $t >= 20 && $t <= 330; } ) );
check( 'a stop of 300 s: both ends are there', count( array_filter( $around, function( $t ){ return $t >= 20 && $t <= 26; } ) ) > 0 && count( array_filter( $around, function( $t ){ return $t >= 318 && $t <= 324; } ) ) > 0 && count( $around ) <= 6, $around );

// Totals: what the records say, whatever is between two points
$hr = array_map( function( $t ){ return $t < 30 ? null : ( $t == 50 ? 0 : 100 + $t ); }, range( 0, 100 ) );
$power = array_map( function( $t ){ return $t == 60 ? 3000 : 200; }, range( 0, 100 ) );
$got = $track( ride( 100, $east, [ 'heart_rate' => $hr, 'power' => $power, 'distance' => range( 0, 500, 5 ) ] ) );
$last = end( $got['nodes'] );
$valid = array_filter( $hr );
check( 'a missing heart rate, or 0, is not counted as 0', $last['hr_s'] == count( $valid ) && $last['hr'] == array_sum( $valid ) && $got['flags'] == 7, $last );
check( 'a power that is a sensor error neither', $last['power_s'] == 99 && $last['power'] == 99 * 200, $last );
check( '0 W all along: no power meter', $track( ride( 100, $east, [ 'power' => array_fill( 0, 101, 0 ) ] ) )['flags'] == 0 );
$stop = [ [ 'event' => 'timer', 'event_type' => 'stop_all', 'timestamp' => 1040 ], [ 'event' => 'timer', 'event_type' => 'start', 'timestamp' => 1060 ] ];
$got = end( $track( ride( 100, $east, [ 'distance' => range( 0, 500, 5 ) ], [ 'sport' => 'running' ], $stop ) )['nodes'] );
check( 'a run: the timer is the time in movement', $got['t'] == 100 && $got['active'] == 80 && $got['moving'] == 80, $got );
check( 'a sport without a rule: not known', $track( ride( 100, $east, [ 'distance' => range( 0, 500, 5 ) ], [ 'sport' => 'rowing' ] ) )['flags'] == 0 );
check( 'a distance missing at times: in between', $track( ride( 4, function( $t ){ return [ 30 * $t, 0 ]; }, [ 'distance' => [ null, 30, null, 90, null ] ] ) )['nodes'][2]['distance'] == 60 );

// Holes
$holes = function( callable $at, int $seconds = 200 ) use ( $track, $column ){ return array_sum( $column( $track( ride( $seconds, $at ) ), 'hole' ) ); };
check( 'no position for 60 s: no line', $holes( function( $t ){ return $t > 50 && $t < 110 ? null : [ 5 * $t, 0 ]; } ) == 1 );
check( 'for 10 s: a line', $holes( function( $t ){ return $t > 50 && $t < 60 ? null : [ 5 * $t, 0 ]; } ) == 0 );
check( 'for 60 s without going anywhere: a line', $holes( function( $t ){ return $t > 50 && $t < 110 ? null : [ $t < 80 ? 5 * min( $t, 50 ) : 5 * ( $t - 60 ), 0 ]; } ) == 0 );
check( 'the GPS jumps 2 km and back: no line there', $holes( function( $t ){ return [ 5 * $t, $t == 70 ? 2000 : 0 ]; } ) == 2 );

// What isn't there
$session = [ 'sport' => 'cycling', 'start_time' => 1000 ];
$row = function( array $doc ){ return ActivityTracks::from_fit( $doc )[0]; };
$none = $row( [ 'messages' => [ 'session' => [ $session ] ] ] );
check( 'imported without its records: NULL', $none['points'] === null && $none['min_lat'] === null && $none['tracks_version'] === ActivityTracks::VERSION && $none['start_time'] === 1000, $none );
check( 'a file that holds no record: no position, not NULL', $row( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => [] ] ] )['points'] === '' );
check( 'positions at 0, 0 are not set', $row( [ 'messages' => [ 'session' => [ $session ] ], 'records' => [ 'columns' => [ 'timestamp' => [ 1000, 1001 ], 'position_lat' => [ 0, 0 ], 'position_long' => [ 0, 0 ] ] ] ] )['points'] === '' );
check( 'no session: no row', ActivityTracks::from_fit( [] ) === [] );
$west = ride( 100, function( $t ){ return [ -5 * $t, 0 ]; } );
$west['columns']['position_long'] = array_map( function( $l ){ $l -= 200 - 0.001; return $l < -180 ? $l + 360 : $l; }, $west['columns']['position_long'] );
$box = tracks( $west )[0];
check( 'over the 180° meridian to the west: a box that goes on past 180', $box['min_lon'] > 179.99 && $box['max_lon'] > 180 && $box['max_lon'] - $box['min_lon'] < 0.01, $box );

// Ten hours standing in a waving GPS, in a time that doesn't grow with the square of it
mt_srand( 86 );
$long = ride( 36000, function( $t ){ return [ mt_rand( -20, 20 ) / 10, mt_rand( -20, 20 ) / 10 ]; } );
$s = microtime( true );
$n = count( $track( $long )['nodes'] );
check( 'ten hours in one place: a few points', $n < 50 && microtime( true ) - $s < 5, [ $n, microtime( true ) - $s ] );

printf( "%d checks, %d failures\n", $checks, $failures );
exit( $failures > 0 ? 1 : 0 );
