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
 * A light track of each session of a FIT file, to find every pass over a point or a section without opening the
 * file again (designs/best-efforts.md has the reasons). Input is the `fitjson activity` document with its records.
 *
 * Pure: no database, no I/O. GarminProcess::save_activity_tracks() stores the rows. The reader is
 * mcp_server/connectstats_mcp/tracks.py: setup/tracks_cases/ are files that both must agree on.
 *
 * Bump VERSION when a definition changes: the history job refills older rows (McpHistory::again()). Bump FORMAT
 * too when `points` changes, and keep the reader able to read the older one until then.
 */
class ActivityTracks {

    const VERSION = 1;
    /** First byte of `points` */
    const FORMAT = 1;

    /** Metres between two points, unless the line needs more of them */
    const SPACING_M = 25;
    /** At the time of a record that is left out, the line is at most this far from it, north and east. So corners
     *  stay, and so does the moment when someone stops and starts again */
    const TOLERANCE_M = 5;

    /** No line between two positions more than HOLE_M apart after a longer hole than MAX_WEIGHT_S (a tunnel, a lost
     *  signal, a train taken in a pause), or faster than this, in m/s (a jump of the GPS) */
    const HOLE_M = 50;
    const MAX_SPEED = 100;
    /** What a value of a record stands for at most, in seconds: MAX_WEIGHT_S of the streams */
    const MAX_WEIGHT_S = 30;

    const METRES_PER_DEGREE = 111195;
    /** Positions are in 0.00001 degree, about 1 m */
    const DEGREE = 100000;
    /** Added to every difference, so that a small negative one is a small number too */
    const BIAS = 0x80000080;

    const HAS_MOVING = 1;
    const HAS_HR = 2;
    const HAS_POWER = 4;

