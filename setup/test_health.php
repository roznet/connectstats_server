<?php
/*
 * Unit tests of HealthSummary (api/lib/HealthSummary.php) on the invented sample payloads of
 * setup/sample-health-pushes.json. No database.
 *
 *   php setup/test_health.php      exit 0 when every check passes
 *
 * Also run by `test.py full`. Storing is covered by setup/test_health_db.php.
 */

if( php_sapi_name() != 'cli' ){
    exit( 1 );
}
include_once( __DIR__ . '/../api/lib/HealthSummary.php' );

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

$pushes = json_decode( file_get_contents( __DIR__ . '/sample-health-pushes.json' ), true );
$sample = [];
foreach( $pushes as $push ){
    foreach( $push as $type => $records ){
        $sample[$type] = $records[0];
    }
}
check( 'samples for every stored type', array_keys( HealthSummary::TYPES ) == array_values( array_intersect( array_keys( HealthSummary::TYPES ), array_keys( $sample ) ) ),
       array_keys( $sample ) );

// --- keys

check( 'dailies key', HealthSummary::key( 'dailies', $sample['dailies'] ) === [ 1797548400, '2026-12-18', 86400 ] );
check( 'sleeps key', HealthSummary::key( 'sleeps', $sample['sleeps'] ) === [ 1797546600, '2026-12-18', 26400 ] );
check( 'userMetrics: midnight UTC of the date', HealthSummary::key( 'userMetrics', $sample['userMetrics'] ) === [ gmmktime( 0, 0, 0, 12, 18, 2026 ), '2026-12-18', NULL ] );
check( 'breathingVariations: midnight UTC of the date', HealthSummary::key( 'breathingVariations', $sample['breathingVariations'] )[0] === gmmktime( 0, 0, 0, 12, 18, 2026 ) );
// 1797573900 is 2026-12-18 06:05 UTC, 07:05 local
check( 'bodyComps: local date of the measurement', HealthSummary::key( 'bodyComps', $sample['bodyComps'] ) === [ 1797573900, '2026-12-18', NULL ] );
$just_after_midnight = [ 'measurementTimeInSeconds' => gmmktime( 23, 10, 0, 12, 18, 2026 ), 'measurementTimeOffsetInSeconds' => 3600, 'systolic' => 120 ];
check( 'just after midnight local time: the local date', HealthSummary::key( 'bloodPressures', $just_after_midnight )[1] === '2026-12-19' );
$west = [ 'measurementTimeInSeconds' => gmmktime( 2, 0, 0, 12, 19, 2026 ), 'measurementTimeOffsetInSeconds' => -18000 ];
check( 'west of UTC: the day before', HealthSummary::key( 'bodyComps', $west )[1] === '2026-12-18' );
check( 'no time: not keyed', HealthSummary::key( 'dailies', [ 'calendarDate' => '2026-12-18', 'steps' => 1 ] ) === NULL );
check( 'no date: not keyed', HealthSummary::key( 'userMetrics', [ 'vo2Max' => 50.0 ] ) === NULL );
check( 'bad date: not keyed', HealthSummary::key( 'userMetrics', [ 'calendarDate' => '2026-02-30' ] ) === NULL );
check( 'time as text: not keyed', HealthSummary::key( 'hrv', [ 'calendarDate' => '2026-12-18', 'startTimeInSeconds' => '1797546600' ] ) === NULL );
check( 'unknown type: not keyed', HealthSummary::key( 'epochs', $sample['dailies'] ) === NULL );
check( 'keys with spaces read', HealthSummary::key( 'bodyComps', [ ' measurementTimeInSeconds' => 1797573900, ' measurementTimeOffsetInSeconds' => 3600 ] )[1] === '2026-12-18' );

// --- replace rules

check( 'dailies: longer replaces', HealthSummary::replaces( 'dailies', 86400, 43200 ) );
check( 'dailies: equal replaces', HealthSummary::replaces( 'dailies', 43200, 43200 ) );
check( 'dailies: shorter is ignored', ! HealthSummary::replaces( 'dailies', 43200, 86400 ) );
check( 'stressDetails: shorter is ignored', ! HealthSummary::replaces( 'stressDetails', 100, 540 ) );
check( 'sleeps: always replaces', HealthSummary::replaces( 'sleeps', 100, 26400 ) );

