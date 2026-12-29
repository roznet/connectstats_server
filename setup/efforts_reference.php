<?php
/*
 * The best efforts of designs/best-efforts.md calculated the slow way: second by second, trying every window.
 * It shares nothing with the calculation of fitjson (FitFileParser, `BestEfforts`) but the definition, so it can prove it.
 *
 *   php setup/efforts_reference.php --write     make setup/efforts_cases/*.json again (all invented)
 *
 * Included by setup/test_activity_efforts.php, which compares both on random activities too.
 * Simplifications that the cases respect: whole seconds, and standing still from the speed alone.
 */

const REFERENCE_SECONDS = [ 'power' => [ 5, 15, 30, 60, 120, 180, 300, 480, 600, 720, 1200, 1800, 2700, 3600, 5400, 7200, 10800 ],
                            'hr' => [ 60, 120, 180, 300, 480, 600, 720, 1200, 1800, 2700, 3600, 5400, 7200, 10800 ], 'climb_rate' => [ 600, 1200, 1800, 3600, 5400, 7200 ] ];
/** On foot, in m/s: too fast for a minute, and the parts around it as long as they stay faster than the second */
const REFERENCE_TOO_FAST = [ 'running' => [ 7, 4 ], 'walking' => [ 5, 4 ], 'hiking' => [ 5, 4 ] ];
const REFERENCE_METRES = [ 400, 1000, 1609.344, 5000, 10000, 21097.5, 30000, 42195 ];

