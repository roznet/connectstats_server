<?php
/*
 *  MIT Licence
 *
 *  Copyright (c) 2026 Brice Rosenzweig.
 *
 *  Permission is hereby granted, free of charge, to any person obtaining a copy
 *  of this software and associated documentation files (the "Software"), to deal
 *  in the Software without restriction, including without limitation the rights
 *  to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 *  copies of the Software, and to permit persons to whom the Software is
 *  furnished to do so, subject to the following conditions:
 *
 *  The above copyright notice and this permission notice shall be included in all
 *  copies or substantial portions of the Software.
 *
 *  THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 *  IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 *  FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 *  AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 *  LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 *  OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 *  SOFTWARE.
 *
 */

/**
 * Best efforts of a FIT file: the best average over each duration, or the shortest time over each distance
 * (designs/best-efforts.md has the definition and the reasons). Input is the `fitjson activity` document with
 * its records.
 *
 * Pure: no database, no I/O. GarminProcess::save_activity_efforts() stores the rows.
 *
 * What is computed is proved by setup/efforts_cases/, files that the app's own version must pass too.
 * Bump VERSION when a definition changes: the history job refills older rows (McpHistory::again()) and,
 * for the app, EffortsHistory does when a user opens it.
 */
class ActivityEfforts {

    const VERSION = 5;

    /** Seconds */
    const DURATIONS = [
        'power' => [ 5, 15, 30, 60, 120, 180, 300, 480, 600, 720, 1200, 1800, 2700, 3600, 5400, 7200, 10800 ],
        'hr' => [ 60, 120, 180, 300, 480, 600, 720, 1200, 1800, 2700, 3600, 5400, 7200, 10800 ],
        'climb_rate' => [ 600, 1200, 1800, 3600, 5400, 7200 ],
    ];
    /** Metres, for `pace` */
    const DISTANCES = [ 400, 1000, 1609.344, 5000, 10000, 21097.5, 30000, 42195 ];
    const METRICS = [ 'power', 'hr', 'pace', 'climb_rate' ];

    /** No window goes over a longer hole in the recording: MAX_WEIGHT_S of the streams */
    const LONGEST_HOLE_S = 30;
    /** A sensor error above this */
    const MAX_POWER = 2500;
    /** No heart beats faster (bpm): the sensor is wrong, also in the high readings around, down to HIGH_HR */
    const MAX_HR = 220;
    const HIGH_HR = 185;
    /** The FIT value 0, "not set": altitudes are stored with an offset of 500 m */
    const NO_ALTITUDE = -500;
    const PACE_SPORTS = [ 'running', 'walking', 'hiking' ];
    /** Nobody keeps up this speed on foot for TOO_FAST_S (m/s): it is a vehicle, or a ride recorded as the wrong sport */
    const TOO_FAST = [ 'running' => 7, 'walking' => 5, 'hiking' => 5, 'mountaineering' => 5, 'snowshoeing' => 5 ];
    const TOO_FAST_S = 60;
    /** The slower parts of the same trip: around it, as long as every minute is faster than this */
    const TOO_FAST_AROUND = 4;
    /** A step faster than any sprinter is a jump of the distance. In too_fast() it counts as this: one alone doesn't make a minute too fast */
    const FASTEST_STEP = 12.5;
    /** Nobody climbs this fast for LIFTED_S (m/s; the best vertical kilometre is at 0.58): a lift, a cable car, or a jump of the altitude */
    const LIFTED = 0.6;
    const LIFTED_S = 300;
    const LIFTED_AROUND = 0.5;
    /** Two efforts closer than this are equal, and the first one is kept (W x s, beats, m, s) */
    const EQUAL = 1e-6;

