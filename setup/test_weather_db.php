<?php
/**
 *  Weather of an activity (api/lib/Weather.php, GarminProcess::fit_extract): the real server code
 *  against the database, with both weather services mocked (setup/mock/weather.php) by `php -S` on localhost.
 *
 *      php setup/test_weather_db.php   # exit code 0 when all pass
 *
 *  Needs config.php on the include path, like every api script (test.py full runs it).
 *  It only touches its own rows (cs_user_id 990501, file_id 99500000+), deletes them before and after,
 *  and talks to no real service.
 */
chdir( __DIR__ . '/../api/garmin' );
include_once( '../shared.php' );

const USER = 990501;
const FILE0 = 99500000;
const KEY = 'SECRETWEATHERKEY';
$failures = 0;
$count = 0;
function check( $cond, $name, $detail = '' ){
    global $failures, $count;
    $count++;
    printf( "  %s %s %s\n", $cond ? 'ok  ' : 'FAIL', $name, $cond ? '' : json_encode( $detail ) );
    $failures += $cond ? 0 : 1;
}

$work = sys_get_temp_dir() . '/cs_test_weather_' . getmypid();
@mkdir( $work );
$requests = "$work/requests.log";
touch( $requests );
$port = 0;
for( $try = 0; $try < 20 && $port == 0; $try++ ){
    $candidate = rand( 20000, 40000 );
    if( $sock = @stream_socket_server( "tcp://127.0.0.1:$candidate" ) ){
        fclose( $sock );
        $port = $candidate;
    }
}
// Workers: a slow answer must not hold up the next request
$server = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/mock/weather.php' ],
                     [ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', "$work/server.log", 'a' ], 2 => [ 'file', "$work/server.log", 'a' ] ],
                     $pipes, NULL, [ 'MOCK_WEATHER_LOG' => $requests, 'PHP_CLI_SERVER_WORKERS' => '4' ] );
for( $i = 0; $i < 50; $i++ ){
    if( $s = @fsockopen( '127.0.0.1', $port ) ){
        fclose( $s );
        break;
    }
    usleep( 100000 );
}

$p = new GarminProcess();
$p->ensure_schema();
$sql = $p->sql;
function cleanup( $sql ){
    foreach( [ 'weather', 'fitsession', 'fitfiles' ] as $table ){
        $sql->execute_query( sprintf( 'DELETE FROM %s WHERE file_id BETWEEN %d AND %d', $table, FILE0, FILE0 + 99 ) );
    }
}
cleanup( $sql );
$base = $p->api_config;
$start = time() - 5400;

/** One file through fit_extract. Returns [ weather json or null, whether its fitsession is stored, log, requests ] */
function extract_with( array $config, array $session = [], bool $with_weather = true ){
    global $p, $sql, $base, $port, $requests, $start;
    static $n = 0;
    $file_id = FILE0 + $n++;
    $sql->insert_or_update( 'fitfiles', [ 'file_id' => $file_id, 'cs_user_id' => USER, 'userId' => 'weather-test', 'fileType' => 'FIT', 'startTimeInSeconds' => $start ] );
    $urls = [];
    foreach( [ 'visual_crossing' => 'timeline', 'open_meteo' => 'forecast' ] as $source => $service ){
        $urls["url_weather_$source"] = sprintf( 'http://127.0.0.1:%d/%s/%s', $port, $config[$source] ?? 'ok', $service );
    }
    $p->api_config = $config + $urls + [ 'sandbox' => false, 'visualCrossingKey' => KEY, 'weather_timeout' => 1 ] + $base;
    file_put_contents( $requests, '' );
    ob_start();
    $p->fit_extract( $file_id, [ 'session' => $session + [ 'sport' => 'running', 'start_time' => $start, 'timestamp' => $start + 1800,
                                                         'start_position_lat' => 51.234567, 'start_position_long' => -0.345678 ] ], $with_weather );
    $log = ob_get_clean();
    $row = $sql->query_first_row( "SELECT cs_user_id, json FROM weather WHERE file_id = $file_id" );
    $fit = $sql->query_first_row( "SELECT file_id FROM fitsession WHERE file_id = $file_id" );
    return [ $row ? json_decode( $row['json'], true ) : null, (bool)$fit, $log, file( $requests, FILE_IGNORE_NEW_LINES ) ];
}
$hour = intdiv( $start, 3600 ) * 3600;
function value( $weather ){
    return $weather['visualCrossing']['location']['values'][0] ?? null;
}

// Visual Crossing first
[ $w, $fit, $log, $asked ] = extract_with( [] );
check( $w === [ 'visualCrossing' => [ 'source' => 'visualCrossing', 'location' => [
           'latitude' => 51.235, 'longitude' => -0.346, 'tz' => 'Europe/London', 'values' => [ [
               'datetime' => $hour * 1000, 'temp' => 11.4, 'wspd' => 14.8, 'wdir' => 225, 'humidity' => 71.5, 'conditions' => 'Partially cloudy' ] ] ] ] ],
       'Timeline: stored in the format of the app', $w );
