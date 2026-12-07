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
 * Apple Push Notification service client (see designs/notifications.md).
 *
 * - Token based auth: one ES256 JWT, cached on disk and reused for TOKEN_LIFETIME seconds.
 *   APNs wants a token refreshed no more than once every 20 minutes and no less than once
 *   an hour, and answers 429 TooManyProviderTokenUpdates when it changes too often.
 * - The signature is the raw R||S pair, base64url encoded, as JWT ES256 requires
 *   (openssl_sign returns DER).
 * - One curl handle per process, so several pushes share the HTTP/2 connection.
 *
 * No database access here: the caller records results and disables dead tokens.
 */
class Apns {
    /** Seconds a provider token is reused (APNs: between 20 and 60 minutes) */
    const TOKEN_LIFETIME = 2400;

    const PRODUCTION_URL = 'https://api.push.apple.com';
    const SANDBOX_URL = 'https://api.sandbox.push.apple.com';

    private $config;
    private $cache_dir;
    private $curl = NULL;
    private $token = NULL;
    private $token_iat = 0;

    /**
     *  config: the server api_config (apn_keyfile, apn_keyid, apn_teamid, apn_bundleid, apn_url, apn_url_sandbox)
     *  cache_dir: writable directory for the cached provider token, NULL to keep it in memory only
     */
    function __construct( array $config, ?string $cache_dir = NULL ){
        $this->config = $config;
        $this->cache_dir = $cache_dir;
    }

    function __destruct(){
        if( $this->curl ){
            curl_close( $this->curl );
        }
    }

    /** Missing config keys, empty when push can be sent */
    function missing_config() : array {
        $missing = [];
        foreach( [ 'apn_keyfile', 'apn_keyid', 'apn_teamid', 'apn_bundleid', 'apn_url' ] as $key ){
            if( ! isset( $this->config[$key] ) || $this->config[$key] === '' ){
                $missing[] = $key;
            }
        }
        return $missing;
    }

    static function base64url( string $data ) : string {
        return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
    }

    /**
     *  Convert an ECDSA DER signature (SEQUENCE { INTEGER r, INTEGER s }) into the
     *  64 byte R||S form used by JWT ES256. Returns NULL if the DER is malformed.
     */
    static function der_to_raw_signature( string $der, int $part_length = 32 ) : ?string {
        $pos = 0;
        $len = strlen( $der );
        if( $len < 8 || ord( $der[$pos++] ) != 0x30 ){
            return NULL;
        }
        // sequence length, short or long form
        $seq_len = ord( $der[$pos++] );
        if( $seq_len & 0x80 ){
            $n = $seq_len & 0x7f;
            $pos += $n;
        }
        $parts = [];
        for( $i = 0; $i < 2; $i++ ){
            if( $pos >= $len || ord( $der[$pos++] ) != 0x02 ){
                return NULL;
            }
            $int_len = ord( $der[$pos++] );
            $int = substr( $der, $pos, $int_len );
            $pos += $int_len;
            // drop the sign padding, then left pad to the curve size
            $int = ltrim( $int, "\x00" );
            if( strlen( $int ) > $part_length ){
                return NULL;
            }
            $parts[] = str_pad( $int, $part_length, "\x00", STR_PAD_LEFT );
        }
        return $parts[0] . $parts[1];
    }

    /** Build a signed provider token for the given issue time */
    static function make_token( string $key_pem, string $key_id, string $team_id, int $iat ) : ?string {
        $key = openssl_pkey_get_private( $key_pem );
        if( ! $key ){
            return NULL;
        }
        $header = self::base64url( json_encode( [ 'alg' => 'ES256', 'kid' => $key_id ] ) );
        $claims = self::base64url( json_encode( [ 'iss' => $team_id, 'iat' => $iat ] ) );
        $der = '';
        if( ! openssl_sign( $header . '.' . $claims, $der, $key, OPENSSL_ALGO_SHA256 ) ){
            return NULL;
        }
        $raw = self::der_to_raw_signature( $der );
        if( $raw === NULL ){
            return NULL;
        }
        return $header . '.' . $claims . '.' . self::base64url( $raw );
    }

