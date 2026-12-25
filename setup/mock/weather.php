<?php
/**
 *  Mock of Visual Crossing's Timeline and of Open-Meteo for setup/test_weather_db.php, served by `php -S`.
 *  The first part of the path is the answer to give, the rest what the server under test asks:
 *      /<answer>/timeline/<lat>,<lon>/<time>?...   and   /<answer>/forecast?...
 *  <answer>: ok, nodata, noconditions, otherhour, garbage, slow (3 s), or an HTTP status such as 429.
 *  The values are invented. Requests are appended to $MOCK_WEATHER_LOG, one URI per line.
 */
file_put_contents( getenv( 'MOCK_WEATHER_LOG' ), $_SERVER['REQUEST_URI']."\n", FILE_APPEND | LOCK_EX );
$path = explode( '/', trim( parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ), '/' ) );
list( $answer, $service ) = $path;

if( is_numeric( $answer ) ){
    http_response_code( intval( $answer ) );
    // Like a real refusal, whose text must not be taken for weather
    print( $answer == 429 ? 'Maximum daily cost exceeded' : json_encode( [ 'error' => true, 'reason' => 'mock' ] ) );
    exit;
}
if( $answer === 'garbage' ){
    print( '<html>not json' );
    exit;
}
if( $answer === 'slow' ){
    sleep( 3 );
}
if( $service === 'timeline' ){
    list( $lat, $lon ) = array_map( 'floatval', explode( ',', $path[2] ) );
    $hour = intdiv( intval( $path[3] ), 3600 ) * 3600 + ( $answer === 'otherhour' ? 6 * 3600 : 0 );
    $doc = [ 'queryCost' => 1, 'latitude' => $lat, 'longitude' => $lon, 'resolvedAddress' => $path[2], 'timezone' => 'Europe/London', 'tzoffset' => 0.0,
             'currentConditions' => [ 'datetime' => gmdate( 'H:i:s', $hour ), 'datetimeEpoch' => $hour, 'temp' => 11.4, 'feelslike' => 11.4, 'humidity' => 71.5,
                                      'dew' => 6.4, 'precip' => 0.0, 'windgust' => null, 'windspeed' => 14.8, 'winddir' => 225.0, 'pressure' => 1014.0,
                                      'cloudcover' => 50.0, 'conditions' => 'Partially cloudy', 'icon' => 'partly-cloudy-day', 'stations' => [ 'MOCK' ], 'source' => 'obs' ] ];
    // As the real one: only the elements asked for, and no datetimeEpoch unless it is one of them
    $elements = isset( $_GET['elements'] ) ? explode( ',', $_GET['elements'] ) : array_diff( array_keys( $doc['currentConditions'] ), [ 'datetimeEpoch' ] );
    $doc['currentConditions'] = array_intersect_key( $doc['currentConditions'], array_flip( $elements ) );
    if( $answer === 'nodata' ){
        unset( $doc['currentConditions'] );
    }
    if( $answer === 'noconditions' ){
        $doc['currentConditions']['conditions'] = null;
    }
}else{
    $hour = strtotime( $_GET['start_hour'].'Z' );
    $doc = [ 'latitude' => round( $_GET['latitude'], 2 ), 'longitude' => round( $_GET['longitude'], 2 ), 'utc_offset_seconds' => 0, 'timezone' => 'GMT', 'elevation' => 12.0,
             'hourly_units' => [ 'time' => 'unixtime', 'temperature_2m' => '°C', 'relative_humidity_2m' => '%', 'wind_speed_10m' => 'km/h', 'wind_direction_10m' => '°', 'weather_code' => 'wmo code' ],
             'hourly' => [ 'time' => [ $hour ], 'temperature_2m' => [ $answer === 'nodata' ? null : 9.7 ], 'relative_humidity_2m' => [ 83 ], 'wind_speed_10m' => [ 21.3 ],
                           'wind_direction_10m' => [ 240 ], 'weather_code' => [ $answer === 'nodata' ? null : 61 ] ] ];
}
header( 'Content-Type: application/json' );
print( json_encode( $doc ) );
