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
 * Garmin Health API summaries: how each type we store is keyed, and the `health_daily`
 * columns it fills (designs/health-mcp.md, "Health ingestion").
 *
 * Pure: no database, no I/O. lib/Health.php stores the records and the rows.
 *
 * - key(): start_ts and calendar_date of a record, or NULL when it can't be keyed (no date or
 *   time): such a record is skipped.
 * - derived(): the columns that need the records of two types (DERIVED_COLUMNS).
 * - daily(): the `health_daily` columns of one record's type. NULL means not measured: values
 *   outside RANGES, and Garmin's negative stress codes, become NULL.
 * - Keys are read trimmed: the spec's bodyComps examples have field names starting with a space.
 */
class HealthSummary {

    /** Push name => [field of the start time or NULL (calendar date only), field of the local offset] */
    const TYPES = [
        'dailies' => [ 'startTimeInSeconds', 'startTimeOffsetInSeconds' ],
        'sleeps' => [ 'startTimeInSeconds', 'startTimeOffsetInSeconds' ],
        'hrv' => [ 'startTimeInSeconds', 'startTimeOffsetInSeconds' ],
        'stressDetails' => [ 'startTimeInSeconds', 'startTimeOffsetInSeconds' ],
        'userMetrics' => [ NULL, NULL ],
        'skinTemp' => [ 'startTimeInSeconds', 'startTimeOffsetInSeconds' ],
        'breathingVariations' => [ NULL, NULL ],
        'bodyComps' => [ 'measurementTimeInSeconds', 'measurementTimeOffsetInSeconds' ],
        'bloodPressures' => [ 'measurementTimeInSeconds', 'measurementTimeOffsetInSeconds' ],
    ];

    /**
     * Types that only grow (the day, the stress curve): a record shorter than the stored one is
     * an old push retried late, and is ignored. Any other type always replaces.
     */
    const GROWING = [ 'dailies', 'stressDetails' ];

    /** Types whose day shows the latest measurement; the others show the last record received */
    const LATEST_MEASUREMENT = [ 'bodyComps', 'bloodPressures' ];

    /** Columns of `health_summaries` (GarminProcess::ensure_schema()). Keys in SUMMARY_KEYS. */
    const SUMMARY_COLUMNS = [
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'type' => 'VARCHAR(24) NOT NULL',
        'start_ts' => 'BIGINT(20) NOT NULL',
        'calendar_date' => 'DATE NOT NULL',
        'duration_s' => 'INT',
        'summary_id' => 'VARCHAR(128)',
        // gzip of Garmin's JSON record, without userId and userAccessToken
        'data' => 'MEDIUMBLOB',
        // milliseconds
        'received_ts' => 'BIGINT(20) UNSIGNED',
    ];

    const SUMMARY_KEYS = [
        'PRIMARY KEY (`cs_user_id`, `type`, `start_ts`)',
        'INDEX `user_date_type` (`cs_user_id`, `calendar_date`, `type`)',
    ];

