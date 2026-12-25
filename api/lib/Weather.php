<?php
/**
 *  Weather at the start of an activity (designs/weather-integration.md).
 *
 *  Asks the sources in order until one has data: Visual Crossing's Timeline, then Open-Meteo.
 *  Whatever the source, the result has the format the app reads, that of Visual Crossing's old
 *  `weatherdata/history` endpoint: location.values[0]. Old app builds know no other.
 */
class Weather {
    const VISUAL_CROSSING = 'visualCrossing';
    const OPEN_METEO = 'openMeteo';

    const URL_VISUAL_CROSSING = 'https://weather.visualcrossing.com/VisualCrossingWebServices/rest/services/timeline';
    const URL_OPEN_METEO = 'https://api.open-meteo.com/v1/forecast';

    /** Per source. Both failing must stay far below 'queue_task_timeout': the FIT extract waits for them */
    const CONNECT_SECONDS = 5;
    const TIMEOUT_SECONDS = 10;

    /** WMO weather codes, as Open-Meteo gives them, in Visual Crossing's words where it has one */
    const WMO_CONDITIONS = array(
        0 => 'Clear', 1 => 'Clear', 2 => 'Partially cloudy', 3 => 'Overcast',
        45 => 'Fog', 48 => 'Fog',
        51 => 'Light Drizzle', 53 => 'Drizzle', 55 => 'Heavy Drizzle',
        56 => 'Freezing Drizzle', 57 => 'Freezing Drizzle',
        61 => 'Light Rain', 63 => 'Rain', 65 => 'Heavy Rain',
        66 => 'Freezing Rain', 67 => 'Freezing Rain',
        71 => 'Light Snow', 73 => 'Snow', 75 => 'Heavy Snow', 77 => 'Snow',
        80 => 'Rain Showers', 81 => 'Rain Showers', 82 => 'Heavy Rain Showers',
        85 => 'Snow Showers', 86 => 'Snow Showers',
        95 => 'Thunderstorm', 96 => 'Thunderstorm', 97 => 'Thunderstorm', 99 => 'Thunderstorm',
    );

    private $config;
    private $log;

    /**
     *  @param array $config config.php's: visualCrossingKey, weather_sources; url_weather_* and weather_timeout for the tests
     *  @param callable $log called as $log( tag, format, ...arguments )
     */
    function __construct( array $config, callable $log ){
        $this->config = $config;
        $this->log = $log;
    }

    /**
     *  The sources to ask, in order. Without 'weather_sources': both when there is a Visual Crossing
     *  key, else none, so that a server without weather doesn't start sending positions out.
     */
    function sources() : array {
        $has_key = ! empty( $this->config['visualCrossingKey'] );
        $sources = $this->config['weather_sources'] ?? ( $has_key ? array( self::VISUAL_CROSSING, self::OPEN_METEO ) : array() );
        return array_values( array_filter( (array)$sources, function( $source ) use ( $has_key ){
            return $source === self::OPEN_METEO || ( $source === self::VISUAL_CROSSING && $has_key );
        } ) );
    }

    /**
     *  The weather in the hour an activity started, from the first source that has it.
     *  Logs one WEATHER line per source asked. Never throws.
     *  @return array|null the value to store as 'visualCrossing' in the weather table's json
     */
    function query( int $file_id, float $lat, float $lon, int $start ) : ?array {
        foreach( $this->sources() as $source ){
            $started = microtime( true );
            list( $status, $body, $error ) = $this->get( $this->url( $source, $lat, $lon, $start ) );
            $answer = $status == 200 ? json_decode( $body, true ) : null;
            $weather = null;
            if( is_array( $answer ) ){
                $weather = $source === self::OPEN_METEO ? self::from_open_meteo( $answer, $start ) : self::from_timeline( $answer, $start );
            }
            // Neither the URL (it has the key) nor the position
            ( $this->log )( 'WEATHER', 'source=%s result=%s http=%d file_id=%d seconds=%.1f%s', $source, $weather ? 'hit' : 'miss',
                            $status, $file_id, microtime( true ) - $started, $error ? " error=\"$error\"" : '' );
            if( $weather ){
                return $weather;
            }
        }
        return null;
    }