    private function token_cache_path() : ?string {
        if( $this->cache_dir && is_dir( $this->cache_dir ) && is_writable( $this->cache_dir ) ){
            $kid = preg_replace( '/[^A-Za-z0-9]/', '', $this->config['apn_keyid'] ?? 'none' );
            return sprintf( '%s/apns_token_%s.json', $this->cache_dir, $kid );
        }
        return NULL;
    }

    /**
     *  The provider token, reused until it is TOKEN_LIFETIME old. Shared through a file
     *  between the queue workers, so several processes do not each make their own.
     */
    function provider_token( ?int $now = NULL ) : ?string {
        $now = $now ?? time();
        if( $this->token && ( $now - $this->token_iat ) < self::TOKEN_LIFETIME ){
            return $this->token;
        }
        $path = $this->token_cache_path();
        if( $path && file_exists( $path ) ){
            $cached = json_decode( (string) file_get_contents( $path ), true );
            if( isset( $cached['token'], $cached['iat'] ) && ( $now - intval( $cached['iat'] ) ) < self::TOKEN_LIFETIME && intval( $cached['iat'] ) <= $now ){
                $this->token = $cached['token'];
                $this->token_iat = intval( $cached['iat'] );
                return $this->token;
            }
        }
        $keyfile = $this->config['apn_keyfile'] ?? '';
        $pem = is_readable( $keyfile ) ? file_get_contents( $keyfile ) : false;
        if( ! $pem ){
            return NULL;
        }
        $token = self::make_token( $pem, $this->config['apn_keyid'], $this->config['apn_teamid'], $now );
        if( ! $token ){
            return NULL;
        }
        $this->token = $token;
        $this->token_iat = $now;
        if( $path ){
            $tmp = $path . '.' . getmypid();
            if( file_put_contents( $tmp, json_encode( [ 'token' => $token, 'iat' => $now ] ) ) !== false ){
                chmod( $tmp, 0660 );
                rename( $tmp, $path );
            }
        }
        return $token;
    }

    /** Forget the provider token, for example after APNs answered ExpiredProviderToken */
    function reset_token(){
        $this->token = NULL;
        $this->token_iat = 0;
        $path = $this->token_cache_path();
        if( $path && file_exists( $path ) ){
            unlink( $path );
        }
    }

    /** APNs host for a device environment: 'sandbox' or anything else for production */
    function url_for_environment( ?string $environment ) : string {
        if( $environment === 'sandbox' ){
            return rtrim( $this->config['apn_url_sandbox'] ?? self::SANDBOX_URL, '/' );
        }
        return rtrim( $this->config['apn_url'] ?? self::PRODUCTION_URL, '/' );
    }

    /**
     *  Request headers, as the "name: value" strings CURLOPT_HTTPHEADER expects.
     *  A message with an alert is an alert push (priority 10), otherwise a background push (priority 5).
     */
    static function headers( array $message, string $token, string $topic, ?string $collapse_id = NULL, ?int $expiration = NULL ) : array {
        $is_alert = isset( $message['aps']['alert'] );
        $headers = [
            'authorization: bearer ' . $token,
            'apns-topic: ' . $topic,
            'apns-push-type: ' . ( $is_alert ? 'alert' : 'background' ),
            'apns-priority: ' . ( $is_alert ? '10' : '5' ),
        ];
        if( $collapse_id !== NULL && $collapse_id !== '' ){
            // APNs limit: 64 bytes
            $headers[] = 'apns-collapse-id: ' . substr( $collapse_id, 0, 64 );
        }
        if( $expiration !== NULL ){
            $headers[] = 'apns-expiration: ' . intval( $expiration );
        }
        return $headers;
    }

    /** True when APNs says the device token will never work again */
    static function is_dead_token( int $status, ?string $reason ) : bool {
        if( $status == 410 ){
            return true;
        }
        if( $status == 400 && in_array( $reason, [ 'BadDeviceToken', 'DeviceTokenNotForTopic' ] ) ){
            return true;
        }
        return false;
    }