$rows = [ [ 'start_ts' => 100, 'received_ts' => 2000 ], [ 'start_ts' => 200, 'received_ts' => 1000 ] ];
check( 'sleeps: last received', HealthSummary::pick( 'sleeps', $rows ) === 0 );
check( 'bodyComps: latest measurement', HealthSummary::pick( 'bodyComps', $rows ) === 1 );
check( 'nothing to pick', HealthSummary::pick( 'sleeps', [] ) === NULL );

// --- daily columns

$d = HealthSummary::daily( 'dailies', $sample['dailies'] );
check( 'dailies columns', $d == [ 'day_duration_s' => 86400, 'steps' => 9120, 'distance_m' => 7011.5, 'active_kcal' => 540, 'bmr_kcal' => 1750,
    'floors' => 12, 'moderate_s' => 1800, 'vigorous_s' => 600, 'min_hr' => 45, 'max_hr' => 148, 'resting_hr' => 49, 'avg_stress' => 28,
    'max_stress' => 88, 'stress_qualifier' => 'balanced', 'bb_charged' => 62, 'bb_drained' => 55 ], $d );
check( 'dailies: no 7-day average HR', ! array_key_exists( 'avg_hr', $d ) );

$d = HealthSummary::daily( 'sleeps', $sample['sleeps'] );
check( 'sleeps columns', $d == [ 'sleep_start_ts' => 1797546600, 'sleep_end_ts' => 1797573600, 'sleep_offset_s' => 3600, 'sleep_s' => 26400,
    'deep_s' => 5400, 'light_s' => 15600, 'rem_s' => 5400, 'awake_s' => 600, 'nap_s' => 0, 'sleep_score' => 84, 'sleep_qualifier' => 'GOOD',
    'sleep_validation' => 'ENHANCED_TENTATIVE', 'sleep_respiration' => 14.2, 'sleep_spo2' => 94.0, 'sleep_spo2_min' => 93 ], $d );

check( 'hrv columns', HealthSummary::daily( 'hrv', $sample['hrv'] ) == [ 'hrv_avg' => 52, 'hrv_5min_high' => 81 ] );
// Over 24 h: the day of a flight west
$long = HealthSummary::daily( 'dailies', [ 'durationInSeconds' => 34 * 3600, 'steps' => 9 ] );
check( 'a day of 34 h keeps its duration', $long['day_duration_s'] === 122400, $long );
check( 'not one of 51 h', HealthSummary::daily( 'dailies', [ 'durationInSeconds' => 51 * 3600 ] )['day_duration_s'] === NULL );

// Body Battery at wake: sleep ends at 1797573600
$wake = function( array $samples, $sleep = 'sample', int $start = 1797548400 ) use ( $sample ){
    return HealthSummary::derived( $sleep === 'sample' ? $sample['sleeps'] : $sleep,
                                   [ 'startTimeInSeconds' => $start, 'timeOffsetBodyBatteryValues' => $samples ] )['bb_wake'];
};
$at = 1797573600 - 1797548400;
check( 'at wake: the nearest sample', $wake( [ '0' => 20, strval( $at - 170 ) => 80, strval( $at + 10 ) => 81, strval( $at + 190 ) => 79 ] ) === 81 );
check( 'at wake: a code is not a sample', $wake( [ strval( $at - 170 ) => 80, strval( $at ) => -1, strval( $at + 180 ) => 101 ] ) === 80 );
check( 'at wake: 0 is a value', $wake( [ strval( $at ) => 0 ] ) === 0 );
check( 'at wake: a curve that stops before the end of the sleep has none', $wake( [ strval( $at - 3600 ) => 70 ] ) === NULL );
check( 'at wake: no sleep, no stages or no curve', $wake( [ strval( $at ) => 80 ], NULL ) === NULL && $wake( [ strval( $at ) => 80 ], [ 'startTimeInSeconds' => 1 ] ) === NULL
       && $wake( [] ) === NULL && HealthSummary::derived( $sample['sleeps'], NULL ) === [ 'bb_wake' => NULL ] );

