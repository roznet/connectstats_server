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
 * One compact row per session of a FIT file, for stats over time (designs/health-mcp.md,
 * "Stats over time"). Input is the `fitjson activity` document (schema 1), with its records for `moving_s`:
 * FIT names, FIT units (m, s, m/s), enums as names, times as UTC epoch seconds.
 *
 * Pure: no database, no I/O. GarminProcess::save_activity_metrics() stores the rows.
 *
 * What a row holds, and where it comes from:
 * - sport, sub_sport, sport_name: `session` (`sport_profile_name`, else `sport.name`)
 * - device: the `creator` device_info (`garmin_product`, else manufacturer)
 * - hr_source: 'strap' when an external heart rate device is listed in device_info
 *   (ANT+ or BLE), 'wrist' when the watch lists its wrist sensor (`whr`), 'unknown' when
 *   the session has heart rate but neither is listed (older devices), NULL without heart rate
 * - sensors: external devices (ANT+/BLE), JSON [{type, manufacturer, product}]
 * - aerobic_te, anaerobic_te, training_load: `total_training_effect`,
 *   `total_anaerobic_training_effect`, `training_load_peak`
 * - climb_split_* / descent_split_*: the watch's `ascent_split` / `descent_split` messages (ski touring,
 *   hiking with climb splits): time, ascent or descent, and the watch's average vertical
 *   speed (time-weighted over the splits) in m/h
 * - splits: per split_type {count, time_s, distance_m, ascent_m, descent_m, avg_hr}
 * - hr_zones / power_zones: the session's `time_in_zone` {calc, bounds, seconds}. Zones of
 *   laps, splits and sets are left out (split zones are not in seconds on recent watches)
 * - active_sets, total_reps: strength `set` messages of type active
 * - moving_s: time in movement, by a rule per sport (moving_time()), from the records. NULL without
 *   records and for sports without a rule. Since version 2; version 3 leaves stops out of trail runs,
 *   version 4 gives NULL rather than 0 when neither speed nor distance was measured
 * - best_efforts: always NULL. The curves are in `activity_efforts` (ActivityEfforts.php)
 *
 * Bump VERSION when a definition changes: reprocess_activity_metrics.php refills older rows.
 */
class ActivityMetrics {

    const VERSION = 4;

    /** Moving is at least this fast, in m/s. Cycling: up to 5% below Strava on 26 rides */
    const MOVING_CYCLING = 0.5;
    /** Trail running: within 2% of Strava on four runs. No vertical rule: it would hide the short stops of a climb */
    const MOVING_TRAIL = 0.5;
    const MOVING_ON_FOOT = 0.3;
    /** or, on foot, climbs or descends this fast: a steep climb on skis is slow on the map. 3 m in a minute */
    const MOVING_VERTICAL = 0.05;
    const VERTICAL_WINDOW_S = 60;
    /** Beyond this between two records, a speed at the end says nothing: distance over time does */
    const LONGEST_STEP_S = 30;
    const ON_FOOT = [ 'hiking', 'walking', 'mountaineering', 'snowshoeing', 'cross_country_skiing' ];

