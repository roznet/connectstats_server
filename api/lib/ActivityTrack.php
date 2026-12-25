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
 * The light track of a FIT file: about one point every SPACING_M metres, with running totals, so that every pass
 * over a point or a section can be found without opening FIT files (designs/best-efforts.md, "Sections"). Input is
 * the `fitjson activity` document with its records, as for ActivityEfforts.
 *
 * Pure: no database, no I/O. GarminProcess::save_activity_track() stores the rows, and the MCP service reads them
 * (mcp_server/connectstats_mcp/sections.py, which decodes `points` the same way as decode() here).
 *
 * Averages come from differences of running totals, so they are those of every record between two stored points,
 * weighted as in get_interval_stats: a record stands for the timer's time since the one before, up to MAX_WEIGHT_S.
 * A missing value adds nothing, and the seconds that had one are counted too.
 *
 * What is computed is proved by setup/track_cases/, which the MCP tests read as well.
 * Bump VERSION when what is stored changes: the history job refills older rows (McpHistory::again()).
 */
class ActivityTrack {

    const VERSION = 1;

    /** A point is kept once this far from the one kept before */
    const SPACING_M = 25;
    /** Or where the track turns back by more than this before it: the end of a U-turn isn't cut off */
    const TURN_M = 10;
    /** No line between two positions further apart in time: a tunnel or a lost signal would give a false pass */
    const LONGEST_HOLE_S = 30;
    /** A value says nothing about a longer hole in the recording: MAX_WEIGHT_S of the streams */
    const MAX_WEIGHT_S = 30;
    const EARTH_M = 6371008.8;

    /**
     * What each point holds, in the order it is stored, and the step it is stored in. Each value is rounded once to a
     * whole number of steps (a total is rounded, never added up rounded), so decoding gives it back exactly. The steps
     * keep a pass's averages within 0.1 (bpm, W) and its times within a second, and a ride of 17 km in 3 KB.
     */
    const FIELDS = [
        'offset_s' => 1,        // since the start of the session, pauses included, as get_interval_stats
        'lat' => 0.00001,       // degrees: 1.1 m
        'lon' => 0.00001,
        'distance_m' => 1,      // the device's distance, or along the positions when it has none
        'moving_s' => 1,        // the rest are running totals from the start of the session
        'hr' => 10,             // bpm x seconds
        'hr_s' => 1,            // seconds that had a heart rate
        'power' => 10,          // W x seconds
        'power_s' => 1,         // seconds that had a power
        'piece' => 1,           // holes before this point: no line joins two points of different pieces
    ];