    /** Split a raw curl response with headers into status headers (lowercase names) and body */
    static function parse_response( string $raw, int $header_size ) : array {
        $headers = [];
        foreach( explode( "\n", substr( $raw, 0, $header_size ) ) as $line ){
            $split = explode( ':', $line, 2 );
            if( count( $split ) == 2 ){
                $headers[ strtolower( trim( $split[0] ) ) ] = trim( $split[1] );
            }
        }
        $body = substr( $raw, $header_size );
        $decoded = json_decode( $body, true );
        return [
            'headers' => $headers,
            'body' => $body,
            'reason' => is_array( $decoded ) ? ( $decoded['reason'] ?? NULL ) : NULL,
        ];
    }

    /**
     *  Send one push. Returns [ 'status' => HTTP status or 0, 'apns_id' => ?, 'reason' => ?, 'error' => ? ]
     */
    function send( string $device_token, array $message, ?string $environment = NULL, ?string $collapse_id = NULL, ?int $expiration = NULL ) : array {
        $token = $this->provider_token();
        if( ! $token ){
            return [ 'status' => 0, 'apns_id' => NULL, 'reason' => NULL, 'error' => 'no provider token (key file?)' ];
        }
        if( ! $this->curl ){
            $this->curl = curl_init();
        }
        $url = sprintf( '%s/3/device/%s', $this->url_for_environment( $environment ), $device_token );
        curl_setopt_array( $this->curl, [
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2_0,
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => self::headers( $message, $token, $this->config['apn_bundleid'], $collapse_id, $expiration ),
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode( $message ),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADER => true,
        ] );
        $raw = curl_exec( $this->curl );
        if( $raw === false ){
            $error = curl_error( $this->curl );
            // start from a fresh connection next time
            curl_close( $this->curl );
            $this->curl = NULL;
            return [ 'status' => 0, 'apns_id' => NULL, 'reason' => NULL, 'error' => $error ];
        }
        $status = intval( curl_getinfo( $this->curl, CURLINFO_HTTP_CODE ) );
        $parsed = self::parse_response( $raw, intval( curl_getinfo( $this->curl, CURLINFO_HEADER_SIZE ) ) );
        if( $status == 403 && $parsed['reason'] == 'ExpiredProviderToken' ){
            $this->reset_token();
        }
        return [ 'status' => $status, 'apns_id' => $parsed['headers']['apns-id'] ?? NULL, 'reason' => $parsed['reason'], 'error' => NULL ];
    }
}

/**
 * Text of the "new activity" push, from the activity summaries Garmin sent
 * (the `activities.json` column plus `startTimeInSeconds`).
 */
class ActivityNotification {
    /** Activity types that never get a push of their own */
    const SKIPPED_TYPES = [ 'TRANSITION' ];

    /** Types where pace (time per distance) is shown instead of nothing */
    static function shows_pace( string $type ) : bool {
        return (bool) preg_match( '/RUN|WALK|HIK/', $type );
    }

    /**
     *  Whether the activity gets its own push: not a leg of a multisport activity
     *  (the parent is pushed) and not a transition.
     */
    static function is_notifiable( array $summary, $parent_activity_id = NULL ) : bool {
        if( intval( $parent_activity_id ) > 0 || isset( $summary['parentSummaryId'] ) ){
            return false;
        }
        $type = strtoupper( (string) ( $summary['activityType'] ?? '' ) );
        return ! in_array( $type, self::SKIPPED_TYPES );
    }

    /** RUNNING -> Running, STRENGTH_TRAINING -> Strength training */
    static function type_label( ?string $type ) : string {
        if( ! $type ){
            return 'Activity';
        }
        $words = strtolower( str_replace( '_', ' ', $type ) );
        return ucfirst( $words );
    }

    static function format_duration( $seconds ) : string {
        $seconds = intval( round( floatval( $seconds ) ) );
        $h = intdiv( $seconds, 3600 );
        $m = intdiv( $seconds % 3600, 60 );
        $s = $seconds % 60;
        if( $h > 0 ){
            return sprintf( '%d:%02d:%02d', $h, $m, $s );
        }
        return sprintf( '%d:%02d', $m, $s );
    }

    static function format_distance( float $meters, string $units ) : string {
        if( $units == 'imperial' ){
            return sprintf( '%.2f mi', $meters / 1609.344 );
        }
        return sprintf( '%.2f km', $meters / 1000.0 );
    }

