<?php
/*
 * The shared cases of the tracks (api/lib/ActivityTrack.php): invented activities in invented places, each with the
 * records of a `fitjson activity` document, the track stored for each session, and questions with their number of
 * passes worked out by hand. setup/test_activity_track.php and the MCP's tests (mcp_server/tests/test_sections.py) read them.
 *
 *   php setup/track_cases.php --write     make setup/track_cases/*.json again, after a new ActivityTrack::VERSION
 */

if( php_sapi_name() != 'cli' ){
    exit( 1 );
}
include_once( __DIR__ . '/../api/lib/ActivityMetrics.php' );
include_once( __DIR__ . '/../api/lib/ActivityTrack.php' );

const DEGREE_M = ActivityTrack::EARTH_M * M_PI / 180;

/** An activity recorded second by second, as it goes */
class Recording {
    public $columns = [ 'timestamp' => [], 'position_lat' => [], 'position_long' => [], 'distance' => [], 'enhanced_speed' => [], 'heart_rate' => [], 'power' => [] ];
    public $events = [];
    public $sessions = [];
    private $t;
    private $distance = 0.0;
    private $power;

    function __construct( public float $lat, public float $lon, bool $power = true, int $start = 1700000000 ){
        $this->t = $start;
        $this->power = $power;
        $this->events[] = [ 'event' => 'timer', 'event_type' => 'start', 'timestamp' => $start ];
    }

    /** A session starts with a record, a second after the last one of the session before */
    function session( string $sport, string $sub_sport = 'generic', bool $gps = true ) : Recording {
        if( $this->sessions ){
            $this->t += 1;
            $last = count( $this->sessions ) - 1;
            $this->sessions[$last]['total_elapsed_time'] = $this->t - $this->sessions[$last]['start_time'];
        }
        $this->sessions[] = [ 'sport' => $sport, 'sub_sport' => $sub_sport, 'start_time' => $this->t ];
        $this->record( 0, null, null, $gps );
        return $this;
    }

    /** $seconds at this speed east and north, in m/s. $gps false: positions lost, as in a tunnel */
    function go( float $east, float $north, int $seconds, ?int $hr, ?int $power, bool $gps = true ) : Recording {
        for( $s = 0; $s < $seconds; $s++ ){
            $this->t += 1;
            $this->lat += $north / DEGREE_M;
            $this->lon += $east / ( DEGREE_M * cos( deg2rad( $this->lat ) ) );
            $this->lon = fmod( $this->lon + 540, 360 ) - 180;
            $this->distance += sqrt( $east * $east + $north * $north );
            $this->record( sqrt( $east * $east + $north * $north ), $hr, $power, $gps );
        }
        return $this;
    }

    /** Round a circle of this radius, starting at its south and going anticlockwise */
    function round( float $radius, float $speed, int $seconds, int $hr, ?array $no_gps = null ) : Recording {
        $angle = 0.0;
        for( $s = 0; $s < $seconds; $s++ ){
            $step = $speed / $radius;
            $east = $radius * ( cos( $angle + $step - M_PI / 2 ) - cos( $angle - M_PI / 2 ) );
            $north = $radius * ( sin( $angle + $step - M_PI / 2 ) - sin( $angle - M_PI / 2 ) );
            $angle += $step;
            $this->go( $east, $north, 1, $hr, null, $no_gps === null || $s < $no_gps[0] || $s >= $no_gps[1] );
        }
        return $this;
    }

    function stand( int $seconds, ?int $hr ) : Recording {
        return $this->go( 0, 0, $seconds, $hr, $this->power ? 0 : null );
    }

    /** The timer stopped: nothing recorded */
    function pause( int $seconds ) : Recording {
        $this->events[] = [ 'event' => 'timer', 'event_type' => 'stop_all', 'timestamp' => $this->t ];
        $this->t += $seconds;
        $this->events[] = [ 'event' => 'timer', 'event_type' => 'start', 'timestamp' => $this->t ];
        return $this;
    }