/** The expected curves of one session: metric => [points, joined] */
function reference_curves( array $session, array $columns, array $events, bool $single ) : array {
    $start = $session['start_time'];
    $end = $single ? INF : $start + $session['total_elapsed_time'];
    $rows = [];
    foreach( $columns['timestamp'] as $i => $t ){
        if( $t >= $start && $t < $end ){
            $rows[] = [ 't' => $t - $start ] + array_map( function( $c ) use ( $i ){ return $c[$i]; }, $columns );
        }
    }
    // The seconds during which the timer ran: when each starts, and the record it belongs to
    $seconds = [];
    $stopped = [];
    foreach( $events as $e ){
        $stopped[] = [ $e['timestamp'] - $start, $e['event_type'] != 'start' ];
    }
    for( $k = 1; $k < count( $rows ); $k++ ){
        for( $s = $rows[$k-1]['t']; $s < $rows[$k]['t']; $s++ ){
            $off = false;
            foreach( $stopped as [ $at, $stop ] ){
                $off = $at <= $s ? $stop : $off;
            }
            if( ! $off ){
                $seconds[] = [ 'at' => $s, 'row' => $k ];
            }
        }
    }
    $still = isset( $columns['speed'] ) && max( $columns['speed'] ) > 0
        ? array_map( function( $s ) use ( $rows, $session ){ return $rows[$s['row']]['speed'] < ( $session['sport'] == 'hiking' ? 0.3 : 0.5 ) ? 1 : 0; }, $seconds ) : null;

    // What each second adds, NULL when not known
    $adds = function( string $column, callable $valid, bool $level, bool $lost_in_pause = false ) use ( $rows, $seconds ){
        $known = array_values( array_filter( array_keys( $rows ), function( $k ) use ( $rows, $column, $valid ){
            return isset( $rows[$k][$column] ) && $valid( $rows[$k][$column] ); } ) );
        $adds = [];
        foreach( $seconds as $s ){
            $next = null;
            $before = null;
            foreach( $known as $k ){
                if( $k >= $s['row'] ){
                    $next = $k;
                    break;
                }
                $before = $k;
            }
            if( $before === null && ! $level ){
                $before = $next === $s['row'] ? $next - 1 : null;
            }
            if( $next === null || $before === null ){
                $adds[] = null;
                continue;
            }
            $ran = count( array_filter( $seconds, function( $o ) use ( $before, $next ){ return $o['row'] > $before && $o['row'] <= $next; } ) );
            $paused = $rows[$next]['t'] - $rows[$before]['t'] > $ran;
            $adds[] = $ran > 30 ? null : ( ! $level ? $rows[$next][$column] : ( $paused && $lost_in_pause ? 0 : ( $rows[$next][$column] - $rows[$before][$column] ) / $ran ) );
        }
        return $adds;
    };

    // The seconds in which a vehicle or a lift moves: too much metres in some window, and the parts around it. Decided for
    // the whole time between two records (or a pause). Metres of $column, at most $most of them in a second
    $carried = function( string $column, float $limit, float $around, int $window, float $most, bool $lost_in_pause ) use ( $rows, $seconds ){
        $vehicle = array_fill( 0, count( $seconds ), false );
        $known = array_values( array_filter( array_keys( $rows ), function( $k ) use ( $rows, $column ){ return isset( $rows[$k][$column] ); } ) );
        $ran = [ 0 ];
        foreach( $seconds as $s ){
            $after = array_filter( $known, function( $k ) use ( $s ){ return $k >= $s['row']; } );
            $earlier = array_filter( $known, function( $k ) use ( $s ){ return $k < $s['row']; } );
            $metres = 0;
            if( $after && $earlier ){
                $b = max( $earlier );
                $a = min( $after );
                $between = count( array_filter( $seconds, function( $o ) use ( $a, $b ){ return $o['row'] > $b && $o['row'] <= $a; } ) );
                $paused = $rows[$a]['t'] - $rows[$b]['t'] > $between;
                $metres = $paused && $lost_in_pause ? 0 : ( $rows[$a][$column] - $rows[$b][$column] ) / $between;
            }
            $ran[] = end( $ran ) + min( $most, $metres );
        }
        $steps = [];
        foreach( $seconds as $i => $s ){
            if( $i == 0 || $s['row'] != $seconds[$i-1]['row'] || $s['at'] != $seconds[$i-1]['at'] + 1 ){
                $steps[] = [ $i, $i ];
            }
            $steps[count( $steps ) - 1][1] = $i + 1;
        }
        // How fast is the fastest window that touches each step?
        $fastest = array_map( function( $step ) use ( $ran, $window ){
            $most = 0;
            for( $a = max( 0, $step[0] - $window ); $a <= $step[1] && $a + $window < count( $ran ); $a++ ){
                $most = max( $most, ( $ran[$a+$window] - $ran[$a] ) / $window );
            }
            return $most;
        }, $steps );
        foreach( $fastest as $j => $speed ){
            if( $speed > $limit + 1e-7 ){
                for( $from = $j; $from > 0 && $fastest[$from-1] > $around + 1e-7; $from-- );
                for( $to = $j; $to < count( $steps ) - 1 && $fastest[$to+1] > $around + 1e-7; $to++ );
                for( $i = $steps[$from][0]; $i < $steps[$to][1]; $i++ ){
                    $vehicle[$i] = true;
                }
            }
        }
        return $vehicle;
    };
    $none = array_fill( 0, count( $seconds ), false );
    $foot = REFERENCE_TOO_FAST[$session['sport']] ?? null;
    $vehicle = $foot && isset( $columns['distance'] ) ? $carried( 'distance', $foot[0], $foot[1], 60, 12.5, false ) : $none;
    $lift = isset( $columns['altitude'] ) ? $carried( 'altitude', 0.6, 0.5, 300, INF, true ) : $none;

    // The seconds of a wrong heart rate: a reading over 220, and those next to it one after the other as long as they are over 185
    $beats = function( array $adds ) use ( $rows, $seconds ){
        $read = array_values( array_filter( array_keys( $rows ), function( $k ) use ( $rows ){ return ( $rows[$k]['heart_rate'] ?? 0 ) > 0; } ) );
        $wrong = [];
        foreach( $read as $j => $k ){
            if( $rows[$k]['heart_rate'] > 220 ){
                $wrong[$k] = true;
                for( $i = $j - 1; $i >= 0 && $rows[$read[$i]]['heart_rate'] > 185; $i-- ){
                    $wrong[$read[$i]] = true;
                }
                for( $i = $j + 1; $i < count( $read ) && $rows[$read[$i]]['heart_rate'] > 185; $i++ ){
                    $wrong[$read[$i]] = true;
                }
            }
        }
        foreach( $seconds as $i => $s ){
            foreach( $read as $k ){
                if( $k >= $s['row'] ){
                    $adds[$i] = isset( $wrong[$k] ) ? null : $adds[$i];
                    break;
                }
            }
        }
        return $adds;
    };
    // The distance ran ahead of the watch: its own speed at the end of the step says how far it was, or nobody knows
    $believable = function( array $adds ) use ( $rows, $seconds, $session ){
        $limit = REFERENCE_TOO_FAST[$session['sport']][0];
        foreach( $adds as $i => $metres ){
            if( $metres === null || $metres <= $limit + 1e-6 ){
                continue;
            }
            for( $k = $seconds[$i]['row']; ! isset( $rows[$k]['distance'] ); $k++ );
            $watch = $rows[$k]['speed'] ?? INF;
            $adds[$i] = $watch <= $limit ? $watch : ( $metres > 12.5 + 1e-6 ? null : $metres );
        }
        return $adds;
    };
    $without = function( array $adds, array $carried ){
        return array_map( function( $a, $v ){ return $v ? null : $a; }, $adds, $carried );
    };

    /** Every window: [value, first second, its start, how many seconds, paused, standing still], the best first */
    $try = function( array $adds, $size, bool $across, bool $by_distance ) use ( $seconds, $still ){
        $n = count( $adds );
        $best = null;
        $stretch = [];
        $done = function() use ( &$stretch, &$best, $adds, $size, $by_distance, $seconds, $still ){
            $m = count( $stretch );
            $sum = [ 0 ];
            $stood = [ 0 ];
            foreach( $stretch as $j => $i ){
                $sum[] = $sum[$j] + $adds[$i];
                $stood[] = $stood[$j] + ( $still[$i] ?? 0 );
            }
            // Between two whole seconds
            $between = function( array $a, float $x ){ $i = intval( floor( $x ) ); return $a[$i] + ( $x > $i ? ( $a[$i+1] - $a[$i] ) * ( $x - $i ) : 0 ); };
            $windows = [];
            if( ! $by_distance ){
                for( $a = 0; $a + $size <= $m; $a++ ){
                    $windows[] = [ $a, $a + $size, ( $sum[$a+$size] - $sum[$a] ) / $size ];
                }
            }else{
                for( $a = 0; $a <= $m; $a++ ){
                    for( $b = $a + 1; $b <= $m; $b++ ){
                        if( $sum[$b] - $sum[$a] >= $size - 1e-6 ){
                            $to = $b - max( 0, $sum[$b] - $sum[$a] - $size ) / ( $sum[$b] - $sum[$b-1] );
                            $windows[] = [ $a, $to, -( $to - $a ) ];
                            break;
                        }
                    }
                    for( $b = $a - 1; $b >= 0; $b-- ){
                        if( $sum[$a] - $sum[$b] >= $size - 1e-6 ){
                            $from = $b + max( 0, $sum[$a] - $sum[$b] - $size ) / ( $sum[$b+1] - $sum[$b] );
                            $windows[] = [ $from, $a, -( $a - $from ) ];
                            break;
                        }
                    }
                }
            }
            foreach( $windows as [ $from, $to, $value ] ){
                $i = intval( floor( $from + 1e-6 ) );
                $j = intval( ceil( $to - 1e-6 ) ) - 1;
                $starts = $seconds[$stretch[$i]]['at'] + max( 0, $from - $i );
                $ends = $seconds[$stretch[$j]]['at'] + min( 1, $to - $j );
                if( $best === null || $value > $best[0] + 1e-6 || ( $value > $best[0] - 1e-6 && $starts < $best[1] - 1e-6 ) ){
                    $best = [ $value, $starts, $still === null ? null : $between( $stood, $to ) - $between( $stood, $from ), $ends - $starts - ( $to - $from ) ];
                }
            }
            $stretch = [];
        };
        for( $i = 0; $i < $n; $i++ ){
            if( $adds[$i] === null ){
                $done();
                continue;
            }
            if( ! $across && count( $stretch ) && $seconds[$i]['at'] != $seconds[$i-1]['at'] + 1 ){
                $done();
            }
            $stretch[] = $i;
        }
        $done();
        return $best;
    };
    $tidy = function( $v, $digits ){ $v = round( $v, $digits ); return $v == intval( $v ) ? intval( $v ) : $v; };
    $curve = function( array $adds, array $sizes, bool $by_distance, float $scale ) use ( $try, $tidy ){
        $out = [ 'points' => [], 'joined' => [] ];
        foreach( $sizes as $size ){
            $point = function( bool $across ) use ( $try, $adds, $size, $by_distance, $scale, $tidy ){
                $b = $try( $adds, $size, $across, $by_distance );
                return $b === null || ( $scale != 1 && $b[0] * $scale <= 0 ) ? null
                    : [ $size, $tidy( abs( $b[0] * $scale ), 1 ), $tidy( $b[1], 1 ), $b[2] === null ? null : $tidy( $b[2], 0 ), $tidy( $b[3], 0 ) ];
            };
            $unbroken = $point( false );
            $joined = $point( true );
            if( $unbroken ){
                $out['points'][] = array_slice( $unbroken, 0, 4 );
            }
            if( $joined && ( ! $unbroken || ( $by_distance ? $joined[1] < $unbroken[1] : $joined[1] > $unbroken[1] ) ) ){
                $out['joined'][] = $joined;
            }
        }
        $out['joined'] = $out['joined'] ?: null;
        return $out;
    };
    $nothing = [ 'points' => [], 'joined' => null ];
    $lifts = $session['sport'] == 'alpine_skiing' && ( $session['sub_sport'] ?? '' ) != 'backcountry';
    $watts = function( string $column ) use ( $columns, $curve, $adds, $nothing ){
        return max( $columns[$column] ?? [ 0 ] ) > 0 ? $curve( $adds( $column, function( $v ){ return $v <= 2500; }, false ), REFERENCE_SECONDS['power'], false, 1 ) : $nothing;
    };
    return [
        'power' => $watts( 'power' ),
        'developer_power' => $session['sport'] == 'running' ? $watts( isset( $columns['developer_power'] ) ? 'developer_power' : 'developer_Power' ) : $nothing,
        'hr' => $curve( $beats( $adds( 'heart_rate', function( $v ){ return $v > 0; }, false ) ), REFERENCE_SECONDS['hr'], false, 1 ),
        'pace' => in_array( $session['sport'], [ 'running', 'walking', 'hiking' ] ) ? $curve( $without( $believable( $adds( 'distance', function( $v ){ return true; }, true ) ), $vehicle ), REFERENCE_METRES, true, 1 ) : $nothing,
        'climb_rate' => $lifts ? $nothing : $curve( $without( $without( $adds( 'altitude', function( $v ){ return true; }, true, true ), $vehicle ), $lift ), REFERENCE_SECONDS['climb_rate'], false, 3600 ),
    ];
}