    /** Pace from distance and duration, per km or per mile */
    static function format_pace( float $meters, float $seconds, string $units ) : ?string {
        if( $meters <= 0 || $seconds <= 0 ){
            return NULL;
        }
        $unit_meters = $units == 'imperial' ? 1609.344 : 1000.0;
        $pace = $seconds / ( $meters / $unit_meters );
        return sprintf( '%s /%s', self::format_duration( $pace ), $units == 'imperial' ? 'mi' : 'km' );
    }

    /** "10.19 km in 35:05, 3:27 /km" or "45:00" for an activity without distance */
    static function stats_line( array $summary, string $units ) : string {
        $meters = floatval( $summary['distanceInMeters'] ?? 0 );
        $seconds = floatval( $summary['durationInSeconds'] ?? 0 );
        if( $meters > 0 && $seconds > 0 ){
            $line = sprintf( '%s in %s', self::format_distance( $meters, $units ), self::format_duration( $seconds ) );
            $type = strtoupper( (string) ( $summary['activityType'] ?? '' ) );
            if( self::shows_pace( $type ) ){
                $line .= ', ' . self::format_pace( $meters, $seconds, $units );
            }
            return $line;
        }
        if( $meters > 0 ){
            return self::format_distance( $meters, $units );
        }
        if( $seconds > 0 ){
            return self::format_duration( $seconds );
        }
        return '';
    }

    /**
     *  [ 'title' => ..., 'body' => ... ] for one or several activities (oldest first).
     *  units: 'metric' or 'imperial'
     */
    static function text( array $summaries, string $units = 'metric' ) : array {
        $units = $units == 'imperial' ? 'imperial' : 'metric';
        $count = count( $summaries );
        if( $count == 0 ){
            return [ 'title' => 'ConnectStats', 'body' => 'New Activity Available!' ];
        }
        if( $count == 1 ){
            $summary = $summaries[0];
            $title = self::type_label( $summary['activityType'] ?? NULL );
            $stats = self::stats_line( $summary, $units );
            $name = trim( (string) ( $summary['activityName'] ?? '' ) );
            if( $name !== '' && $stats !== '' ){
                $body = sprintf( '%s: %s', $name, $stats );
            }else if( $stats !== '' ){
                $body = $stats;
            }else if( $name !== '' ){
                $body = $name;
            }else{
                $body = 'New activity available';
            }
            return [ 'title' => $title, 'body' => $body ];
        }
        $lines = [];
        foreach( $summaries as $summary ){
            $stats = self::stats_line( $summary, $units );
            $label = self::type_label( $summary['activityType'] ?? NULL );
            $lines[] = $stats !== '' ? sprintf( '%s %s', $label, $stats ) : $label;
        }
        return [ 'title' => sprintf( '%d new activities', $count ), 'body' => implode( "\n", $lines ) ];
    }

    /**
     *  Full APNs payload. Alert plus content-available, so the app can also fetch the
     *  activity in the background when iOS lets it.
     *  push_type 2 (never set by the app today) is an alert without background fetch.
     */
    static function payload( array $summaries, array $activity_ids, string $units = 'metric', int $push_type = 1 ) : array {
        $text = self::text( $summaries, $units );
        $aps = [
            'alert' => [ 'title' => $text['title'], 'body' => $text['body'] ],
            'badge' => max( 1, count( $summaries ) ),
            'sound' => 'default',
        ];
        if( $push_type != 2 ){
            $aps['content-available'] = 1;
        }
        if( count( $summaries ) == 1 && isset( $summaries[0]['activityType'] ) ){
            $aps['thread-id'] = strtolower( (string) $summaries[0]['activityType'] );
        }
        $message = [ 'aps' => $aps ];
        if( count( $activity_ids ) > 0 ){
            // the most recent activity, what a tap opens
            $message['activity_id'] = intval( end( $activity_ids ) );
            if( count( $activity_ids ) > 1 ){
                $message['activity_ids'] = array_map( 'intval', array_values( $activity_ids ) );
            }
        }
        return $message;
    }
}
?>