    private function record( float $speed, ?int $hr, ?int $power, bool $gps ){
        $this->columns['timestamp'][] = $this->t;
        $this->columns['position_lat'][] = $gps ? round( $this->lat, 7 ) : null;
        $this->columns['position_long'][] = $gps ? round( $this->lon, 7 ) : null;
        $this->columns['distance'][] = round( $this->distance, 2 );
        $this->columns['enhanced_speed'][] = round( $speed, 3 );
        $this->columns['heart_rate'][] = $hr;
        $this->columns['power'][] = $this->power ? $power : null;
    }

    /** Moved $metres east and north of where it is, without recording */
    function at( float $east, float $north ) : array {
        $lat = $this->lat + $north / DEGREE_M;
        return [ round( $lat, 7 ), round( fmod( $this->lon + $east / ( DEGREE_M * cos( deg2rad( $lat ) ) ) + 540, 360 ) - 180, 7 ) ];
    }

    function done() : array {
        $last = count( $this->sessions ) - 1;
        $this->sessions[$last]['total_elapsed_time'] = $this->t - $this->sessions[$last]['start_time'];
        $this->events[] = [ 'event' => 'timer', 'event_type' => 'stop_all', 'timestamp' => $this->t ];
        if( ! $this->power ){
            unset( $this->columns['power'] );
        }
        return [ 'sessions' => $this->sessions, 'events' => $this->events, 'columns' => $this->columns ];
    }
}

/** about, input, and the questions: points as [lat, lon], with the number of passes they have */
function track_cases() : array {
    $cases = [];

    $r = new Recording( 10.5, 20.25 );
    $bottom = $r->at( 0, 50 );
    $middle = $r->at( 0, 300 );
    $top = $r->at( 0, 550 );
    $beside = $r->at( 45, 300 );
    $r->session( 'cycling', 'road' );
    foreach( [ 1, 2, 3 ] as $n ){
        if( $n == 2 ){ // a pause inside a pass
            $r->go( 0, 3, 100, 150 + $n, 250 )->pause( 25 )->go( 0, 3, 100, 150 + $n, 250 );
        }else{
            $r->go( 0, 3, 200, 150 + $n, 250 );
        }
        $r->go( 0, -10, 60, 130, 20 )->stand( 30, 110 );
    }
    $cases['hill_repeats'] = [
        'about' => 'Three times up a 600 m road at 3 m/s and down at 10 m/s, standing 30 s at the bottom each time, a pause of 25 s on the second climb',
        'input' => $r->done(),
        'questions' => [
            [ 'about' => 'halfway up: up and down three times', 'points' => [ $middle ], 'passes' => 6 ],
            [ 'about' => 'the climb', 'points' => [ $bottom, $top ], 'passes' => 3 ],
            [ 'about' => 'the descent', 'points' => [ $top, $bottom ], 'passes' => 3 ],
            [ 'about' => 'a parallel road 45 m away', 'points' => [ $beside ], 'passes' => 0 ],
        ],
    ];

    $r = new Recording( 10.52, 20.25, false );
    $start = $r->at( 0, 0 );
    $east = $r->at( 160, 160 );
    $north = $r->at( 0, 320 );
    $r->session( 'running' );
    $lap = intval( round( 2 * M_PI * 160 / 3 ) );
    $r->round( 160, 3, $lap, 150 )->round( 160, 3, $lap, 160, [ 60, 120 ] );
    $cases['loop_with_hole'] = [
        'about' => 'Twice round a loop of 1 km that starts and ends at the same point, positions lost for 60 s on the east side of the second lap',
        'input' => $r->done(),
        'questions' => [
            [ 'about' => 'the start: at the start, after one lap, at the end', 'points' => [ $start ], 'passes' => 3 ],
            [ 'about' => 'the same point twice: each lap', 'points' => [ $start, $start ], 'passes' => 2 ],
            [ 'about' => 'in the hole: only the first lap', 'points' => [ $east ], 'passes' => 1 ],
            [ 'about' => 'half a lap, both laps', 'points' => [ $start, $north ], 'passes' => 2 ],
        ],
    ];

    $r = new Recording( 10.54, 20.25, false );
    $a = $r->at( 100, 0 );
    $b = $r->at( 600, 0 );
    $parallel = $r->at( 350, 40 );
    $r->session( 'cycling' );
    $r->go( 8, 0, 88, 140, null )->go( -8, 0, 88, 135, null )->go( 8, 0, 88, 145, null )->go( -8, 0, 88, 135, null );
    $r->go( 8, 0, 13, 140, null )->go( 0, 8, 19, 140, null )->go( 8, 0, 63, 140, null )->go( 0, -8, 19, 140, null )->go( 8, 0, 13, 140, null );
    $cases['detour'] = [
        'about' => 'Twice along a 500 m road from A to B and back, then from A to B by a detour 300 m longer',
        'input' => $r->done(),
        'questions' => [
            [ 'about' => 'from A to B: three times, the last one another way', 'points' => [ $a, $b ], 'passes' => 3, 'other_way' => [ false, false, true ] ],
            [ 'about' => 'from B to A: twice', 'points' => [ $b, $a ], 'passes' => 2 ],
            [ 'about' => 'a road 40 m away, beyond the 30 m', 'points' => [ $parallel ], 'passes' => 0 ],
        ],
    ];

    $r = new Recording( 10.56, 20.25, false );
    $middle = $r->at( 0, 500 );
    $r->session( 'running' )->go( 0, 3, 333, 150, null )->session( 'cycling' )->go( 0, -8, 125, 140, null );
    $cases['multisport'] = [
        'about' => 'A run 1 km north, then a ride back south on the same road: one track per session',
        'input' => $r->done(),
        'questions' => [
            [ 'about' => 'halfway: once in each session', 'points' => [ $middle ], 'passes' => 2 ],
        ],
    ];

    $r = new Recording( -16.5, 179.995 );
    $meridian = [ -16.5, 180.0 ];
    $r->session( 'cycling' )->go( 6, 0, 200, 140, 200 );
    $cases['meridian'] = [
        'about' => 'A ride east across the 180° meridian',
        'input' => $r->done(),
        'questions' => [
            [ 'about' => 'on the meridian', 'points' => [ $meridian ], 'passes' => 1 ],
            [ 'about' => 'from one side to the other', 'points' => [ $r->at( -1000, 0 ), $r->at( -100, 0 ) ], 'passes' => 1 ],
        ],
    ];

    $r = new Recording( 10.58, 20.25 );
    $r->session( 'cycling', 'indoor_cycling', false )->go( 0, 0, 120, 140, 200, false );
    $cases['indoor'] = [
        'about' => 'A ride on a trainer: no position, so no point, but a row that says so',
        'input' => $r->done(),
        'questions' => [],
    ];
    return $cases;
}