    /**
     * Columns of `activity_metrics` (GarminProcess::ensure_schema()). The keys are in KEYS.
     * DECIMAL rather than FLOAT so readers get the values as written (0.689, not 0.68900001).
     */
    const COLUMNS = [
        'file_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'session_index' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
        'cs_user_id' => 'BIGINT(20) UNSIGNED',
        'metrics_version' => 'SMALLINT UNSIGNED',
        'start_time' => 'BIGINT(20) UNSIGNED',
        'local_offset_s' => 'INT',
        'sport' => 'VARCHAR(48)',
        'sub_sport' => 'VARCHAR(48)',
        'sport_name' => 'VARCHAR(64)',
        'device' => 'VARCHAR(64)',
        'hr_source' => 'VARCHAR(16)',
        'sensors' => 'TEXT',
        'duration_s' => 'DECIMAL(9,1)',
        'elapsed_s' => 'DECIMAL(9,1)',
        'distance_m' => 'DECIMAL(10,1)',
        'ascent_m' => 'DECIMAL(7,1)',
        'descent_m' => 'DECIMAL(7,1)',
        'avg_hr' => 'SMALLINT UNSIGNED',
        'max_hr' => 'SMALLINT UNSIGNED',
        'avg_power' => 'SMALLINT UNSIGNED',
        'normalized_power' => 'SMALLINT UNSIGNED',
        'intensity_factor' => 'DECIMAL(5,3)',
        'training_stress_score' => 'DECIMAL(6,1)',
        'aerobic_te' => 'DECIMAL(3,1)',
        'anaerobic_te' => 'DECIMAL(3,1)',
        'training_load' => 'DECIMAL(7,1)',
        'climb_split_time_s' => 'DECIMAL(9,1)',
        'climb_split_m' => 'DECIMAL(7,1)',
        'climb_split_rate_mh' => 'SMALLINT',
        'descent_split_time_s' => 'DECIMAL(9,1)',
        'descent_split_m' => 'DECIMAL(7,1)',
        'descent_split_rate_mh' => 'SMALLINT',
        'splits' => 'TEXT',
        'hr_zones' => 'TEXT',
        'power_zones' => 'TEXT',
        'active_sets' => 'SMALLINT UNSIGNED',
        'total_reps' => 'INT UNSIGNED',
        'moving_s' => 'DECIMAL(9,1)',
        'best_efforts' => 'MEDIUMTEXT',
        'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ];

    /** Keys of the table, created with it. */
    const KEYS = [
        'PRIMARY KEY (`file_id`, `session_index`)',
        'INDEX `user_start` (`cs_user_id`, `start_time`)',
    ];

    /**
     * Values a column can hold, [min, max]. Anything outside (a device writing garbage, an
     * unset field read as its maximum) becomes NULL rather than failing the insert.
     */
    const RANGES = [
        'session_index' => [ 0, 65535 ],
        'local_offset_s' => [ -50400, 50400 ],
        'duration_s' => [ 0, 99999999 ],
        'elapsed_s' => [ 0, 99999999 ],
        'distance_m' => [ 0, 999999999 ],
        'ascent_m' => [ 0, 999999 ],
        'descent_m' => [ 0, 999999 ],
        'avg_hr' => [ 1, 255 ],
        'max_hr' => [ 1, 255 ],
        'avg_power' => [ 0, 65535 ],
        'normalized_power' => [ 0, 65535 ],
        'intensity_factor' => [ 0, 99 ],
        'training_stress_score' => [ 0, 99999 ],
        'aerobic_te' => [ 0, 5 ],
        'anaerobic_te' => [ 0, 5 ],
        'training_load' => [ 0, 999999 ],
        'climb_split_time_s' => [ 0, 99999999 ],
        'climb_split_m' => [ 0, 999999 ],
        'climb_split_rate_mh' => [ -32768, 32767 ],
        'descent_split_time_s' => [ 0, 99999999 ],
        'descent_split_m' => [ 0, 999999 ],
        'descent_split_rate_mh' => [ -32768, 32767 ],
        'active_sets' => [ 0, 65535 ],
        'total_reps' => [ 0, 4294967295 ],
        'moving_s' => [ 0, 99999999 ],
    ];

    /**
     * Rows for every session in the document, in session order. Empty when the file has
     * no session (not an activity, or a broken file).
     */
    static function from_fit( array $doc ) : array {
        $messages = $doc['messages'] ?? [];
        $sessions = $messages['session'] ?? [];
        if( count( $sessions ) == 0 ){
            return [];
        }
        $single = count( $sessions ) == 1;

        $local_offset = self::local_offset( $messages['activity'][0] ?? [] );
        $devices = self::devices( $messages['device_info'] ?? [] );
        $sport_message = $messages['sport'] ?? [];

        $rows = [];
        foreach( $sessions as $index => $session ){
            $start = self::num( $session['start_time'] ?? null );
            $elapsed = self::num( $session['total_elapsed_time'] ?? null );
            // Splits and sets belong to the session they start in. One session: all of them,
            // whatever their times say (some devices write odd timestamps on summaries).
            $in_session = function( $message ) use ( $single, $start, $elapsed ){
                if( $single ){
                    return true;
                }
                $t = self::num( $message['start_time'] ?? null );
                if( $t === null || $start === null ){
                    return false;
                }
                return $t >= $start && ( $elapsed === null || $t < $start + $elapsed );
            };
            $splits = array_values( array_filter( $messages['split'] ?? [], $in_session ) );
            $sets = array_values( array_filter( $messages['set'] ?? [], $in_session ) );

            $sport_name = $session['sport_profile_name'] ?? ( $sport_message[$index]['name'] ?? ( $single ? ( $sport_message[0]['name'] ?? null ) : null ) );

            $split_summary = self::split_summary( $splits );
            $climb = self::climb( $splits, 'ascent_split', 'total_ascent' );
            $descent = self::climb( $splits, 'descent_split', 'total_descent' );
            $strength = self::strength( $sets );

            $rows[] = [
                'session_index' => $index,
                'metrics_version' => self::VERSION,
                'start_time' => self::int( $start ),
                'local_offset_s' => $local_offset,
                'sport' => self::str( $session['sport'] ?? null, 48 ),
                'sub_sport' => self::str( $session['sub_sport'] ?? null, 48 ),
                'sport_name' => self::str( $sport_name, 64 ),
                'device' => self::str( $devices['creator'], 64 ),
                'hr_source' => self::hr_source( $session, $devices ),
                'sensors' => count( $devices['external'] ) ? json_encode( $devices['external'] ) : null,
                'duration_s' => self::num( $session['total_timer_time'] ?? null ),
                'elapsed_s' => $elapsed,
                'distance_m' => self::num( $session['total_distance'] ?? null ),
                'ascent_m' => self::num( $session['total_ascent'] ?? null ),
                'descent_m' => self::num( $session['total_descent'] ?? null ),
                'avg_hr' => self::num( $session['avg_heart_rate'] ?? null ),
                'max_hr' => self::num( $session['max_heart_rate'] ?? null ),
                'avg_power' => self::num( $session['avg_power'] ?? null ),
                'normalized_power' => self::num( $session['normalized_power'] ?? null ),
                'intensity_factor' => self::num( $session['intensity_factor'] ?? null ),
                'training_stress_score' => self::num( $session['training_stress_score'] ?? null ),
                'aerobic_te' => self::num( $session['total_training_effect'] ?? null ),
                'anaerobic_te' => self::num( $session['total_anaerobic_training_effect'] ?? null ),
                'training_load' => self::round( self::num( $session['training_load_peak'] ?? null ), 1 ),
                'climb_split_time_s' => $climb['time_s'],
                'climb_split_m' => $climb['m'],
                'climb_split_rate_mh' => $climb['rate_mh'],
                'descent_split_time_s' => $descent['time_s'],
                'descent_split_m' => $descent['m'],
                'descent_split_rate_mh' => $descent['rate_mh'],
                'splits' => count( $split_summary ) ? json_encode( $split_summary ) : null,
                'hr_zones' => self::zones( $messages['time_in_zone'] ?? [], $index, 'hr' ),
                'power_zones' => self::zones( $messages['time_in_zone'] ?? [], $index, 'power' ),
                'active_sets' => $strength['active_sets'],
                'total_reps' => $strength['total_reps'],
                'moving_s' => self::round( self::moving_time( $session, $doc['records']['columns'] ?? [], $messages['event'] ?? [], $single ), 1 ),
                'best_efforts' => null,
            ];
        }
        return array_map( [ self::class, 'in_range' ], $rows );
    }

    /** NULL for any value outside its column's range (RANGES). */
    static function in_range( array $row ) : array {
        foreach( self::RANGES as $column => [ $min, $max ] ){
            $v = $row[$column] ?? null;
            if( $v !== null && ( $v < $min || $v > $max ) ){
                $row[$column] = null;
            }
        }
        return $row;
    }

    /** Local time minus UTC, from the `activity` message, rounded to the quarter hour. */
    static function local_offset( array $activity ) : ?int {
        $local = self::num( $activity['local_timestamp'] ?? null );
        $utc = self::num( $activity['timestamp'] ?? null );
        if( $local === null || $utc === null ){
            return null;
        }
        $offset = intval( round( ( $local - $utc ) / 900 ) * 900 );
        // Beyond any real time zone: a device without a clock set
        return abs( $offset ) <= 14 * 3600 ? $offset : null;
    }

    /**
     * Devices of the file, one per device_index (the latest message wins, as
     * `fitjson --no-records` 2.1.1 does; older output repeats them).
     * Returns ['creator' => name or null, 'local' => [types], 'external' => [{type, manufacturer, product}]].
     */
    static function devices( array $device_infos ) : array {
        $by_index = [];
        foreach( $device_infos as $info ){
            $key = strval( $info['device_index'] ?? count( $by_index ) );
            $by_index[$key] = array_merge( $by_index[$key] ?? [], $info );
        }
        $creator = null;
        $local = [];
        $external = [];
        foreach( $by_index as $key => $info ){
            if( $key === 'creator' ){
                $creator = $info['garmin_product'] ?? ( $info['product_name'] ?? ( $info['manufacturer'] ?? null ) );
                continue;
            }
            $source = $info['source_type'] ?? null;
            $type = $info['antplus_device_type'] ?? ( $info['ble_device_type'] ?? ( $info['local_device_type'] ?? ( $info['device_type'] ?? null ) ) );
            if( $source === 'local' ){
                if( $type !== null ){
                    $local[] = strval( $type );
                }
            }else if( $source === 'antplus' || $source === 'bluetooth_low_energy' || $source === 'bluetooth' || $source === 'ant' ){
                $external[] = array_filter( [
                    'type' => $type !== null ? strval( $type ) : null,
                    'manufacturer' => $info['manufacturer'] ?? null,
                    'product' => $info['garmin_product'] ?? ( $info['product_name'] ?? null ),
                ], function( $v ){ return $v !== null; } );
            }
        }
        return [ 'creator' => $creator !== null ? strval( $creator ) : null, 'local' => $local, 'external' => $external ];
    }

    static function hr_source( array $session, array $devices ) : ?string {
        // First: a paired strap that recorded nothing is not a source
        if( ! isset( $session['avg_heart_rate'] ) ){
            return null;
        }
        foreach( $devices['external'] as $device ){
            if( ( $device['type'] ?? null ) === 'heart_rate' ){
                return 'strap';
            }
        }
        return in_array( 'whr', $devices['local'], true ) ? 'wrist' : 'unknown';
    }

    /** Per split_type: count, time, distance, ascent, descent and time-weighted average heart rate. */
    static function split_summary( array $splits ) : array {
        $summary = [];
        $hr_weight = [];
        foreach( $splits as $split ){
            $type = strval( $split['split_type'] ?? 'unknown' );
            $s = $summary[$type] ?? [ 'count' => 0, 'time_s' => 0.0, 'distance_m' => 0.0, 'ascent_m' => 0.0, 'descent_m' => 0.0 ];
            $time = self::num( $split['total_timer_time'] ?? ( $split['total_elapsed_time'] ?? null ) ) ?? 0.0;
            $s['count'] += 1;
            $s['time_s'] += $time;
            $s['distance_m'] += self::num( $split['total_distance'] ?? null ) ?? 0.0;
            $s['ascent_m'] += self::num( $split['total_ascent'] ?? null ) ?? 0.0;
            $s['descent_m'] += self::num( $split['total_descent'] ?? null ) ?? 0.0;
            $hr = self::num( $split['avg_heart_rate'] ?? null );
            if( $hr !== null && $time > 0 ){
                $hr_weight[$type] = ( $hr_weight[$type] ?? [ 0.0, 0.0 ] );
                $hr_weight[$type][0] += $hr * $time;
                $hr_weight[$type][1] += $time;
            }
            $summary[$type] = $s;
        }
        foreach( $summary as $type => $s ){
            foreach( [ 'time_s', 'distance_m', 'ascent_m', 'descent_m' ] as $k ){
                $s[$k] = self::round( $s[$k], 1 );
            }
            if( isset( $hr_weight[$type] ) && $hr_weight[$type][1] > 0 ){
                $s['avg_hr'] = intval( round( $hr_weight[$type][0] / $hr_weight[$type][1] ) );
            }
            $summary[$type] = $s;
        }
        ksort( $summary );
        return $summary;
    }

    /**
     * Totals of the splits of one type (`ascent_split` or `descent_split`): time, metres
     * climbed (or descended), and the watch's `avg_vert_speed` averaged over time, in m/h
     * (positive up). All NULL when the file has no split of that type.
     */
    static function climb( array $splits, string $type, string $field ) : array {
        $time = 0.0;
        $metres = 0.0;
        $speed_time = 0.0;
        $speed_sum = 0.0;
        $found = false;
        foreach( $splits as $split ){
            if( ( $split['split_type'] ?? null ) !== $type ){
                continue;
            }
            $found = true;
            $t = self::num( $split['total_timer_time'] ?? ( $split['total_elapsed_time'] ?? null ) ) ?? 0.0;
            $time += $t;
            $metres += self::num( $split[$field] ?? null ) ?? 0.0;
            $v = self::num( $split['avg_vert_speed'] ?? null );
            if( $v !== null && $t > 0 ){
                $speed_sum += $v * $t;
                $speed_time += $t;
            }
        }
        if( ! $found ){
            return [ 'time_s' => null, 'm' => null, 'rate_mh' => null ];
        }
        return [
            'time_s' => self::round( $time, 1 ),
            'm' => self::round( $metres, 1 ),
            'rate_mh' => $speed_time > 0 ? self::round( $speed_sum / $speed_time * 3600, 0 ) : null,
        ];
    }

    /** The session's time in zone, as JSON {calc, bounds, seconds}, or NULL. */
    static function zones( array $time_in_zones, int $session_index, string $kind ) : ?string {
        $prefix = $kind == 'hr' ? 'hr' : 'power';
        $calc_key = $kind == 'hr' ? 'hr_calc_type' : 'pwr_calc_type';
        foreach( $time_in_zones as $tz ){
            if( ( $tz['reference_mesg'] ?? null ) !== 'session' ){
                continue;
            }
            if( intval( $tz['reference_index_value'] ?? 0 ) !== $session_index ){
                continue;
            }
            $seconds = $tz["time_in_{$prefix}_zone"] ?? null;
            if( ! is_array( $seconds ) || count( $seconds ) == 0 ){
                continue;
            }
            $zones = [
                'calc' => $tz[$calc_key] ?? null,
                'bounds' => $tz["{$prefix}_zone_high_boundary"] ?? null,
                'seconds' => array_map( function( $v ){ return $v === null ? null : self::round( floatval( $v ), 1 ); }, $seconds ),
            ];
            if( $kind == 'hr' ){
                foreach( [ 'max_heart_rate', 'resting_heart_rate', 'threshold_heart_rate' ] as $k ){
                    if( isset( $tz[$k] ) ){
                        $zones[$k] = $tz[$k];
                    }
                }
            }else if( isset( $tz['functional_threshold_power'] ) ){
                $zones['functional_threshold_power'] = $tz['functional_threshold_power'];
            }
            return json_encode( $zones );
        }
        return null;
    }

    /**
     * Seconds in movement, or NULL when it can't be said. Garmin's average speed leaves out pauses but not
     * standing still, and no single speed separates the two in every sport:
     * - running: the timer's time, as runners stop their watch
     * - trail running: faster than MOVING_TRAIL, as they stop on the way without it
     * - cycling: faster than MOVING_CYCLING
     * - hiking, walking, ski touring...: faster than MOVING_ON_FOOT, or climbing or descending
     * A session whose records have no speed above 0 and a distance that never changes measured neither: NULL
     */
    static function moving_time( array $session, array $columns, array $events, bool $single ) : ?float {
        $timer = self::num( $session['total_timer_time'] ?? null );
        if( self::moves_with_timer( $session ) ){
            return $timer;
        }
        $records = self::moving_rule( $session )[0] === null ? null : self::session_records( $session, $columns, $events, $single );
        $seconds = $records === null ? null : self::moving_seconds( $session, $columns, $records );
        if( $seconds === null ){
            return null;
        }
        $moving = floatval( array_sum( $seconds ) );
        return $timer === null ? $moving : min( $moving, $timer );
    }

    /** Running, but for trails: the timer's time is the time in movement */
    private static function moves_with_timer( array $session ) : bool {
        return ( $session['sport'] ?? null ) === 'running' && ( $session['sub_sport'] ?? null ) !== 'trail';
    }

    /** The same for each of session_records(): the seconds in movement since the one before. NULL when it can't be said */
    static function moving_seconds( array $session, array $columns, array $records ) : ?array {
        if( self::moves_with_timer( $session ) ){
            return $records['active'];
        }
        [ $at_least, $climbs ] = self::moving_rule( $session );
        $moves = $at_least === null ? null : self::moves( $columns, $records, $at_least, $climbs );
        return $moves === null ? null : array_map( function( $is_moving, $active ){ return $is_moving ? $active : 0; }, $moves, $records['active'] );
    }

    /** [the speed from which it is moving, NULL without a rule for the sport; whether going up or down counts too] */
    static function moving_rule( array $session ) : array {
        $sport = strval( $session['sport'] ?? '' );
        if( in_array( $sport, self::ON_FOOT, true ) || ( self::is_skiing( $session ) && ! self::is_resort_skiing( $session ) ) ){
            return [ self::MOVING_ON_FOOT, true ];
        }
        if( $sport === 'running' ){
            return [ self::MOVING_TRAIL, false ];
        }
        return [ in_array( $sport, [ 'cycling', 'e_biking' ], true ) ? self::MOVING_CYCLING : null, false ];
    }

    private static function is_skiing( array $session ) : bool {
        return in_array( $session['sport'] ?? null, [ 'alpine_skiing', 'snowboarding' ], true );
    }

    /** With lifts, which climb too */
    static function is_resort_skiing( array $session ) : bool {
        return self::is_skiing( $session ) && ( $session['sub_sport'] ?? null ) !== 'backcountry';
    }

    /** The first of these columns that has a value, [] without */
    static function column( array $columns, string ...$names ) : array {
        foreach( $names as $name ){
            foreach( $columns[$name] ?? [] as $v ){
                if( $v !== null ){
                    return $columns[$name];
                }
            }
        }
        return [];
    }

    /**
     * The records of a session, forward in time only. NULL when it has none.
     * @return array|null keep: their indexes in the columns; active: the seconds the timer ran since the
     *         record before; paused: [[from, to], ...] between the two, only for those with a pause
     */
    static function session_records( array $session, array $columns, array $events, bool $single ) : ?array {
        $start = self::num( $session['start_time'] ?? null );
        $times = $columns['timestamp'] ?? [];
        if( $start === null || count( $times ) < 2 ){
            return null;
        }
        $end = $single ? INF : $start + ( self::num( $session['total_elapsed_time'] ?? null ) ?? INF );
        $keep = [];
        $active = [];
        $paused = [];
        $pauses = self::pauses( $events );
        $p = 0;
        $last = null;
        foreach( $times as $i => $t ){
            if( ! is_numeric( $t ) || $t < $start || $t >= $end || ( $last !== null && $t <= $last ) ){
                continue;
            }
            $step = $last === null ? 0 : $t - $last;
            while( $last !== null && $p < count( $pauses ) && $pauses[$p][0] < $t ){
                $from = max( $last, $pauses[$p][0] );
                $to = min( $t, $pauses[$p][1] );
                if( $to > $from ){
                    $step -= $to - $from;
                    $paused[count( $keep )][] = [ $from, $to ];
                }
                if( $pauses[$p][1] > $t ){
                    break;
                }
                $p += 1;
            }
            $keep[] = $i;
            $active[] = max( 0, $step );
            $last = $t;
        }
        return [ 'keep' => $keep, 'active' => $active, 'paused' => $paused ];
    }

    /**
     * For each of session_records(), whether the time since the one before was in movement: at least $at_least
     * m/s or, with $climbs, going up or down. NULL for one without a speed or a distance.
     * @return array|null NULL when neither was measured: an indoor ride without a sensor, for which the watch
     *         writes a distance of 0 in every record
     */
    static function moves( array $columns, array $records, float $at_least, bool $climbs ) : ?array {
        $times = $columns['timestamp'];
        $speeds = self::column( $columns, 'enhanced_speed', 'speed' );
        $distances = self::column( $columns, 'distance' );
        $altitudes = $climbs ? self::column( $columns, 'enhanced_altitude', 'altitude' ) : [];
        [ 'keep' => $keep, 'active' => $active ] = $records;
        $measured = false;
        $distance = null;
        foreach( $keep as $i ){
            $distance = $distance ?? ( $distances[$i] ?? null );
            $measured = $measured || ( $speeds[$i] ?? 0 ) > 0 || ( $distances[$i] ?? $distance ) != $distance;
        }
        if( ! $measured ){
            return null;
        }
        $moves = [ false ];
        $from = 0;
        $to = 0;
        $n = count( $keep );
        for( $k = 1; $k < $n; $k++ ){
            $i = $keep[$k];
            $step = $active[$k];
            if( $step <= 0 ){
                $moves[] = false;
                continue;
            }
            $speed = $step <= self::LONGEST_STEP_S ? ( $speeds[$i] ?? null ) : null;
            if( $speed === null && isset( $distances[$i], $distances[$keep[$k-1]] ) ){
                $speed = ( $distances[$i] - $distances[$keep[$k-1]] ) / $step;
            }
            $is_moving = $speed === null ? null : $speed >= $at_least;
            if( ! $is_moving && $altitudes && $step <= self::LONGEST_STEP_S ){
                // The height over about a minute around this record
                $half = self::VERTICAL_WINDOW_S / 2;
                while( $times[$i] - $times[$keep[$from]] > $half ){
                    $from += 1;
                }
                $to = max( $to, $k );
                while( $to + 1 < $n && $times[$keep[$to+1]] - $times[$i] <= $half ){
                    $to += 1;
                }
                $seconds = $times[$keep[$to]] - $times[$keep[$from]];
                if( $seconds >= $half && isset( $altitudes[$keep[$to]], $altitudes[$keep[$from]] )
                    && abs( $altitudes[$keep[$to]] - $altitudes[$keep[$from]] ) / $seconds >= self::MOVING_VERTICAL ){
                    $is_moving = true;
                }
            }
            $moves[] = $is_moving;
        }
        return $moves;
    }

    /** When the timer was stopped and started again: [[from, to]], in order. */
    static function pauses( array $events ) : array {
        $timer = array_filter( $events, function( $e ){ return ( $e['event'] ?? null ) === 'timer' && is_numeric( $e['timestamp'] ?? null ); } );
        usort( $timer, function( $a, $b ){ return $a['timestamp'] <=> $b['timestamp']; } );
        $pauses = [];
        $stopped = null;
        foreach( $timer as $e ){
            $kind = strval( $e['event_type'] ?? '' );
            if( strncmp( $kind, 'stop', 4 ) === 0 ){
                $stopped = $stopped ?? $e['timestamp'];
            }else if( $kind === 'start' && $stopped !== null ){
                if( $e['timestamp'] > $stopped ){
                    $pauses[] = [ $stopped, $e['timestamp'] ];
                }
                $stopped = null;
            }
        }
        return $pauses;
    }

    static function strength( array $sets ) : array {
        $active = 0;
        $reps = 0;
        $has_reps = false;
        foreach( $sets as $set ){
            if( ( $set['set_type'] ?? null ) !== 'active' ){
                continue;
            }
            $active += 1;
            $r = self::num( $set['repetitions'] ?? null );
            if( $r !== null ){
                $reps += intval( $r );
                $has_reps = true;
            }
        }
        return [ 'active_sets' => $active ?: null, 'total_reps' => $has_reps ? $reps : null ];
    }

    static function num( $v ) : ?float {
        return is_int( $v ) || is_float( $v ) ? floatval( $v ) : null;
    }

    private static function int( ?float $v ) : ?int {
        return $v === null ? null : intval( $v );
    }

    private static function round( ?float $v, int $digits ) : ?float {
        return $v === null ? null : round( $v, $digits );
    }

    /**
     * Text a VARCHAR($max) of the table takes: at most $max characters, without those outside
     * the BMP (emoji in a profile name): the table and the connection are 3-byte utf8, and
     * strict mode refuses the whole row for one of them.
     */
    private static function str( $v, int $max ) : ?string {
        if( $v === null || is_array( $v ) ){
            return null;
        }
        $text = trim( preg_replace( '/[\x{10000}-\x{10FFFF}]/u', '', strval( $v ) ) ?? '' );
        preg_match( sprintf( '/^.{0,%d}/us', $max ), $text, $matches );
        return ( $matches[0] ?? '' ) === '' ? null : $matches[0];
    }
}