check( count( $asked ) == 1 && strpos( $asked[0], "/ok/timeline/51.235,-0.346/$start?" ) === 0, 'Timeline: one request, position to 3 decimals, no Open-Meteo', $asked );
check( strpos( $asked[0] ?? '', 'include=current' ) && strpos( $asked[0], 'unitGroup=metric' ) && strpos( $asked[0], 'key='.KEY ), 'Timeline: one hour, metric, with the key', $asked );
check( $fit && preg_match( '/WEATHER.*source=visualCrossing result=hit http=200 /', $log ), 'Timeline: hit logged, session stored', $log );
check( strpos( $log, KEY ) === false, 'Timeline: the key is not logged', $log );

// Open-Meteo when it fails, whatever the way
foreach( [ 'nodata' => 200, 'noconditions' => 200, 'otherhour' => 200, 'garbage' => 200, '429' => 429, '401' => 401, '500' => 500, 'slow' => 0 ] as $answer => $status ){
    [ $w, $fit, $log, $asked ] = extract_with( [ 'visual_crossing' => $answer ] );
    check( ( $w['visualCrossing']['source'] ?? null ) === 'openMeteo' && count( $w ) == 1 && $fit, "Visual Crossing $answer: Open-Meteo's weather, under visualCrossing", $w );
    check( preg_match( "/WEATHER.*source=visualCrossing result=miss http=$status /", $log ) && preg_match( '/WEATHER.*source=openMeteo result=hit http=200 /', $log )
           && strpos( $log, KEY ) === false, "Visual Crossing $answer: miss then hit logged, without the key", $log );
}
check( value( $w ) === [ 'datetime' => $hour * 1000, 'temp' => 9.7, 'wspd' => 21.3, 'wdir' => 240, 'humidity' => 83, 'conditions' => 'Light Rain' ],
       'Open-Meteo: stored in the format of the app', $w );
parse_str( parse_url( end( $asked ), PHP_URL_QUERY ), $q );
check( $q['start_hour'] === gmdate( 'Y-m-d\TH:00', $hour ) && $q['end_hour'] === $q['start_hour'] && $q['wind_speed_unit'] === 'kmh' && $q['latitude'] === '51.235',
       'Open-Meteo: one hour in GMT, km/h, position to 3 decimals', $q );

// Both fail: the extract completes, without a weather row
foreach( [ [ '429', '500' ], [ 'nodata', 'nodata' ], [ 'slow', 'slow' ] ] as [ $vc, $om ] ){
    [ $w, $fit, $log ] = extract_with( [ 'visual_crossing' => $vc, 'open_meteo' => $om ] );
    check( $w === null && $fit && substr_count( $log, 'result=miss' ) == 2, "both fail ($vc, $om): session stored, no weather row", [ $w, $fit, $log ] );
}

// Order and what turns it off
[ $w, , , $asked ] = extract_with( [ 'weather_sources' => [ 'openMeteo', 'visualCrossing' ] ] );
check( count( $asked ) == 1 && $w['visualCrossing']['source'] === 'openMeteo', 'weather_sources: the order can be changed', $asked );
[ $w, , , $asked ] = extract_with( [ 'weather_sources' => [ 'visualCrossing' ], 'visual_crossing' => 'nodata' ] );
check( count( $asked ) == 1 && $w === null, 'weather_sources: without Open-Meteo it is not asked', $asked );
foreach( [ 'no key' => [ [ 'visualCrossingKey' => '' ] ], 'sandbox' => [ [ 'sandbox' => true ] ],
           'older than the limit' => [ [ 'ignore_fitextract_hours_threshold' => 24 ], [ 'start_time' => $start - 200000, 'timestamp' => $start - 190000 ] ],
           'reprocessing' => [ [], [], false ], 'no position' => [ [], [ 'start_position_lat' => null ] ] ] as $name => $args ){
    [ $w, $fit, , $asked ] = extract_with( ...$args );
    check( $w === null && $fit && count( $asked ) == 0, "$name: nothing asked, session stored", $asked );
}

// Conversion details
check( Weather::from_open_meteo( [ 'error' => true, 'reason' => 'x' ], $start ) === null, 'Open-Meteo error object: no weather' );
$partial = Weather::from_timeline( [ 'currentConditions' => [ 'datetimeEpoch' => $hour, 'temp' => 0, 'windspeed' => null, 'conditions' => 'Clear' ] ], $start );
check( $partial['location']['values'][0] === [ 'datetime' => $hour * 1000, 'temp' => 0, 'conditions' => 'Clear' ], '0 degrees is weather, missing values are left out', $partial );

proc_terminate( $server );
proc_close( $server );
cleanup( $sql );
array_map( 'unlink', glob( "$work/*" ) );
rmdir( $work );
printf( "%d checks, %d failures\n", $count, $failures );
exit( $failures == 0 ? 0 : 1 );