check( 'stress columns', HealthSummary::daily( 'stressDetails', $sample['stressDetails'] ) == [ 'bb_high' => 55, 'bb_low' => 55 ] );
check( 'userMetrics columns', HealthSummary::daily( 'userMetrics', $sample['userMetrics'] ) == [ 'vo2max' => 51.0, 'vo2max_cycling' => 49.0, 'fitness_age' => 38 ] );
check( 'skinTemp columns', HealthSummary::daily( 'skinTemp', $sample['skinTemp'] ) == [ 'skin_temp_dev_c' => -0.4 ] );
check( 'breathing variation trimmed', HealthSummary::daily( 'breathingVariations', $sample['breathingVariations'] ) === [ 'breathing_variation' => 'MINIMAL' ] );
check( 'bodyComps columns', HealthSummary::daily( 'bodyComps', $sample['bodyComps'] ) == [ 'weight_g' => 72400, 'body_fat_pct' => 16.2, 'muscle_mass_g' => 33100 ] );
check( 'bodyComps with spaces in field names', HealthSummary::daily( 'bodyComps', [ ' weightInGrams' => 70000 ] )['weight_g'] === 70000 );
check( 'bloodPressures columns', HealthSummary::daily( 'bloodPressures', $sample['bloodPressures'] ) == [ 'bp_systolic' => 121, 'bp_diastolic' => 78, 'bp_pulse' => 55 ] );

// NULL means not measured
check( 'no record: all NULL', HealthSummary::daily( 'hrv', NULL ) === [ 'hrv_avg' => NULL, 'hrv_5min_high' => NULL ] );
$d = HealthSummary::daily( 'dailies', [ 'averageStressLevel' => -1, 'maxStressLevel' => -2, 'restingHeartRateInBeatsPerMinute' => 0, 'steps' => -5,
                                        'minHeartRateInBeatsPerMinute' => 400, 'stressQualifier' => [ 'x' ] ] );
check( 'negative stress codes: NULL', $d['avg_stress'] === NULL && $d['max_stress'] === NULL, $d );
check( 'out of range: NULL', $d['resting_hr'] === NULL && $d['steps'] === NULL && $d['min_hr'] === NULL && $d['stress_qualifier'] === NULL, $d );
check( 'missing: NULL', $d['floors'] === NULL && $d['bb_charged'] === NULL );
$d = HealthSummary::daily( 'stressDetails', [ 'timeOffsetBodyBatteryValues' => [ '0' => -1, '180' => 40, '360' => 72, '540' => 101 ] ] );
check( 'Body Battery curve: codes and impossible values left out', $d == [ 'bb_high' => 72, 'bb_low' => 40 ], $d );
check( 'empty curve: NULL', HealthSummary::daily( 'stressDetails', [ 'timeOffsetBodyBatteryValues' => [] ] ) === [ 'bb_high' => NULL, 'bb_low' => NULL ] );
$d = HealthSummary::daily( 'sleeps', [ 'timeOffsetSleepSpo2' => [ '0' => 0, '60' => 91 ], 'overallSleepScore' => 'x', 'sleepLevelsMap' => [ 'deep' => 'x' ] ] );
check( 'sleep: SpO2 zero left out, odd shapes ignored', $d['sleep_spo2_min'] === 91 && $d['sleep_score'] === NULL && $d['sleep_end_ts'] === NULL, $d );

// The table definition covers every column a type fills
$all = HealthSummary::daily_columns();
foreach( HealthSummary::TYPES as $type => $_ ){
    $missing = array_diff( array_keys( HealthSummary::daily( $type, $sample[$type] ) ), array_keys( $all ) );
    check( "$type columns in the table", count( $missing ) == 0, $missing );
}
foreach( array_keys( HealthSummary::RANGES ) as $column ){
    check( "range of a real column: $column", isset( $all[$column] ) );
}

printf( "%d checks, %d failures\n", $checks, $failures );
exit( $failures > 0 ? 1 : 0 );