    /**
     * Columns of `health_daily` filled by each type. The table is these plus DERIVED_COLUMNS,
     * cs_user_id, calendar_date and ts (daily_columns()).
     */
    const TYPE_COLUMNS = [
        'dailies' => [
            'day_duration_s' => 'INT',
            'steps' => 'INT UNSIGNED',
            'distance_m' => 'DECIMAL(9,1)',
            'active_kcal' => 'SMALLINT UNSIGNED',
            'bmr_kcal' => 'SMALLINT UNSIGNED',
            'floors' => 'SMALLINT UNSIGNED',
            'moderate_s' => 'INT',
            'vigorous_s' => 'INT',
            'min_hr' => 'SMALLINT UNSIGNED',
            'max_hr' => 'SMALLINT UNSIGNED',
            'resting_hr' => 'SMALLINT UNSIGNED',
            'avg_stress' => 'SMALLINT UNSIGNED',
            'max_stress' => 'SMALLINT UNSIGNED',
            'stress_qualifier' => 'VARCHAR(24)',
            'bb_charged' => 'SMALLINT UNSIGNED',
            'bb_drained' => 'SMALLINT UNSIGNED',
        ],
        'sleeps' => [
            'sleep_start_ts' => 'BIGINT(20)',
            'sleep_end_ts' => 'BIGINT(20)',
            'sleep_offset_s' => 'INT',
            'sleep_s' => 'INT',
            'deep_s' => 'INT',
            'light_s' => 'INT',
            'rem_s' => 'INT',
            'awake_s' => 'INT',
            'nap_s' => 'INT',
            'sleep_score' => 'SMALLINT UNSIGNED',
            'sleep_qualifier' => 'VARCHAR(16)',
            'sleep_validation' => 'VARCHAR(32)',
            'sleep_respiration' => 'DECIMAL(4,1)',
            'sleep_spo2' => 'DECIMAL(4,1)',
            'sleep_spo2_min' => 'SMALLINT UNSIGNED',
        ],
        'hrv' => [
            'hrv_avg' => 'SMALLINT UNSIGNED',
            'hrv_5min_high' => 'SMALLINT UNSIGNED',
        ],
        'stressDetails' => [
            'bb_high' => 'SMALLINT UNSIGNED',
            'bb_low' => 'SMALLINT UNSIGNED',
        ],
        'userMetrics' => [
            'vo2max' => 'DECIMAL(4,1)',
            'vo2max_cycling' => 'DECIMAL(4,1)',
            'fitness_age' => 'SMALLINT UNSIGNED',
        ],
        'skinTemp' => [
            'skin_temp_dev_c' => 'DECIMAL(4,2)',
        ],
        'breathingVariations' => [
            'breathing_variation' => 'VARCHAR(24)',
        ],
        'bodyComps' => [
            'weight_g' => 'INT UNSIGNED',
            'body_fat_pct' => 'DECIMAL(4,1)',
            'muscle_mass_g' => 'INT UNSIGNED',
        ],
        'bloodPressures' => [
            'bp_systolic' => 'SMALLINT UNSIGNED',
            'bp_diastolic' => 'SMALLINT UNSIGNED',
            'bp_pulse' => 'SMALLINT UNSIGNED',
        ],
    ];

    /** Columns that need the records of several types: computed again when any of DERIVED_FROM arrives */
    const DERIVED_COLUMNS = [
        // Body Battery when the sleep ended
        'bb_wake' => 'SMALLINT UNSIGNED',
    ];
    const DERIVED_FROM = [ 'sleeps', 'stressDetails' ];

    /** Furthest a Body Battery sample may be from the end of the sleep. The curve has one every 3 minutes */
    const WAKE_TOLERANCE_S = 900;

    const DAILY_KEYS = [
        'PRIMARY KEY (`cs_user_id`, `calendar_date`)',
        'INDEX `user_ts` (`cs_user_id`, `ts`)',
    ];