    /** Columns of `activity_efforts` (GarminProcess::ensure_schema()) */
    const COLUMNS = [
        'file_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'session_index' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
        'metric' => 'VARCHAR(16) NOT NULL',
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'start_time' => 'BIGINT(20) UNSIGNED',
        'efforts_version' => 'SMALLINT UNSIGNED NOT NULL',
        // [[seconds or metres, value, start_s, standing_still_s], ...]. []: not recorded, or too short.
        // NULL: the file's records couldn't be read, so nothing is known
        'points' => 'TEXT',
        // The same with paused_s at the end, only the points that are better across pauses
        'joined' => 'TEXT',
        'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ];
    const KEYS = [
        'PRIMARY KEY (`file_id`, `session_index`, `metric`)',
        'INDEX `user_metric_start` (`cs_user_id`, `metric`, `start_time`)',
        // What changed since the app's last sync (EffortsApp). Tables from before v21 get it by hand
        'INDEX `user_ts` (`cs_user_id`, `ts`, `file_id`)',
    ];

    /**
     * One row per session and metric, also for a metric that wasn't recorded: that tells "no power meter" from
     * "not calculated yet". Every row has NULL points when the document came without its records.
     * Values: W, bpm, seconds over the distance, m/h, to one decimal. start_s counts from the start of the
     * session, pauses included. standing_still_s is NULL when neither speed nor distance says.
     */
    static function from_fit( array $doc ) : array {
        $sessions = $doc['messages']['session'] ?? [];
        $columns = isset( $doc['records'] ) ? $doc['records']['columns'] ?? [] : null;
        $rows = [];
        foreach( $sessions as $index => $session ){
            $curves = $columns === null ? [] : self::session_curves( $session, $columns, $doc['messages']['event'] ?? [], count( $sessions ) == 1 );
            $start = ActivityMetrics::num( $session['start_time'] ?? null );
            foreach( self::METRICS as $metric ){
                $curve = $curves[$metric] ?? null;
                $rows[] = [
                    'session_index' => $index,
                    'metric' => $metric,
                    'start_time' => $start === null ? null : intval( $start ),
                    'efforts_version' => self::VERSION,
                    'points' => $curve['points'] ?? null,
                    'joined' => $curve['joined'] ?? null,
                ];
            }
        }
        return $rows;
    }

    /** metric => [points => list, joined => list or NULL] */
    static function session_curves( array $session, array $columns, array $events, bool $single ) : array {
        $curves = array_fill_keys( self::METRICS, [ 'points' => [], 'joined' => null ] );
        $records = ActivityMetrics::session_records( $session, $columns, $events, $single );
        if( $records === null || count( $records['keep'] ) < 2 ){
            return $curves;
        }
        $line = self::timeline( $records, $columns['timestamp'], $session['start_time'] );

        [ $at_least, $climbs ] = ActivityMetrics::moving_rule( $session );
        $moves = ActivityMetrics::moves( $columns, $records, $at_least ?? ActivityMetrics::MOVING_ON_FOOT, $climbs );
        $line['still'] = $moves === null ? null : self::totals( self::rises_of_rate( $line, array_map( function( $m ){ return $m === false ? 1 : 0; }, $moves ) ) );

        $values = function( callable $valid, string ...$names ) use ( $columns, $records ){
            $column = ActivityMetrics::column( $columns, ...$names );
            return array_map( function( $i ) use ( $column, $valid ){
                $v = $column[$i] ?? null;
                return is_numeric( $v ) && $valid( $v ) ? $v + 0 : null;
            }, $records['keep'] );
        };

        $power = $values( function( $v ){ return $v >= 0 && $v <= self::MAX_POWER; }, 'power' );
        // 0 in every record is a device without a power meter, not an effort of 0 W
        if( max( $power ) > 0 ){
            $curves['power'] = self::over_durations( $line, self::rises_of_rate( $line, $power ), self::DURATIONS['power'], 1 );
        }
        $hr = $values( function( $v ){ return $v > 0; }, 'heart_rate' );
        $curves['hr'] = self::over_durations( $line, array_replace( self::rises_of_rate( $line, $hr ), self::wrong_hr( $line, $hr ) ), self::DURATIONS['hr'], 1 );
        $sport = $session['sport'] ?? null;
        $distance = $values( function( $v ){ return $v >= 0; }, 'distance' );
        $furthest = 0;
        foreach( $distance as $k => $d ){ // never backwards
            if( $d !== null ){
                $distance[$k] = $furthest = max( $furthest, $d );
            }
        }
        $too_fast = isset( self::TOO_FAST[$sport] ) ? self::too_fast( $line, $distance, self::TOO_FAST[$sport], self::TOO_FAST_AROUND, self::TOO_FAST_S, self::FASTEST_STEP ) : [];
        if( in_array( $sport, self::PACE_SPORTS, true ) ){
            $speed = $values( function( $v ){ return $v >= 0; }, 'enhanced_speed', 'speed' );
            $rises = array_replace( self::rises_of_level( $line, $distance, true ), self::jumps( $line, $distance, $speed, self::TOO_FAST[$sport] ), $too_fast );
            $curves['pace'] = self::over_distances( $line, $rises, self::DISTANCES );
        }
        if( ! ActivityMetrics::is_resort_skiing( $session ) ){
            $altitude = $values( function( $v ){ return $v > self::NO_ALTITUDE; }, 'enhanced_altitude', 'altitude' );
            $lifted = self::too_fast( $line, $altitude, self::LIFTED, self::LIFTED_AROUND, self::LIFTED_S, INF, false );
            $rises = array_replace( self::rises_of_level( $line, $altitude, false ), $too_fast, $lifted );
            $climb = self::over_durations( $line, $rises, self::DURATIONS['climb_rate'], 3600 );
            // Only down or flat is no climb
            foreach( $climb as $kind => $points ){
                $climb[$kind] = $points === null ? null : array_values( array_filter( $points, function( $p ){ return $p[1] > 0; } ) );
            }
            $curves['climb_rate'] = [ 'points' => $climb['points'], 'joined' => $climb['joined'] ?: null ];
        }
        return $curves;
    }

    /**
     * The timer's time as nodes: one per record, and one more where a pause starts between two records.
     * @return array clock: the timer at each node; reached and left: when, in seconds from the start of the
     *         session, not the same where there is a pause; node and at: the node of each kept record, and its time
     */
    private static function timeline( array $records, array $times, $start ) : array {
        $at = $times[$records['keep'][0]] - $start;
        $clock = [ 0 ];
        $reached = [ $at ];
        $left = [ $at ];
        $node = [];
        $record_at = [];
        $n = 0;
        foreach( $records['keep'] as $k => $i ){
            $steps = $records['paused'][$k] ?? [];
            $steps[] = [ $times[$i], $times[$i] ];
            foreach( $steps as [ $from, $to ] ){
                if( $from - $start > $left[$n] ){
                    $clock[] = $clock[$n] + $from - $start - $left[$n];
                    $reached[] = $from - $start;
                    $left[] = $from - $start;
                    $n += 1;
                }
                $left[$n] = max( $left[$n], $to - $start );
            }
            $node[] = $n;
            $record_at[] = $times[$i] - $start;
        }
        return [ 'clock' => $clock, 'reached' => $reached, 'left' => $left, 'node' => $node, 'at' => $record_at ];
    }

    /**
     * How much the total of a rate per second rises up to each node from the one before, NULL in a hole. A record
     * stands for the time since the last one that had a value.
     */
    private static function rises_of_rate( array $line, array $rates ) : array {
        $rises = array_fill( 0, count( $line['clock'] ), null );
        $before = null;
        foreach( $rates as $k => $rate ){
            if( $rate === null ){
                continue;
            }
            $first = $line['node'][$before ?? max( 0, $k - 1 )];
            $before = $k;
            $last = $line['node'][$k];
            if( $line['clock'][$last] - $line['clock'][$first] <= self::LONGEST_HOLE_S ){
                for( $n = $first + 1; $n <= $last; $n++ ){
                    $rises[$n] = $rate * ( $line['clock'][$n] - $line['clock'][$n-1] );
                }
            }
        }
        return $rises;
    }

    /**
     * The same for a level, the distance or the altitude, in proportion to the timer's time between two records.
     * $stops_with_timer: the device doesn't count what happens in a pause. False: it does, so nothing is known
     * between the records on both sides of one, and that counts for no rise (a cable car taken in a pause).
     */
    private static function rises_of_level( array $line, array $levels, bool $stops_with_timer, float $longest_hole = self::LONGEST_HOLE_S ) : array {
        $rises = array_fill( 0, count( $line['clock'] ), null );
        $before = null;
        foreach( $levels as $k => $level ){
            if( $level === null ){
                continue;
            }
            if( $before !== null ){
                $first = $line['node'][$before];
                $last = $line['node'][$k];
                $seconds = $line['clock'][$last] - $line['clock'][$first];
                if( $seconds > 0 && $seconds <= $longest_hole ){
                    $paused = $line['at'][$k] - $line['at'][$before] > $seconds;
                    $rate = $paused && ! $stops_with_timer ? 0 : ( $level - $levels[$before] ) / $seconds;
                    for( $n = $first + 1; $n <= $last; $n++ ){
                        $rises[$n] = $rate * ( $line['clock'][$n] - $line['clock'][$n-1] );
                    }
                }
            }
            $before = $k;
        }
        return $rises;
    }

    /**
     * What the distance rises by where it runs ahead of the watch's own speed, as [node => rise]: when the GPS is found
     * again, it goes up faster than anyone keeps up on foot while the watch still says a running speed. That speed counts
     * then. NULL, a hole, for a step faster than any sprinter that no such speed explains.
     *
     * A record without a speed explains nothing, on purpose: better an effort too few than a false one.
     */
    private static function jumps( array $line, array $distance, array $speed, float $limit ) : array {
        $rises = [];
        $before = null;
        foreach( $distance as $k => $metres ){
            if( $metres === null ){
                continue;
            }
            if( $before !== null ){
                $first = $line['node'][$before];
                $last = $line['node'][$k];
                $seconds = $line['clock'][$last] - $line['clock'][$first];
                $rate = $seconds > 0 && $seconds <= self::LONGEST_HOLE_S ? ( $metres - $distance[$before] ) / $seconds : 0;
                $explained = $speed[$k] !== null && $speed[$k] <= $limit;
                if( $rate > $limit + self::EQUAL && ( $explained || $rate > self::FASTEST_STEP + self::EQUAL ) ){
                    for( $n = $first + 1; $n <= $last; $n++ ){
                        $rises[$n] = $explained ? $speed[$k] * ( $line['clock'][$n] - $line['clock'][$n-1] ) : null;
                    }
                }
            }
            $before = $k;
        }
        return $rises;
    }

    /** The nodes that end a time when the heart rate sensor was wrong, as [node => NULL]: a hole */
    private static function wrong_hr( array $line, array $hr ) : array {
        $known = array_keys( array_filter( $hr, function( $v ){ return $v !== null; } ) );
        $wrong = [];
        foreach( [ $known, array_reverse( $known ) ] as $order ){
            $error = false;
            foreach( $order as $k ){
                $error = $hr[$k] > self::MAX_HR || ( $error && $hr[$k] > self::HIGH_HR );
                if( $error ){
                    $wrong[$k] = true;
                }
            }
        }
        $holes = [];
        $before = null;
        foreach( $known as $k ){
            // A record stands for the time since the last one that had a value
            if( isset( $wrong[$k] ) ){
                for( $n = $line['node'][$before ?? max( 0, $k - 1 )] + 1; $n <= $line['node'][$k]; $n++ ){
                    $holes[$n] = null;
                }
            }
            $before = $k;
        }
        return $holes;
    }

    /**
     * The nodes that end a time spent going (or, for the altitude, climbing) faster than anyone does by themselves, as
     * [node => NULL]: a hole, in which nothing is known about the effort. Decided on every window of $seconds that
     * overlaps the time between two nodes, never on one record: above $limit, and the parts around it as long as every
     * window stays above $limit_around. Pauses don't count in a window, and a long hole counts with its average speed.
     */
    private static function too_fast( array $line, array $levels, float $limit, float $limit_around, int $seconds, float $fastest_step, bool $stops_with_timer = true ) : array {
        $clock = $line['clock'];
        $last = count( $clock ) - 1;
        $rises = self::rises_of_level( $line, $levels, $stops_with_timer, INF );
        for( $n = 1; $n <= $last; $n++ ){
            $rises[$n] = min( $rises[$n] ?? 0, $fastest_step * ( $clock[$n] - $clock[$n-1] ) );
        }
        $total = self::totals( $rises );
        $at = function( $c ) use ( $clock, $total, $last ){
            $n = self::last_at_or_before( $clock, $c );
            return $total[$n] + ( $n < $last ? ( $total[$n+1] - $total[$n] ) * ( $c - $clock[$n] ) / ( $clock[$n+1] - $clock[$n] ) : 0 );
        };
        // As for the best efforts, the fastest windows start or end on a node
        $overlapped = function( float $speed ) use ( $clock, $last, $at, $seconds ) : array {
            $nodes = [];
            foreach( [ 0, $seconds ] as $before ){
                $marked = 0; // the windows come in order: no need to mark twice
                for( $n = 0; $n <= $last; $n++ ){
                    $from = $clock[$n] - $before;
                    $to = $from + $seconds;
                    if( $from < 0 || $to > $clock[$last] || $at( $to ) - $at( $from ) <= $speed * $seconds + self::EQUAL ){
                        continue;
                    }
                    $first = self::last_at_or_before( $clock, $from );
                    $first += $clock[$first] < $from ? 1 : 0;
                    for( $k = max( 1, $first, $marked + 1 ); $k <= $last && $clock[$k-1] <= $to; $k++ ){
                        $nodes[$k] = null;
                        $marked = $k;
                    }
                }
            }
            return $nodes;
        };
        $too_fast = $overlapped( $limit );
        if( count( $too_fast ) == 0 ){
            return [];
        }
        $around = $overlapped( $limit_around );
        foreach( [ 1, -1 ] as $step ){
            for( $n = $step > 0 ? 1 : $last; $n >= 1 && $n <= $last; $n += $step ){
                if( array_key_exists( $n, $around ) && array_key_exists( $n - $step, $too_fast ) ){
                    $too_fast[$n] = null;
                }
            }
        }
        return $too_fast;
    }

    private static function totals( array $rises ) : array {
        $total = 0;
        return array_map( function( $rise ) use ( &$total ){ return $total += $rise ?? 0; }, $rises );
    }

    /** Stretches of nodes [first, last] without a hole and, unless $across_pauses, without a pause inside */
    private static function stretches( array $line, array $rises, bool $across_pauses ) : array {
        $stretches = [];
        $first = 0;
        $end = count( $rises ) - 1;
        for( $n = 1; $n <= $end; $n++ ){
            if( $rises[$n] === null ){
                $stretches[] = [ $first, $n - 1 ];
                $first = $n;
            }else if( ! $across_pauses && $line['left'][$n] > $line['reached'][$n] ){
                $stretches[] = [ $first, $n ];
                $first = $n;
            }
        }
        $stretches[] = [ $first, $end ];
        return array_values( array_filter( $stretches, function( $s ){ return $s[1] > $s[0]; } ) );
    }

    private static function over_durations( array $line, array $rises, array $durations, float $scale ) : array {
        return self::curve( $line, $rises, $durations, 1, function( $stretches, $total, $seconds ) use ( $line, $scale ){
            $best = self::largest_rise( $stretches, $line['clock'], $total, $seconds );
            return $best === null ? null : [ $best[0] / $seconds * $scale, $best[1], $best[1] + $seconds ];
        } );
    }

    private static function over_distances( array $line, array $rises, array $distances ) : array {
        return self::curve( $line, $rises, $distances, -1, function( $stretches, $total, $metres ) use ( $line ){
            $best = self::shortest_time( $stretches, $line['clock'], $total, $metres );
            return $best === null ? null : [ $best[1] - $best[0], $best[0], $best[1] ];
        } );
    }

    /**
     * @param callable $find gives [value, clock at the start, clock at the end] of the best window, or NULL
     * @param int $better 1 when more is better, -1 when less is
     */
    private static function curve( array $line, array $rises, array $keys, int $better, callable $find ) : array {
        $total = self::totals( $rises );
        $unbroken = self::stretches( $line, $rises, false );
        $across = self::stretches( $line, $rises, true );
        $points = [];
        $joined = [];
        foreach( $keys as $key ){
            $best = $find( $unbroken, $total, $key );
            $point = $best === null ? null : self::point( $line, $key, $best );
            if( $point !== null ){
                $points[] = array_slice( $point, 0, 4 );
            }
            if( count( $across ) != count( $unbroken ) && ( $best = $find( $across, $total, $key ) ) !== null ){
                $other = self::point( $line, $key, $best );
                if( $point === null || ( $other[1] - $point[1] ) * $better > 0 ){
                    $joined[] = $other;
                }
            }
        }
        return [ 'points' => $points, 'joined' => count( $joined ) ? $joined : null ];
    }

    /** [seconds or metres, value, start, seconds standing still, seconds paused] */
    private static function point( array $line, $key, array $best ) : array {
        [ $value, $from, $to ] = $best;
        $clock = $line['clock'];
        $a = self::last_at_or_before( $clock, $from );
        $b = self::last_at_or_before( $clock, $to );
        // The end is before a pause that starts there, the start after one that ends there
        $start = $line['left'][$a] + $from - $clock[$a];
        $end = $to > $clock[$b] ? $line['left'][$b] + $to - $clock[$b] : $line['reached'][$b];
        $still = null;
        if( $line['still'] !== null ){
            $at = function( $n, $c ) use ( $line, $clock ){
                return $line['still'][$n] + ( $c > $clock[$n] ? ( $line['still'][$n+1] - $line['still'][$n] ) * ( $c - $clock[$n] ) / ( $clock[$n+1] - $clock[$n] ) : 0 );
            };
            $still = self::rounded( $at( $b, $to ) - $at( $a, $from ), 0 );
        }
        return [ $key, self::rounded( $value, 1 ), self::rounded( $start, 1 ), $still, self::rounded( $end - $start - ( $to - $from ), 0 ) ];
    }

    private static function rounded( $v, int $digits ){
        $v = round( $v, $digits );
        return $v == intval( $v ) ? intval( $v ) : $v;
    }

    private static function last_at_or_before( array $sorted, $value ) : int {
        $low = 0;
        $high = count( $sorted ) - 1;
        while( $low < $high ){
            $middle = intdiv( $low + $high + 1, 2 );
            if( $sorted[$middle] <= $value ){
                $low = $middle;
            }else{
                $high = $middle - 1;
            }
        }
        return $low;
    }

    /**
     * The largest rise of the total over $seconds of the timer. Between two nodes the total is a straight line, so
     * the best window starts or ends on a node: checking those is exact.
     * @return array|null [rise, clock at the start]
     */
    private static function largest_rise( array $stretches, array $clock, array $total, $seconds ) : ?array {
        $best = null;
        $found = null;
        foreach( $stretches as [ $first, $last ] ){
            if( $clock[$last] - $clock[$first] < $seconds ){
                continue;
            }
            $m = $first; // the node before the end of a window that starts on a node
            $w = $first; // the node before the start of a window that ends on one
            for( $n = $first; $n <= $last; $n++ ){
                $end = $clock[$n] + $seconds;
                if( $end <= $clock[$last] ){
                    while( $clock[$m+1] < $end ){
                        $m += 1;
                    }
                    $rise = $total[$m] + ( $total[$m+1] - $total[$m] ) * ( $end - $clock[$m] ) / ( $clock[$m+1] - $clock[$m] ) - $total[$n];
                    if( $best === null || $rise > $best + self::EQUAL || ( $rise > $best - self::EQUAL && $clock[$n] < $found ) ){
                        $best = $rise;
                        $found = $clock[$n];
                    }
                }
                $start = $clock[$n] - $seconds;
                if( $start >= $clock[$first] ){
                    while( $clock[$w+1] <= $start ){
                        $w += 1;
                    }
                    $rise = $total[$n] - $total[$w] - ( $total[$w+1] - $total[$w] ) * ( $start - $clock[$w] ) / ( $clock[$w+1] - $clock[$w] );
                    if( $best === null || $rise > $best + self::EQUAL || ( $rise > $best - self::EQUAL && $start < $found ) ){
                        $best = $rise;
                        $found = $start;
                    }
                }
            }
        }
        return $best === null ? null : [ $best, $found ];
    }

    /**
     * The shortest time in which the total, a distance, rises by $metres. The same, with the time as a function
     * of the distance.
     * @return array|null [clock at the start, clock at the end]
     */
    private static function shortest_time( array $stretches, array $clock, array $total, $metres ) : ?array {
        $best = null;
        $keep = function( $from, $to ) use ( &$best ){
            $less = $best === null ? INF : $best[1] - $best[0] - ( $to - $from );
            if( $less > self::EQUAL || ( $less > -self::EQUAL && $from < $best[0] ) ){
                $best = [ $from, $to ];
            }
        };
        $metres -= self::EQUAL; // sums of decimals: 5 km exactly must not be missed by a nanometre
        foreach( $stretches as [ $first, $last ] ){
            if( $total[$last] - $total[$first] < $metres ){
                continue;
            }
            $m = $first;
            $w = $first;
            for( $n = $first; $n <= $last; $n++ ){
                $end = $total[$n] + $metres;
                if( $end <= $total[$last] ){
                    while( $total[$m] < $end ){
                        $m += 1;
                    }
                    $keep( $clock[$n], $clock[$m] - ( $clock[$m] - $clock[$m-1] ) * ( $total[$m] - $end ) / ( $total[$m] - $total[$m-1] ) );
                }
                $start = $total[$n] - $metres;
                if( $start >= $total[$first] ){
                    while( $total[$w+1] <= $start ){
                        $w += 1;
                    }
                    $keep( $clock[$w] + ( $clock[$w+1] - $clock[$w] ) * ( $start - $total[$w] ) / ( $total[$w+1] - $total[$w] ), $clock[$n] );
                }
            }
        }
        return $best;
    }
}