    /** 3 decimals (100 m) are plenty for weather, and don't tell a third party someone's front door */
    function url( string $source, float $lat, float $lon, int $start ) : string {
        if( $source === self::OPEN_METEO ){
            $hour = gmdate( 'Y-m-d\TH:00', $start );
            return ( $this->config['url_weather_open_meteo'] ?? self::URL_OPEN_METEO ).'?'.http_build_query( array(
                'latitude' => sprintf( '%.3F', $lat ),
                'longitude' => sprintf( '%.3F', $lon ),
                'hourly' => 'temperature_2m,relative_humidity_2m,wind_speed_10m,wind_direction_10m,weather_code',
                'temperature_unit' => 'celsius',
                'wind_speed_unit' => 'kmh',
                'timeformat' => 'unixtime',
                'timezone' => 'GMT',
                'start_hour' => $hour,
                'end_hour' => $hour,
            ) );
        }
        // include=current with a time: the conditions of that hour only, 1 record. Without it a whole day is 24.
        // elements: datetimeEpoch isn't always in the answer unless it is asked for (seen without a key, December 2026)
        return sprintf( '%s/%.3F,%.3F/%d?', $this->config['url_weather_visual_crossing'] ?? self::URL_VISUAL_CROSSING, $lat, $lon, $start )
            .http_build_query( array( 'unitGroup' => 'metric', 'include' => 'current', 'lang' => 'en', 'contentType' => 'json',
                                      'elements' => 'datetimeEpoch,temp,humidity,windspeed,winddir,conditions',
                                      'key' => $this->config['visualCrossingKey'] ) );
    }

    /** @return array [ HTTP status or 0, body, curl's error or '' ] */
    private function get( string $url ) : array {
        $ch = curl_init( $url );
        curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS,
                                       CURLOPT_TIMEOUT => $this->config['weather_timeout'] ?? self::TIMEOUT_SECONDS ) );
        $body = curl_exec( $ch );
        // curl_strerror: the general text, which can't quote the URL
        $error = $body === false ? curl_strerror( curl_errno( $ch ) ) : '';
        return array( $body === false ? 0 : curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ), (string)$body, $error );
    }

    /** A Timeline answer to a request for one time: that hour is in currentConditions. Null if it has no data */
    static function from_timeline( array $answer, int $start ) : ?array {
        $now = $answer['currentConditions'] ?? null;
        if( ! is_array( $now ) ){
            return null;
        }
        return self::stored( self::VISUAL_CROSSING, $start, $answer, $answer['timezone'] ?? null, array(
            'time' => $now['datetimeEpoch'] ?? null,
            'temp' => $now['temp'] ?? null,
            'wspd' => $now['windspeed'] ?? null,
            'wdir' => $now['winddir'] ?? null,
            'humidity' => $now['humidity'] ?? null,
            'conditions' => $now['conditions'] ?? null,
        ) );
    }

    /** An Open-Meteo answer: one array per variable, here with a single hour. Null if it has no data */
    static function from_open_meteo( array $answer, int $start ) : ?array {
        $first = function( $name ) use ( $answer ){
            return $answer['hourly'][$name][0] ?? null;
        };
        $code = $first( 'weather_code' );
        // No tz: asked in GMT, and the answer doesn't say which zone the place is in
        return self::stored( self::OPEN_METEO, $start, $answer, null, array(
            'time' => $first( 'time' ),
            'temp' => $first( 'temperature_2m' ),
            'wspd' => $first( 'wind_speed_10m' ),
            'wdir' => $first( 'wind_direction_10m' ),
            'humidity' => $first( 'relative_humidity_2m' ),
            'conditions' => is_numeric( $code ) ? ( self::WMO_CONDITIONS[intval( $code )] ?? null ) : null,
        ) );
    }

    /**
     *  The stored format. Null, so that the next source is asked, without a temperature or conditions
     *  (the app shows no weather without conditions) or when the values are of another hour.
     *  Other values that are missing are left out: never zero.
     */
    private static function stored( string $source, int $start, array $place, $tz, array $v ) : ?array {
        if( ! is_numeric( $v['temp'] ) || ! is_string( $v['conditions'] ) || $v['conditions'] === '' ||
            ! is_numeric( $v['time'] ) || abs( $v['time'] - $start ) > 3600 ){
            return null;
        }
        $value = array( 'datetime' => intval( $v['time'] ) * 1000 );
        foreach( array( 'temp', 'wspd', 'wdir', 'humidity' ) as $name ){
            if( is_numeric( $v[$name] ) ){
                $value[$name] = $v[$name] + 0;
            }
        }
        $value['conditions'] = $v['conditions'];

        $location = array();
        foreach( array( 'latitude' => $place['latitude'] ?? null, 'longitude' => $place['longitude'] ?? null, 'tz' => $tz ) as $name => $known ){
            if( $known !== null ){
                $location[$name] = $known;
            }
        }
        $location['values'] = array( $value );
        return array( 'source' => $source, 'location' => $location );
    }
}
?>