    /** Columns of `activity_tracks` (GarminProcess::ensure_schema()) */
    const COLUMNS = [
        'file_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'session_index' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'start_time' => 'BIGINT(20) UNSIGNED',
        'tracks_version' => 'SMALLINT UNSIGNED NOT NULL',
        // The box around the track, in degrees. NULL without one. min_lon is in [-180, 180), max_lon goes over 180
        // when the track crosses that meridian
        'min_lat' => 'DECIMAL(8,5)',
        'max_lat' => 'DECIMAL(8,5)',
        'min_lon' => 'DECIMAL(8,5)',
        'max_lon' => 'DECIMAL(8,5)',
        // encoded(). Empty: no position was recorded. NULL: the file's records couldn't be read, so nothing is known
        'points' => 'MEDIUMBLOB',
        'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ];
    const KEYS = [
        'PRIMARY KEY (`file_id`, `session_index`)',
        'INDEX `user_start` (`cs_user_id`, `start_time`)',
    ];

    /** One row per session, also without a position. NULL points when the document came without its records. */
    static function from_fit( array $doc ) : array {
        $sessions = $doc['messages']['session'] ?? [];
        $columns = isset( $doc['records'] ) ? $doc['records']['columns'] ?? [] : null;
        $rows = [];
        foreach( $sessions as $index => $session ){
            $start = ActivityMetrics::num( $session['start_time'] ?? null );
            $track = $columns === null ? null : self::session_track( $session, $columns, $doc['messages']['event'] ?? [], count( $sessions ) == 1 );
            $nodes = $track['nodes'] ?? [];
            $box = array_fill_keys( [ 'min_lat', 'max_lat', 'min_lon', 'max_lon' ], null );
            if( $nodes ){
                foreach( [ 'lat', 'lon' ] as $c ){
                    $values = array_column( $nodes, $c );
                    $box["min_$c"] = min( $values ) / self::DEGREE;
                    $box["max_$c"] = max( $values ) / self::DEGREE;
                }
            }
            $rows[] = [
                'session_index' => $index,
                'start_time' => $start === null ? null : intval( $start ),
                'tracks_version' => self::VERSION,
                'points' => $columns === null ? null : ( $nodes ? self::encoded( $track ) : '' ),
            ] + $box;
        }
        return $rows;
    }

    /**
     * @return array|null flags: HAS_*; nodes: the points, each with t (seconds from the start of the session, pauses
     *         included), lat, lon (in DEGREE, the longitude without a jump at 180), hole (no line from the one before)
     *         and running totals: distance (m), active, moving, hr_s, power_s (seconds: the timer's, in movement, with
     *         a value), hr (beats per minute x s), power (W x s). NULL when no line was recorded
     */
    static function session_track( array $session, array $columns, array $events, bool $single ) : ?array {
        $records = ActivityMetrics::session_records( $session, $columns, $events, $single );
        if( $records === null ){
            return null;
        }
        $keep = $records['keep'];
        $lats = $columns['position_lat'] ?? [];
        $lons = $columns['position_long'] ?? [];
        $moving = ActivityMetrics::moving_seconds( $session, $columns, $records );
        $hr = $columns['heart_rate'] ?? [];
        $power = $columns['power'] ?? [];
        $total = [ 'active' => 0, 'moving' => 0, 'hr_s' => 0, 'hr' => 0, 'power_s' => 0, 'power' => 0 ];
        $clock = [];
        $found = [];
        foreach( $keep as $k => $i ){
            $active = $records['active'][$k];
            $weight = min( $active, self::MAX_WEIGHT_S );
            $total['active'] += $active;
            $total['moving'] += $moving[$k] ?? 0;
            $v = $hr[$i] ?? null;
            if( is_numeric( $v ) && $v > 0 ){ // 0: no contact
                $total['hr_s'] += $weight;
                $total['hr'] += $v * $weight;
            }
            $v = $power[$i] ?? null;
            if( is_numeric( $v ) && $v >= 0 && $v <= ActivityEfforts::MAX_POWER ){
                $total['power_s'] += $weight;
                $total['power'] += $v * $weight;
            }
            $clock[] = $total['active'];
            $lat = $lats[$i] ?? null;
            $lon = $lons[$i] ?? null;
            if( is_numeric( $lat ) && is_numeric( $lon ) && abs( $lat ) <= 90 && abs( $lon ) <= 180 && ( $lat != 0 || $lon != 0 ) ){
                $found[] = [ 'k' => $k, 't' => $columns['timestamp'][$i] - $session['start_time'], 'lat' => $lat, 'lon' => $lon, 'hole' => 0 ] + $total;
            }
        }
        $nodes = self::thinned( $found );
        if( count( $nodes ) < 2 ){
            return null;
        }
        $distances = self::distances( $columns, $keep, $clock );
        $along = 0;
        foreach( $nodes as $n => $node ){
            if( $n > 0 ){
                [ $x, $y ] = self::metres( $nodes[$n-1], $node );
                $along += sqrt( $x * $x + $y * $y );
            }
            // Without one of the device, along the line
            $nodes[$n]['distance'] = $distances === null ? $along : $distances[$node['k']];
        }
        return [
            // 0 W in every record is a device without a power meter
            'flags' => ( $moving === null ? 0 : self::HAS_MOVING ) | ( $total['hr'] > 0 ? self::HAS_HR : 0 ) | ( $total['power'] > 0 ? self::HAS_POWER : 0 ),
            'nodes' => self::whole( $nodes ),
        ];
    }

    /** [east, north] from one position to another, the short way round */
    private static function metres( array $from, array $to ) : array {
        $lon = $to['lon'] - $from['lon'];
        $lon -= 360 * round( $lon / 360 );
        return [ $lon * cos( deg2rad( $from['lat'] ) ) * self::METRES_PER_DEGREE, ( $to['lat'] - $from['lat'] ) * self::METRES_PER_DEGREE ];
    }

    /**
     * The positions that are needed to draw the line and to know when someone was where. From the last one kept,
     * every one left out allows only some speeds to the next one: those that pass within TOLERANCE_M of it at its
     * time. That is a range, so each position is looked at once, however long someone stands still.
     */
    private static function thinned( array $found ) : array {
        $nodes = [];
        $last = null;
        $before = null;
        $any = [ -INF, INF, -INF, INF ];
        foreach( $found as $p ){
            if( $last !== null ){
                [ $x, $y ] = self::metres( $before, $p );
                $jump = sqrt( $x * $x + $y * $y );
                $seconds = $p['t'] - $before['t'];
                $p['hole'] = $jump > self::HOLE_M && ( $seconds > self::MAX_WEIGHT_S || $jump > self::MAX_SPEED * $seconds ) ? 1 : 0;
                [ $x, $y ] = self::metres( $last, $p );
                $s = $p['t'] - $last['t'];
                if( $before !== $last && ( $p['hole'] || $x < $range[0] * $s || $x > $range[1] * $s || $y < $range[2] * $s || $y > $range[3] * $s ) ){
                    $nodes[] = $last = $before;
                    $range = $any;
                    [ $x, $y ] = self::metres( $last, $p );
                    $s = $p['t'] - $last['t'];
                }
                if( ! $p['hole'] && $x * $x + $y * $y < self::SPACING_M * self::SPACING_M ){
                    $range = [ max( $range[0], ( $x - self::TOLERANCE_M ) / $s ), min( $range[1], ( $x + self::TOLERANCE_M ) / $s ),
                               max( $range[2], ( $y - self::TOLERANCE_M ) / $s ), min( $range[3], ( $y + self::TOLERANCE_M ) / $s ) ];
                    $before = $p;
                    continue;
                }
            }
            $nodes[] = $last = $before = $p;
            $range = $any;
        }
        if( $before !== $last ){
            $nodes[] = $before;
        }
        return $nodes;
    }

    /** The device's distance at each record, in proportion to the timer's time where it is missing. NULL when it never
     *  changes: it wasn't measured */
    private static function distances( array $columns, array $keep, array $clock ) : ?array {
        $column = ActivityMetrics::column( $columns, 'distance' );
        $out = [];
        $before = null;
        $furthest = 0;
        foreach( $keep as $k => $i ){
            $d = $column[$i] ?? null;
            if( ! is_numeric( $d ) ){
                $out[] = $furthest;
                continue;
            }
            $d = max( $d, $furthest ); // never backwards
            for( $j = $before === null ? 0 : $before + 1; $j < $k; $j++ ){
                $ran = $clock[$k] - $clock[$before ?? 0];
                $out[$j] = $before === null ? $d : $furthest + ( $ran > 0 ? ( $d - $furthest ) * ( $clock[$j] - $clock[$before] ) / $ran : 0 );
            }
            $out[] = $furthest = $d;
            $before = $k;
        }
        return $before !== null && $out[count( $out )-1] > $out[0] ? $out : null;
    }

    /** Whole numbers, and longitudes that go on over 180 instead of jumping, from a smallest one in [-180, 180) */
    private static function whole( array $nodes ) : array {
        $turn = 360 * self::DEGREE;
        $lon = null;
        $smallest = INF;
        foreach( $nodes as $n => $node ){
            unset( $node['k'] );
            $node['lat'] *= self::DEGREE;
            $node['lon'] *= self::DEGREE;
            // Not round(): PHP 8.4 changed it for a value just under a half
            $node = array_map( function( $v ){ return intval( floor( $v + 0.5 ) ); }, $node );
            if( $lon !== null ){
                $node['lon'] -= $turn * intval( round( ( $node['lon'] - $lon ) / $turn ) );
            }
            $lon = $node['lon'];
            $smallest = min( $smallest, $lon );
            $nodes[$n] = $node;
        }
        $shift = $turn * intval( floor( ( $smallest + $turn / 2 ) / $turn ) );
        foreach( $nodes as $n => $node ){
            $nodes[$n]['lon'] -= $shift;
        }
        return $nodes;
    }

    /**
     * The track as bytes, compressed (zlib): the FORMAT, the flags and the first point's t, lat, lon and distance (4
     * bytes each, the lowest first), then column by column the difference of each point with the one before, plus BIAS:
     * all the lowest bytes, then all the second ones... so that what hardly changes takes no room. The columns: t, lat,
     * lon, distance, hole (as it is), paused seconds; then for each flag seconds not in movement; seconds without a heart
     * rate, bpm x s; seconds without a power, W x s. Totals count from the first point.
     */
    static function encoded( array $track ) : string {
        [ 'flags' => $flags, 'nodes' => $nodes ] = $track;
        $first = $nodes[0];
        $columns = array_fill( 0, 11, [] );
        for( $n = 1; $n < count( $nodes ); $n++ ){
            $d = [];
            foreach( $nodes[$n] as $c => $v ){
                $d[$c] = $v - $nodes[$n-1][$c];
            }
            foreach( [ $d['t'], $d['lat'], $d['lon'], $d['distance'], $nodes[$n]['hole'], $d['t'] - $d['active'], $d['active'] - $d['moving'],
                       $d['active'] - $d['hr_s'], $d['hr'], $d['active'] - $d['power_s'], $d['power'] ] as $c => $v ){
                $columns[$c][] = $v + self::BIAS;
            }
        }
        foreach( [ 6 => self::HAS_MOVING, 7 => self::HAS_HR, 8 => self::HAS_HR, 9 => self::HAS_POWER, 10 => self::HAS_POWER ] as $c => $flag ){
            if( ! ( $flags & $flag ) ){
                unset( $columns[$c] );
            }
        }
        $bytes = pack( 'CCVVVV', self::FORMAT, $flags, $first['t'], $first['lat'], $first['lon'], $first['distance'] );
        foreach( $columns as $column ){
            foreach( [ 0, 8, 16, 24 ] as $shift ){
                $bytes .= pack( 'C*', ...array_map( function( $v ) use ( $shift ){ return $v >> $shift & 255; }, $column ) );
            }
        }
        return gzcompress( $bytes, 9 );
    }
}