const CASE_START = 1700000000;

/**
 * An activity from what it does each second. $second( $t ) gives [power, heart_rate, speed, metres climbed], and if need
 * be [4 => metres that the watch's speed doesn't show, 5 => power of a foot pod], NULL for what isn't recorded. $gap( $t ): seconds until the next record. $pauses: [[from, to], ...]
 */
function invented( string $sport, int $length, callable $second, callable $gap, array $pauses = [], array $session = [] ) : array {
    $columns = array_fill_keys( [ 'timestamp', 'power', 'heart_rate', 'speed', 'distance', 'altitude', 'developer_power' ], [] );
    $distance = 0;
    $altitude = 500;
    $next = 0;
    for( $t = 0; $t <= $length; $t++ ){
        [ $power, $hr, $speed, $climbed, $ahead, $pod ] = $second( $t ) + [ 4 => 0, 5 => null ];
        $paused = false;
        foreach( $pauses as [ $from, $to ] ){
            $paused = $paused || ( $t > $from && $t <= $to );
        }
        if( $t > 0 && ! $paused ){
            $distance += ( $speed ?? 0 ) + $ahead;
        }
        $altitude += $t > 0 ? $climbed ?? 0 : 0;
        if( $t < $next && $t < $length ){
            continue;
        }
        $next = $t + $gap( $t );
        foreach( [ CASE_START + $t, $power, $hr, $speed, $speed === null ? null : round( $distance, 2 ), $climbed === null ? null : round( $altitude, 1 ), $pod ] as $c => $v ){
            $columns[array_keys( $columns )[$c]][] = $v;
        }
    }
    $events = [ [ 'event' => 'timer', 'event_type' => 'start', 'timestamp' => CASE_START ] ];
    foreach( $pauses as [ $from, $to ] ){
        $events[] = [ 'event' => 'timer', 'event_type' => 'stop_all', 'timestamp' => CASE_START + $from ];
        $events[] = [ 'event' => 'timer', 'event_type' => 'start', 'timestamp' => CASE_START + $to ];
    }
    $events[] = [ 'event' => 'timer', 'event_type' => 'stop_all', 'timestamp' => CASE_START + $length ];
    return [ 'sessions' => [ $session + [ 'sport' => $sport, 'start_time' => CASE_START, 'total_elapsed_time' => $length ] ], 'events' => $events,
             'columns' => array_filter( $columns, function( $c ){ return count( array_filter( $c, 'is_numeric' ) ) > 0; } ) ];
}