    /** Columns of `activity_tracks` (GarminProcess::ensure_schema()) */
    const COLUMNS = [
        'file_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'session_index' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'start_time' => 'BIGINT(20) UNSIGNED',
        'track_version' => 'SMALLINT UNSIGNED NOT NULL',
        // 0: no position recorded (indoor, trainer). NULL: the records couldn't be read, so nothing is known
        'point_count' => 'INT UNSIGNED',
        // The box around the points. NULL without one
        'min_lat' => 'DOUBLE',
        'max_lat' => 'DOUBLE',
        'min_lon' => 'DOUBLE',
        'max_lon' => 'DOUBLE',
        // encode(): '' without a position, NULL when nothing is known
        'points' => 'MEDIUMBLOB',
        'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ];
    const KEYS = [
        'PRIMARY KEY (`file_id`, `session_index`)',
        'INDEX `user_start` (`cs_user_id`, `start_time`)',
    ];

    /**
     * One row per session. Without the records (not parsed, or damaged), every row says that nothing is known.
     */
    static function from_fit( array $doc ) : array {
        $sessions = $doc['messages']['session'] ?? [];
        $columns = isset( $doc['records'] ) ? $doc['records']['columns'] ?? [] : null;
        $rows = [];
        foreach( $sessions as $index => $session ){
            $start = is_array( $session ) ? ActivityMetrics::num( $session['start_time'] ?? null ) : null;
            // A session that isn't one throws, as for the best efforts: the caller then saves that nothing is known
            $points = $columns === null ? null : self::session_points( $session, $columns, $doc['messages']['event'] ?? [], count( $sessions ) == 1 );
            $row = [
                'session_index' => $index,
                'start_time' => $start === null ? null : intval( $start ),
                'track_version' => self::VERSION,
                'point_count' => $points === null ? null : count( $points ),
                'min_lat' => null, 'max_lat' => null, 'min_lon' => null, 'max_lon' => null,
                'points' => $points === null ? null : ( count( $points ) ? self::encode( $points ) : '' ),
            ];
            if( $points ){
                $lats = array_column( $points, 'lat' );
                $lons = array_column( $points, 'lon' );
                $row = array_merge( $row, [ 'min_lat' => min( $lats ), 'max_lat' => max( $lats ), 'min_lon' => min( $lons ), 'max_lon' => max( $lons ) ] );
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * The points of a session, as FIELDS, rounded as they are stored. [] when no position was recorded.
     */
    static function session_points( array $session, array $columns, array $events, bool $single ) : array {
        $records = ActivityMetrics::session_records( $session, $columns, $events, $single );
        $lats = $columns['position_lat'] ?? [];
        $lons = $columns['position_long'] ?? [];
        if( $records === null || ! $lats || ! $lons ){
            return [];
        }
        $times = $columns['timestamp'];
        $start = $session['start_time'];
        $value = function( array $column, int $i, float $min, float $max ){
            $v = $column[$i] ?? null;
            return is_int( $v ) || is_float( $v ) ? ( $v >= $min && $v <= $max ? floatval( $v ) : null ) : null;
        };

        // What counts as moving: the rule of moving_s (ActivityMetrics::moving_time()), the timer's time when the
        // sport has none or when neither speed nor distance was measured
        $timer_only = ( $session['sport'] ?? null ) === 'running' && ( $session['sub_sport'] ?? null ) !== 'trail';
        [ $at_least, $climbs ] = ActivityMetrics::moving_rule( $session );
        $moves = $timer_only ? null : ActivityMetrics::moves( $columns, $records, $at_least ?? ActivityMetrics::MOVING_ON_FOOT, $climbs );

        $power_column = $columns['power'] ?? [];
        $has_power = false;
        foreach( $records['keep'] as $i ){
            $has_power = $has_power || ( $value( $power_column, $i, 0, INF ) ?? 0 ) > 0;
        }
        $distance_column = ActivityMetrics::column( $columns, 'distance' );
        $device_distance = false;
        foreach( $records['keep'] as $i ){
            $device_distance = $device_distance || $value( $distance_column, $i, 0, INF ) !== null;
        }

        $points = [];
        $totals = [ 'moving_s' => 0.0, 'hr' => 0.0, 'hr_s' => 0.0, 'power' => 0.0, 'power_s' => 0.0 ];
        $distance = 0.0;
        $piece = 0;
        $last = null;     // the last record with a position: [offset, lat, lon, point]
        $kept = null;     // the last point kept
        $far = null;      // the furthest record from it since: [metres, point]
        foreach( $records['keep'] as $k => $i ){
            $weight = min( $records['active'][$k], self::MAX_WEIGHT_S );
            if( ( $hr = $value( $columns['heart_rate'] ?? [], $i, 1, 255 ) ) !== null ){
                $totals['hr'] += $hr * $weight;
                $totals['hr_s'] += $weight;
            }
            if( $has_power && ( $power = $value( $power_column, $i, 0, INF ) ) !== null ){
                $totals['power'] += $power * $weight;
                $totals['power_s'] += $weight;
            }
            if( $moves === null || ( $moves[$k] ?? false ) ){
                $totals['moving_s'] += $records['active'][$k];
            }
            if( $device_distance && ( $d = $value( $distance_column, $i, 0, INF ) ) !== null ){
                $distance = max( $distance, $d ); // never backwards
            }
            $lat = $value( $lats, $i, -90, 90 );
            $lon = $value( $lons, $i, -180, 180 );
            if( $lat === null || $lon === null || ( $lat == 0 && $lon == 0 ) ){
                continue;
            }
            $offset = $times[$i] - $start;
            if( ! $device_distance && $last !== null ){
                $distance += self::metres( $last[1], $last[2], $lat, $lon );
            }
            $point = self::point( [ 'offset_s' => $offset, 'lat' => $lat, 'lon' => $lon, 'distance_m' => $distance, 'piece' => $piece ] + $totals );
            if( $last !== null && $offset - $last[0] > self::LONGEST_HOLE_S ){
                // A hole: the piece before ends where its positions end, and no line crosses it
                if( $kept !== $last[3] ){
                    $points[] = $last[3];
                }
                $piece += 1;
                $point['piece'] = $piece;
                $points[] = $kept = $point;
                $far = null;
            }else if( $kept === null ){
                $points[] = $kept = $point;
            }else{
                $metres = self::metres( $kept['lat'], $kept['lon'], $lat, $lon );
                if( $far !== null && $far[0] - $metres > self::TURN_M ){
                    $points[] = $kept = $far[1];
                    $metres = self::metres( $kept['lat'], $kept['lon'], $lat, $lon );
                    $far = null;
                }
                if( $metres >= self::SPACING_M ){
                    $points[] = $kept = $point;
                    $far = null;
                }else if( $far === null || $metres > $far[0] ){
                    $far = [ $metres, $point ];
                }
            }
            $last = [ $offset, $lat, $lon, $point ];
        }
        if( $last !== null && $kept !== $last[3] ){
            $points[] = $last[3];
        }
        return $points;
    }

    /** As it will be read back: each field rounded to its step */
    private static function point( array $values ) : array {
        $point = [];
        foreach( self::FIELDS as $field => $step ){
            $point[$field] = intval( round( $values[$field] / $step ) ) * $step;
        }
        return $point;
    }

    /** Great-circle distance, also across the 180° meridian */
    static function metres( float $lat1, float $lon1, float $lat2, float $lon2 ) : float {
        $p1 = deg2rad( $lat1 );
        $p2 = deg2rad( $lat2 );
        $a = sin( ( $p2 - $p1 ) / 2 ) ** 2 + cos( $p1 ) * cos( $p2 ) * sin( deg2rad( $lon2 - $lon1 ) / 2 ) ** 2;
        return 2 * self::EARTH_M * asin( min( 1, sqrt( $a ) ) );
    }

    /**
     * zlib of: the number of points (unsigned 32 bit, little endian), then each field of FIELDS in turn, for every
     * point the difference from the point before (signed 32 bit, little endian), in steps of the field. Plain 32 bit
     * rather than smaller codes: the MCP decodes hundreds of tracks per question, and struct does it in C.
     */
    static function encode( array $points ) : string {
        $data = pack( 'V', count( $points ) );
        foreach( self::FIELDS as $field => $step ){
            $before = 0;
            $deltas = [];
            foreach( $points as $point ){
                $v = intval( round( $point[$field] / $step ) );
                $deltas[] = $v - $before;
                $before = $v;
            }
            $data .= pack( 'V*', ...$deltas );
        }
        return gzcompress( $data, 9 );
    }

    /** The points of encode(), NULL if it can't be read */
    static function decode( ?string $blob ) : ?array {
        if( $blob === null ){
            return null;
        }
        if( $blob === '' ){
            return [];
        }
        $data = @gzuncompress( $blob );
        if( $data === false || strlen( $data ) < 4 ){
            return null;
        }
        $n = unpack( 'V', $data )[1];
        if( strlen( $data ) != 4 + 4 * $n * count( self::FIELDS ) ){
            return null;
        }
        $points = array_fill( 0, $n, [] );
        $at = 4;
        foreach( self::FIELDS as $field => $step ){
            $v = 0;
            foreach( $n ? array_values( unpack( 'V*', substr( $data, $at, 4 * $n ) ) ) : [] as $k => $delta ){
                $v += $delta >= 0x80000000 ? $delta - 0x100000000 : $delta;
                $points[$k][$field] = $v * $step;
            }
            $at += 4 * $n;
        }
        return $points;
    }
}