    /**
     * Plausible values, [min, max]. Anything outside (a sensor glitch, a code such as -1 for
     * "not enough data") becomes NULL.
     */
    const RANGES = [
        // Over 24 h on the day of a flight west: up to 26 h more, from one end of the time zones to the other
        'day_duration_s' => [ 0, 180000 ],
        'steps' => [ 0, 300000 ],
        'distance_m' => [ 0, 1000000 ],
        'active_kcal' => [ 0, 20000 ],
        'bmr_kcal' => [ 0, 10000 ],
        'floors' => [ 0, 5000 ],
        'moderate_s' => [ 0, 86400 ],
        'vigorous_s' => [ 0, 86400 ],
        'min_hr' => [ 20, 250 ],
        'max_hr' => [ 20, 250 ],
        'resting_hr' => [ 20, 250 ],
        'avg_stress' => [ 0, 100 ],
        'max_stress' => [ 0, 100 ],
        'bb_charged' => [ 0, 100 ],
        'bb_drained' => [ 0, 100 ],
        'sleep_offset_s' => [ -50400, 50400 ],
        'sleep_s' => [ 0, 86400 ],
        'deep_s' => [ 0, 86400 ],
        'light_s' => [ 0, 86400 ],
        'rem_s' => [ 0, 86400 ],
        'awake_s' => [ 0, 86400 ],
        'nap_s' => [ 0, 86400 ],
        'sleep_score' => [ 0, 100 ],
        'sleep_respiration' => [ 4, 60 ],
        'sleep_spo2' => [ 50, 100 ],
        'sleep_spo2_min' => [ 50, 100 ],
        'hrv_avg' => [ 1, 300 ],
        'hrv_5min_high' => [ 1, 300 ],
        'bb_high' => [ 0, 100 ],
        'bb_low' => [ 0, 100 ],
        'bb_wake' => [ 0, 100 ],
        'vo2max' => [ 10, 100 ],
        'vo2max_cycling' => [ 10, 100 ],
        'fitness_age' => [ 5, 120 ],
        'skin_temp_dev_c' => [ -10, 10 ],
        'weight_g' => [ 1000, 500000 ],
        'body_fat_pct' => [ 1, 80 ],
        'muscle_mass_g' => [ 1000, 300000 ],
        'bp_systolic' => [ 50, 300 ],
        'bp_diastolic' => [ 20, 200 ],
        'bp_pulse' => [ 20, 250 ],
    ];

    /** Every column of `health_daily` */
    static function daily_columns() : array {
        $columns = [
            'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL',
            'calendar_date' => 'DATE NOT NULL',
        ];
        foreach( self::TYPE_COLUMNS as $defs ){
            $columns = array_merge( $columns, $defs );
        }
        $columns = array_merge( $columns, self::DERIVED_COLUMNS );
        // changes only when a value does (ON UPDATE fires only on a real change)
        $columns['ts'] = 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP';
        return $columns;
    }

    static function is_stored_type( $type ) : bool {
        return is_string( $type ) && isset( self::TYPES[$type] );
    }

    /** The record with its keys trimmed, for reading */
    static function normalized( array $record ) : array {
        $rv = [];
        foreach( $record as $k => $v ){
            $rv[ is_string( $k ) ? trim( $k ) : $k ] = $v;
        }
        return $rv;
    }

    /**
     * How a record is stored: start_ts (the key, with type and user), calendar_date and duration_s.
     *
     * - Types without a time use midnight UTC of calendarDate as start_ts.
     * - Types without calendarDate use the local date of their time (time + offset).
     *
     * @return array|null [start_ts, calendar_date 'Y-m-d', duration_s|null], NULL if it can't be keyed
     */
    static function key( string $type, array $record ) : ?array {
        if( ! self::is_stored_type( $type ) ){
            return NULL;
        }
        $r = self::normalized( $record );
        [ $time_field, $offset_field ] = self::TYPES[$type];
        $date = self::date( $r['calendarDate'] ?? NULL );
        $start = NULL;
        if( $time_field !== NULL ){
            $start = self::int( $r[$time_field] ?? NULL );
            if( $start === NULL ){
                return NULL;
            }
            if( $date === NULL ){
                $offset = self::int( $r[$offset_field] ?? NULL ) ?? 0;
                if( abs( $offset ) > 50400 ){
                    $offset = 0;
                }
                $date = gmdate( 'Y-m-d', $start + $offset );
            }
        }else{
            if( $date === NULL ){
                return NULL;
            }
            $start = intval( gmmktime( 0, 0, 0, intval( substr( $date, 5, 2 ) ), intval( substr( $date, 8, 2 ) ), intval( substr( $date, 0, 4 ) ) ) );
        }
        $duration = self::int( $r['durationInSeconds'] ?? NULL );
        return [ $start, $date, $duration ];
    }