function reference_cases() : array {
    mt_srand( 82 );
    $every = function( int $s ){ return function() use ( $s ){ return $s; }; };
    $irregular = function(){ return mt_rand( 1, 7 ); };
    $cases = [
        'steady_effort' => [ 'The same all along: every point is the same, from the start', invented( 'cycling', 1300, function(){ return [ 200, 140, 8.0, 0 ]; }, $every( 5 ) ) ],
        'one_hard_interval' => [ '5 min at 300 W in a ride at 150 W: longer points mix both', invented( 'cycling', 1500, function( $t ){
            return $t > 400 && $t <= 700 ? [ 300, 170, 11.0, 0 ] : [ 150, 130, 7.0, 0 ]; }, $every( 5 ) ) ],
        'pause' => [ 'A run stopped for 100 s in its fastest part: the joined points are better than the unbroken ones', invented( 'running', 900, function( $t ){
            return $t > 200 && $t <= 700 ? [ 320, 168, 4.5, 0 ] : [ 240, 145, 3.0, 0 ]; }, $every( 4 ), [ [ 402, 502 ] ] ) ],
        'standing_still' => [ '40 s at a red light without a pause: 0 W that count, and say so', invented( 'cycling', 900, function( $t ){
            return $t > 430 && $t <= 470 ? [ 0, 120, 0.0, 0 ] : ( $t > 300 && $t <= 600 ? [ 280, 160, 10.0, 0 ] : [ 140, 130, 7.0, 0 ] ); }, $every( 2 ) ) ],
        'hole' => [ '45 s without a record in the best part: no point goes over it, not even joined', invented( 'running', 1000, function( $t ){
            return $t > 300 && $t <= 800 ? [ 310, 165, 4.4, 0 ] : [ 230, 140, 3.0, 0 ]; }, function( $t ){ return $t == 500 ? 45 : 5; } ) ],
        'irregular_recording' => [ 'A record every 1 to 7 s: each stands for the time since the one before', invented( 'running', 1500, function( $t ){
            return [ 200 + intdiv( $t * 7919, 13 ) % 160, 130 + intdiv( $t, 40 ) % 30, 2.5 + ( intdiv( $t, 25 ) * 31 % 17 ) / 10, 0 ]; }, $irregular ) ],
        'power_spike' => [ 'One record at 3000 W, a sensor error: ignored, the next one stands for its time', invented( 'cycling', 700, function( $t ){
            return [ $t == 300 ? 3000 : ( $t > 200 && $t <= 260 ? 400 : 180 ), 135, 8.0, 0 ]; }, $every( 2 ) ) ],
        'not_recorded' => [ 'No power, and a heart rate of 0: no contact. Neither has a point', invented( 'cycling', 700, function(){ return [ null, 0, 8.0, null ]; }, $every( 5 ) ) ],
        'too_short' => [ '4 s: under the shortest duration and distance', invented( 'running', 4, function(){ return [ 300, 150, 4.0, 0 ]; }, $every( 1 ) ) ],
        'climb_and_cable_car' => [ '600 m/h for 25 min, then down, a pause in a cable car (+400 m, not a climb), and flat', invented( 'hiking', 4200, function( $t ){
            return [ null, 125, 1.0, $t <= 1500 ? 1 / 6 : ( $t <= 2700 ? -1 / 4 : ( $t <= 3300 ? 2 / 3 : 0.01 ) ) ]; }, $every( 10 ), [ [ 2700, 3300 ] ] ) ],
        'resort_skiing' => [ 'Lifts climb too: no climb rate', invented( 'alpine_skiing', 1500, function( $t ){
            return $t <= 800 ? [ null, 100, 2.5, 0.5 ] : [ null, 140, 12.0, -0.6 ]; }, $every( 5 ), [], [ 'sub_sport' => 'generic' ] ) ],
    ];
    // What was seen on real files, invented again
    $cases['drive_in_a_hike'] = [ 'A hike with a drive up a hill in the middle, slower in its bends: a hole for pace and climb rate, not for heart rate', invented( 'hiking', 4200, function( $t ){
        return $t <= 1500 ? [ null, 125, 1.3, 0.1 ] : ( $t <= 1800 ? [ null, 90, 12.0, 0.4 ] : ( $t <= 1900 ? [ null, 90, 4.5, 0.4 ] : ( $t <= 2100 ? [ null, 90, 13.0, 0.4 ] : [ null, 120, 1.5, 0.15 ] ) ) ); }, $every( 5 ) ) ];
    $cases['ride_as_a_run'] = [ 'A bike ride recorded as a run, with red lights: no pace at all', invented( 'running', 1500, function( $t ){
        return $t % 300 < 25 ? [ null, 95, 0.0, 0 ] : ( $t % 300 < 100 ? [ null, 95, 5.8, 0 ] : [ null, 95, 7.6, 0 ] ); }, $every( 3 ) ) ];
    $cases['distance_jump'] = [ 'A run at 3.5 m/s whose distance jumps by 150 m in 3 s, the watch still at 3.5 m/s: that speed counts, and nothing is cut', invented( 'running', 1800, function( $t ){
        return [ null, 150, 3.5, 0, $t > 900 && $t <= 903 ? 50 : 0 ]; }, $every( 1 ) ) ];
    $cases['distance_runs_ahead'] = [ 'The distance goes at 9 m/s for 40 s, the watch says 3 m/s: slower than a sprinter, and as wrong', invented( 'running', 1800, function( $t ){
        return [ null, 150, $t > 1200 && $t <= 1400 ? 3.2 : 3.0, 0, $t > 500 && $t <= 540 ? 6 : 0 ]; }, $every( 2 ) ) ];
    $cases['distance_catches_up'] = [ 'The distance stops for 200 s without GPS, then catches up 640 m in 1 s, and the watch takes that for its speed: nobody knows, a hole', invented( 'running', 3000, function( $t ){
        return [ null, 150, $t > 1000 && $t <= 1200 ? 0.0 : ( $t == 1201 ? 640.0 : ( $t > 2000 ? 3.4 : 3.2 ) ), 0 ]; }, $every( 1 ) ) ];
    $cases['fast_400'] = [ '400 m in 57 s in a slow run, and a fast descent at 5.5 m/s: both stay', invented( 'running', 1600, function( $t ){
        return $t > 600 && $t <= 657 ? [ null, 175, 400 / 57, 0 ] : ( $t > 1000 && $t <= 1240 ? [ null, 150, 5.5, -0.6 ] : [ null, 140, 2.5, 0.1 ] ); }, $every( 1 ) ) ];
    $cases['heart_rate_error'] = [ 'A strap that reads 235 for 20 s in the middle of 5 min at 205: all of it is wrong. The hard minutes at 195 later stay', invented( 'running', 2400, function( $t ){
        return [ null, $t > 700 && $t <= 720 ? 235 : ( $t > 600 && $t <= 900 ? 205 : ( $t > 1500 && $t <= 1740 ? 195 : 150 ) ), 3.0, 0 ]; }, $every( 2 ) ) ];
    $cases['cable_car_with_the_timer'] = [ 'A hike with 6 min in a cable car, slower than a run: no climb rate over it, the rest stays', invented( 'hiking', 4200, function( $t ){
        return $t <= 1500 ? [ null, 125, 1.0, 0.15 ] : ( $t <= 1860 ? [ null, 90, 4.0, 2.0 ] : [ null, 120, 1.0, 0.125 ] ); }, $every( 5 ) ) ];
    $cases['altitude_jump'] = [ 'A ride whose altitude starts 300 m too low for 20 s: no climb', invented( 'cycling', 3000, function( $t ){
        return [ 200, 140, 8.0, $t == 21 ? 300 : ( $t > 1500 ? 0.1 : 0.0 ) ]; }, $every( 1 ) ) ];
    $both = invented( 'cycling', 1400, function( $t ){ return $t <= 800 ? [ 210, 150, 9.0, 0 ] : [ 330, 165, 4.0, 0 ]; }, $every( 5 ) );
    $both['sessions'] = [ [ 'sport' => 'cycling', 'start_time' => CASE_START, 'total_elapsed_time' => 800 ],
                          [ 'sport' => 'running', 'start_time' => CASE_START + 800, 'total_elapsed_time' => 601 ] ];
    $cases['multisport'] = [ 'A ride, then a run: each its own points, from its own start', $both ];
    $cases['marathon'] = [ 'Over 3 h, uphill for the first 2 h 30, with a stop of 60 s before a faster end: the longest points, unbroken and joined', invented( 'running', 12660, function( $t ){
        return [ $t <= 11000 ? 250 : 290, $t <= 11000 ? 150 : 165, $t <= 11000 ? 3.9 : 4.4, $t <= 9000 ? 0.1 : -0.05 ]; }, $every( 20 ), [ [ 11000, 11060 ] ] ) ];
    $pod = invented( 'running', 1500, function( $t ){ // no power field, and the other spelling of the foot pod's
        return [ null, 150, 3.0, 0, 5 => $t == 300 ? 3000 : ( $t > 400 && $t <= 700 ? 310 : 220 ) ]; }, $every( 2 ) );
    $pod['columns']['developer_Power'] = $pod['columns']['developer_power'];
    unset( $pod['columns']['developer_power'] );
    $cases['foot_pod_only'] = [ 'A run with a foot pod and no power from the watch: its own curve, nothing for power. One record at 3000 W is ignored', $pod ];
    $cases['foot_pod_and_watch'] = [ 'A run with both, whose best parts differ, and a pause in that of the foot pod: two curves, each from its own field', invented( 'running', 1500, function( $t ){
        return [ $t > 1000 && $t <= 1300 ? 400 : 300, 150, 3.0, 0, 5 => $t > 200 && $t <= 700 ? 280 : 210 ]; }, $every( 4 ), [ [ 402, 502 ] ] ) ];
    $duathlon = invented( 'cycling', 1400, function( $t ){ return $t <= 800 ? [ 210, 150, 9.0, 0, 5 => 350 ] : [ null, 165, 4.0, 0, 5 => 260 ]; }, $every( 5 ) );
    $duathlon['sessions'] = $both['sessions'];
    $cases['foot_pod_on_a_ride'] = [ 'A ride, then a run, with a power from another app in both: only the run has a curve of it', $duathlon ];
    $out = [];
    foreach( $cases as $name => [ $about, $input ] ){
        $expected = [];
        foreach( $input['sessions'] as $session ){
            $expected[] = reference_curves( $session, $input['columns'], $input['events'], count( $input['sessions'] ) == 1 );
        }
        $out[$name] = [ 'about' => $about ] + $input + [ 'expected' => $expected ];
    }
    return $out;
}

if( PHP_SAPI === 'cli' && realpath( $argv[0] ) === __FILE__ ){
    if( ( $argv[1] ?? '' ) !== '--write' ){
        fwrite( STDERR, "Usage: php efforts_reference.php --write\n" );
        exit( 2 );
    }
    $cases = reference_cases(); // half a minute: every window of a long one
    foreach( $cases as $name => $case ){
        // One line per column and per curve, to read a change in a diff
        $lines = [];
        foreach( $case as $key => $value ){
            $inner = $key === 'columns' || $key === 'expected' ? implode( ",\n  ", array_map( function( $k, $v ) use ( $key ){
                return ( $key === 'columns' ? json_encode( $k ) . ': ' : '' ) . json_encode( $v ); }, array_keys( $value ), $value ) ) : null;
            $lines[] = json_encode( $key ) . ': ' . ( $inner === null ? json_encode( $value ) : ( $key === 'columns' ? "{\n  $inner\n }" : "[\n  $inner\n ]" ) );
        }
        file_put_contents( __DIR__ . "/efforts_cases/$name.json", "{\n " . implode( ",\n ", $lines ) . "\n}\n" );
    }
    printf( "%d cases written\n", count( $cases ) );
}