/** The stored tracks, as the MCP reads them: the binary in base64 */
function stored_tracks( array $input ) : array {
    $rows = ActivityTrack::from_fit( [ 'messages' => [ 'session' => $input['sessions'], 'event' => $input['events'] ], 'records' => [ 'columns' => $input['columns'] ] ] );
    return array_map( function( $row ){
        $points = ActivityTrack::decode( $row['points'] );
        return [ 'session_index' => $row['session_index'], 'start_time' => $row['start_time'], 'point_count' => $row['point_count'],
                 'box' => $row['point_count'] ? [ $row['min_lat'], $row['max_lat'], $row['min_lon'], $row['max_lon'] ] : null,
                 'points' => base64_encode( $row['points'] ?? '' ),
                 // To check that the MCP reads the binary as written
                 'last_point' => $points ? $points[count( $points ) - 1] : null ];
    }, $rows );
}

// Write with the server's PHP (8.4 or later): round() changed in 8.4, so an older PHP can round a value
// that is exactly half a step the other way.
if( in_array( '--write', $argv ?? [], true ) ){
    foreach( track_cases() as $name => $case ){
        $case['version'] = ActivityTrack::VERSION;
        $case['tracks'] = stored_tracks( $case['input'] );
        file_put_contents( __DIR__ . "/track_cases/$name.json", json_encode( $case, JSON_UNESCAPED_SLASHES ) . "\n" );
        printf( "%s: %s\n", $name, join( ', ', array_map( function( $t ){ return sprintf( '%d points, %d bytes', $t['point_count'], strlen( base64_decode( $t['points'] ) ) ); }, $case['tracks'] ) ) );
    }
}