    /** A valid 'Y-m-d' date, or NULL */
    static function date( $v ) : ?string {
        if( ! is_string( $v ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', trim( $v ), $m ) ){
            return NULL;
        }
        if( ! checkdate( intval( $m[2] ), intval( $m[3] ), intval( $m[1] ) ) || intval( $m[1] ) < 1990 || intval( $m[1] ) > 2100 ){
            return NULL;
        }
        return $m[0];
    }

    /**
     * When a record arrives over a stored one with the same key, whether it replaces it.
     * Growing types keep the longer one: a shorter record is an old push retried late.
     */
    static function replaces( string $type, ?int $new_duration, ?int $stored_duration ) : bool {
        if( ! in_array( $type, self::GROWING, true ) || $stored_duration === NULL ){
            return true;
        }
        return $new_duration !== NULL && $new_duration >= $stored_duration;
    }

    /**
     * Of a day's stored records of one type, the one the day shows.
     * @param array $rows each with start_ts, received_ts
     * @return int|null index in $rows
     */
    static function pick( string $type, array $rows ) : ?int {
        $best = NULL;
        foreach( $rows as $i => $row ){
            if( $best === NULL ){
                $best = $i;
                continue;
            }
            $a = [ intval( $row['received_ts'] ), intval( $row['start_ts'] ) ];
            $b = [ intval( $rows[$best]['received_ts'] ), intval( $rows[$best]['start_ts'] ) ];
            if( in_array( $type, self::LATEST_MEASUREMENT, true ) ){
                $a = array_reverse( $a );
                $b = array_reverse( $b );
            }
            if( $a > $b ){
                $best = $i;
            }
        }
        return $best;
    }

    /**
     * The `health_daily` columns of a type, from one record. Every column of the type is in
     * the answer, NULL when not measured. With no record: all NULL.
     */
    static function daily( string $type, ?array $record ) : array {
        $columns = array_fill_keys( array_keys( self::TYPE_COLUMNS[$type] ?? [] ), NULL );
        if( $record === NULL || count( $columns ) == 0 ){
            return $columns;
        }
        $r = self::normalized( $record );
        switch( $type ){
            case 'dailies':
                $values = [
                    'day_duration_s' => self::int( $r['durationInSeconds'] ?? NULL ),
                    'steps' => self::int( $r['steps'] ?? NULL ),
                    'distance_m' => self::round( self::num( $r['distanceInMeters'] ?? NULL ), 1 ),
                    'active_kcal' => self::int( $r['activeKilocalories'] ?? NULL ),
                    'bmr_kcal' => self::int( $r['bmrKilocalories'] ?? NULL ),
                    'floors' => self::int( $r['floorsClimbed'] ?? NULL ),
                    'moderate_s' => self::int( $r['moderateIntensityDurationInSeconds'] ?? NULL ),
                    'vigorous_s' => self::int( $r['vigorousIntensityDurationInSeconds'] ?? NULL ),
                    'min_hr' => self::int( $r['minHeartRateInBeatsPerMinute'] ?? NULL ),
                    'max_hr' => self::int( $r['maxHeartRateInBeatsPerMinute'] ?? NULL ),
                    'resting_hr' => self::int( $r['restingHeartRateInBeatsPerMinute'] ?? NULL ),
                    // averageHeartRateInBeatsPerMinute is a 7-day average, not the day's: left out
                    'avg_stress' => self::int( $r['averageStressLevel'] ?? NULL ),
                    'max_stress' => self::int( $r['maxStressLevel'] ?? NULL ),
                    'stress_qualifier' => self::str( $r['stressQualifier'] ?? NULL, 24 ),
                    'bb_charged' => self::int( $r['bodyBatteryChargedValue'] ?? NULL ),
                    'bb_drained' => self::int( $r['bodyBatteryDrainedValue'] ?? NULL ),
                ];
                break;
            case 'sleeps':
                $start = self::int( $r['startTimeInSeconds'] ?? NULL );
                $respiration = self::curve( $r['timeOffsetSleepRespiration'] ?? NULL, self::RANGES['sleep_respiration'] );
                $spo2 = self::curve( $r['timeOffsetSleepSpo2'] ?? NULL, self::RANGES['sleep_spo2'] );
                $score = is_array( $r['overallSleepScore'] ?? NULL ) ? $r['overallSleepScore'] : [];
                $values = [
                    'sleep_start_ts' => $start,
                    'sleep_end_ts' => self::sleep_end( $r['sleepLevelsMap'] ?? NULL ),
                    'sleep_offset_s' => self::int( $r['startTimeOffsetInSeconds'] ?? NULL ),
                    // excludes awake time
                    'sleep_s' => self::int( $r['durationInSeconds'] ?? NULL ),
                    'deep_s' => self::int( $r['deepSleepDurationInSeconds'] ?? NULL ),
                    'light_s' => self::int( $r['lightSleepDurationInSeconds'] ?? NULL ),
                    'rem_s' => self::int( $r['remSleepInSeconds'] ?? NULL ),
                    'awake_s' => self::int( $r['awakeDurationInSeconds'] ?? NULL ),
                    'nap_s' => self::int( $r['totalNapDurationInSeconds'] ?? NULL ),
                    'sleep_score' => self::int( $score['value'] ?? NULL ),
                    // Garmin's descriptors (EXCELLENT/GOOD/FAIR/POOR) kept as they are: spec rule
                    'sleep_qualifier' => self::str( $score['qualifierKey'] ?? NULL, 16 ),
                    'sleep_validation' => self::str( $r['validation'] ?? NULL, 32 ),
                    'sleep_respiration' => count( $respiration ) ? round( array_sum( $respiration ) / count( $respiration ), 1 ) : NULL,
                    'sleep_spo2' => count( $spo2 ) ? round( array_sum( $spo2 ) / count( $spo2 ), 1 ) : NULL,
                    'sleep_spo2_min' => count( $spo2 ) ? self::int( min( $spo2 ) ) : NULL,
                ];
                break;
            case 'hrv':
                $values = [
                    'hrv_avg' => self::int( $r['lastNightAvg'] ?? NULL ),
                    'hrv_5min_high' => self::int( $r['lastNight5MinHigh'] ?? NULL ),
                ];
                break;
            case 'stressDetails':
                $bb = self::curve( $r['timeOffsetBodyBatteryValues'] ?? NULL, self::RANGES['bb_high'] );
                $values = [
                    'bb_high' => count( $bb ) ? self::int( max( $bb ) ) : NULL,
                    'bb_low' => count( $bb ) ? self::int( min( $bb ) ) : NULL,
                ];
                break;
            case 'userMetrics':
                $values = [
                    'vo2max' => self::round( self::num( $r['vo2Max'] ?? NULL ), 1 ),
                    'vo2max_cycling' => self::round( self::num( $r['vo2MaxCycling'] ?? NULL ), 1 ),
                    'fitness_age' => self::int( $r['fitnessAge'] ?? NULL ),
                ];
                break;
            case 'skinTemp':
                $values = [ 'skin_temp_dev_c' => self::round( self::num( $r['avgDeviationCelsius'] ?? NULL ), 2 ) ];
                break;
            case 'breathingVariations':
                // the spec's examples have spaces around the value
                $values = [ 'breathing_variation' => self::str( $r['variation'] ?? NULL, 24 ) ];
                break;
            case 'bodyComps':
                $values = [
                    'weight_g' => self::int( $r['weightInGrams'] ?? NULL ),
                    'body_fat_pct' => self::round( self::num( $r['bodyFatInPercent'] ?? NULL ), 1 ),
                    'muscle_mass_g' => self::int( $r['muscleMassInGrams'] ?? NULL ),
                ];
                break;
            case 'bloodPressures':
                $values = [
                    'bp_systolic' => self::int( $r['systolic'] ?? NULL ),
                    'bp_diastolic' => self::int( $r['diastolic'] ?? NULL ),
                    'bp_pulse' => self::int( $r['pulse'] ?? NULL ),
                ];
                break;
            default:
                $values = [];
        }
        return self::in_range( array_merge( $columns, array_intersect_key( $values, $columns ) ) );
    }

    /**
     * The DERIVED_COLUMNS, from the day's records of DERIVED_FROM (NULL when there is none).
     *
     * bb_wake: the Body Battery sample nearest to the end of the sleep. Both records are dated
     * by the day of waking up. NULL when no sample is near: the curve stops before the end of the
     * sleep until the watch has sent the rest, and its last value isn't the one at wake.
     */
    static function derived( ?array $sleep, ?array $stress ) : array {
        $rv = array_fill_keys( array_keys( self::DERIVED_COLUMNS ), NULL );
        if( $sleep === NULL || $stress === NULL ){
            return $rv;
        }
        $end = self::sleep_end( self::normalized( $sleep )['sleepLevelsMap'] ?? NULL );
        $stress = self::normalized( $stress );
        $start = self::int( $stress['startTimeInSeconds'] ?? NULL );
        $samples = $stress['timeOffsetBodyBatteryValues'] ?? NULL;
        if( $end === NULL || $start === NULL || ! is_array( $samples ) ){
            return $rv;
        }
        $nearest = self::WAKE_TOLERANCE_S + 1;
        foreach( $samples as $offset => $v ){
            $distance = is_numeric( $offset ) ? abs( $start + intval( $offset ) - $end ) : $nearest;
            // codes and impossible values are not samples
            if( $distance < $nearest && count( self::curve( [ $v ], self::RANGES['bb_wake'] ) ) ){
                $nearest = $distance;
                $rv['bb_wake'] = self::int( $v );
            }
        }
        return $rv;
    }

    /** NULL for any value outside its column's range */
    static function in_range( array $row ) : array {
        foreach( self::RANGES as $column => [ $min, $max ] ){
            $v = $row[$column] ?? NULL;
            if( $v !== NULL && ( $v < $min || $v > $max ) ){
                $row[$column] = NULL;
            }
        }
        return $row;
    }

    /** The in-range values of a curve {"<seconds>": value, ...} */
    static function curve( $map, array $range ) : array {
        $rv = [];
        if( ! is_array( $map ) ){
            return $rv;
        }
        foreach( $map as $v ){
            $n = self::num( $v );
            if( $n !== NULL && $n >= $range[0] && $n <= $range[1] ){
                $rv[] = $n;
            }
        }
        return $rv;
    }

    /** The last endTimeInSeconds of any level in sleepLevelsMap */
    static function sleep_end( $levels ) : ?int {
        $end = NULL;
        if( ! is_array( $levels ) ){
            return NULL;
        }
        foreach( $levels as $intervals ){
            if( ! is_array( $intervals ) ){
                continue;
            }
            foreach( $intervals as $interval ){
                $t = is_array( $interval ) ? self::int( $interval['endTimeInSeconds'] ?? NULL ) : NULL;
                if( $t !== NULL && ( $end === NULL || $t > $end ) ){
                    $end = $t;
                }
            }
        }
        return $end;
    }

    private static function num( $v ) : ?float {
        return is_int( $v ) || is_float( $v ) ? floatval( $v ) : NULL;
    }

    private static function int( $v ) : ?int {
        $n = self::num( $v );
        return $n === NULL || ! is_finite( $n ) || abs( $n ) > 9.0e15 ? NULL : intval( round( $n ) );
    }

    private static function round( ?float $v, int $digits ) : ?float {
        return $v === NULL ? NULL : round( $v, $digits );
    }

    /** Trimmed text of at most $max characters (BMP only: the tables are 3-byte utf8) */
    private static function str( $v, int $max ) : ?string {
        if( ! is_string( $v ) ){
            return NULL;
        }
        $text = trim( preg_replace( '/[\x{10000}-\x{10FFFF}]/u', '', $v ) ?? '' );
        preg_match( sprintf( '/^.{0,%d}/us', $max ), $text, $matches );
        return ( $matches[0] ?? '' ) === '' ? NULL : $matches[0];
    }
}
