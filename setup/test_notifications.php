<?php
/**
 *  Unit tests for push notifications (api/lib/Apns.php): no database, no network.
 *
 *      php setup/test_notifications.php      # exit code 0 when all pass
 *
 *  test.py full runs it too.
 */

include_once( __DIR__ . '/../api/lib/Apns.php' );

$failures = 0;
$count = 0;

function check( $cond, $name, $detail = '' ){
    global $failures, $count;
    $count++;
    if( $cond ){
        printf( "  ok   %s\n", $name );
    }else{
        $failures++;
        printf( "  FAIL %s %s\n", $name, $detail );
    }
}

// Raw R||S back to DER, to verify a JWT signature with openssl
function raw_to_der( string $raw ) : string {
    $enc = function( string $int ){
        $int = ltrim( $int, "\x00" );
        if( $int === '' ){
            $int = "\x00";
        }
        if( ord( $int[0] ) & 0x80 ){
            $int = "\x00" . $int;
        }
        return "\x02" . chr( strlen( $int ) ) . $int;
    };
    $body = $enc( substr( $raw, 0, 32 ) ) . $enc( substr( $raw, 32, 32 ) );
    return "\x30" . chr( strlen( $body ) ) . $body;
}

function base64url_decode( string $s ) : string {
    return base64_decode( strtr( $s, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ) );
}

echo "Provider token\n";

$key = openssl_pkey_new( [ 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ] );
openssl_pkey_export( $key, $pem );
$public = openssl_pkey_get_details( $key )['key'];

$all_ok = true;
for( $i = 0; $i < 50; $i++ ){
    $token = Apns::make_token( $pem, 'KEYID12345', 'TEAMID1234', 1700000000 + $i );
    $parts = explode( '.', $token );
    $raw = base64url_decode( $parts[2] );
    $valid = strlen( $raw ) == 64 && openssl_verify( $parts[0] . '.' . $parts[1], raw_to_der( $raw ), $public, OPENSSL_ALGO_SHA256 ) === 1;
    $urlsafe = strpbrk( $token, '+/=' ) === false;
    if( ! $valid || ! $urlsafe ){
        $all_ok = false;
    }
}
check( $all_ok, 'ES256 signature is 64 byte R||S, verifies, base64url (50 tokens)' );

$token = Apns::make_token( $pem, 'KEYID12345', 'TEAMID1234', 1700000000 );
$parts = explode( '.', $token );
$header = json_decode( base64url_decode( $parts[0] ), true );
$claims = json_decode( base64url_decode( $parts[1] ), true );
check( $header == [ 'alg' => 'ES256', 'kid' => 'KEYID12345' ], 'token header' );
check( $claims == [ 'iss' => 'TEAMID1234', 'iat' => 1700000000 ], 'token claims' );

check( Apns::der_to_raw_signature( 'garbage' ) === NULL, 'malformed DER rejected' );

$dir = sys_get_temp_dir() . '/apns_test_' . getmypid();
mkdir( $dir );
file_put_contents( "$dir/key.p8", $pem );
$config = [ 'apn_keyfile' => "$dir/key.p8", 'apn_keyid' => 'KEYID12345', 'apn_teamid' => 'TEAMID1234',
            'apn_bundleid' => 'net.ro-z.connectstats', 'apn_url' => 'https://api.push.apple.com' ];

$apns = new Apns( $config, $dir );
$t1 = $apns->provider_token( 1700000000 );
$t2 = $apns->provider_token( 1700000000 + 1200 );
check( $t1 && $t1 === $t2, 'token reused within its lifetime' );
$other = new Apns( $config, $dir );
check( $other->provider_token( 1700000000 + 1800 ) === $t1, 'token shared through the cache file between processes' );
$t3 = $apns->provider_token( 1700000000 + Apns::TOKEN_LIFETIME + 1 );
check( $t3 && $t3 !== $t1, 'token renewed after its lifetime' );
check( count( $apns->missing_config() ) == 0, 'config complete' );
check( ( new Apns( [] ) )->missing_config() == [ 'apn_keyfile', 'apn_keyid', 'apn_teamid', 'apn_bundleid', 'apn_url' ], 'missing config listed' );
array_map( 'unlink', glob( "$dir/*" ) );
rmdir( $dir );

echo "Request\n";

$headers = Apns::headers( [ 'aps' => [ 'alert' => [ 'title' => 't' ], 'content-available' => 1 ] ], 'TOKEN', 'net.ro-z.connectstats', '1234', 1700086400 );
check( in_array( 'apns-push-type: alert', $headers ), 'alert push type header sent as a string' );
check( in_array( 'apns-priority: 10', $headers ), 'alert priority 10' );
check( in_array( 'apns-collapse-id: 1234', $headers ), 'collapse id' );
check( in_array( 'apns-expiration: 1700086400', $headers ), 'expiration' );
check( in_array( 'authorization: bearer TOKEN', $headers ) && in_array( 'apns-topic: net.ro-z.connectstats', $headers ), 'auth and topic' );
check( count( array_filter( array_keys( $headers ), 'is_string' ) ) == 0, 'no associative keys (curl ignores them)' );
$headers = Apns::headers( [ 'aps' => [ 'content-available' => 1 ] ], 'TOKEN', 'topic' );
check( in_array( 'apns-push-type: background', $headers ) && in_array( 'apns-priority: 5', $headers ), 'background push type and priority 5' );

check( $apns->url_for_environment( 'sandbox' ) == Apns::SANDBOX_URL, 'sandbox device uses sandbox host' );
check( $apns->url_for_environment( NULL ) == 'https://api.push.apple.com', 'unknown environment uses production' );

check( Apns::is_dead_token( 410, 'Unregistered' ), '410 disables the device' );
check( Apns::is_dead_token( 400, 'BadDeviceToken' ), 'BadDeviceToken disables the device' );
check( ! Apns::is_dead_token( 400, 'BadCollapseId' ), 'other 400 keeps the device' );
check( ! Apns::is_dead_token( 429, 'TooManyRequests' ), '429 keeps the device' );

$raw = "HTTP/2 410\r\napns-id: ABC-123\r\n\r\n{\"reason\":\"Unregistered\",\"timestamp\":1}";
$header_size = strpos( $raw, "\r\n\r\n" ) + 4;
$parsed = Apns::parse_response( $raw, $header_size );
check( $parsed['headers']['apns-id'] == 'ABC-123' && $parsed['reason'] == 'Unregistered', 'response parsed' );

echo "Text\n";

$run = [ 'activityType' => 'RUNNING', 'distanceInMeters' => 10000, 'durationInSeconds' => 3000, 'activityName' => 'Morning Run' ];
$text = ActivityNotification::text( [ $run ] );
check( $text == [ 'title' => 'Running', 'body' => 'Morning Run: 10.00 km in 50:00, 5:00 /km' ], 'run: type, name, distance, time, pace', json_encode( $text ) );
$text = ActivityNotification::text( [ $run ], 'imperial' );
check( $text['body'] == 'Morning Run: 6.21 mi in 50:00, 8:03 /mi', 'run in miles', $text['body'] );

$ride = [ 'activityType' => 'CYCLING', 'distanceInMeters' => 40123, 'durationInSeconds' => 4980 ];
$text = ActivityNotification::text( [ $ride ] );
check( $text == [ 'title' => 'Cycling', 'body' => '40.12 km in 1:23:00' ], 'ride: no pace, hours', json_encode( $text ) );

$strength = [ 'activityType' => 'STRENGTH_TRAINING', 'durationInSeconds' => 2700 ];
$text = ActivityNotification::text( [ $strength ] );
check( $text == [ 'title' => 'Strength training', 'body' => '45:00' ], 'no distance: duration only', json_encode( $text ) );

$text = ActivityNotification::text( [ [] ] );
check( $text == [ 'title' => 'Activity', 'body' => 'New activity available' ], 'missing fields fall back', json_encode( $text ) );

$text = ActivityNotification::text( [ $ride, $run ] );
check( $text['title'] == '2 new activities' && $text['body'] == "Cycling 40.12 km in 1:23:00\nRunning 10.00 km in 50:00, 5:00 /km", 'several activities in one push', json_encode( $text ) );

check( ActivityNotification::is_notifiable( $run ), 'run is notifiable' );
check( ! ActivityNotification::is_notifiable( [ 'activityType' => 'TRANSITION' ] ), 'transition skipped' );
check( ! ActivityNotification::is_notifiable( $run + [ 'parentSummaryId' => '1' ] ), 'multisport leg skipped (summary)' );
check( ! ActivityNotification::is_notifiable( $run, 42 ), 'multisport leg skipped (linked parent)' );

$payload = ActivityNotification::payload( [ $run ], [ 77 ] );
check( $payload['aps']['content-available'] == 1 && isset( $payload['aps']['alert']['title'] ), 'alert and background fetch' );
check( $payload['activity_id'] == 77 && ! isset( $payload['activity_ids'] ) && ! isset( $payload['cs_user_id'] ), 'activity id, no user id' );
check( $payload['aps']['thread-id'] == 'running', 'thread per activity type' );
$payload = ActivityNotification::payload( [ $ride, $run ], [ 76, 77 ], 'metric' );
check( $payload['activity_id'] == 77 && $payload['activity_ids'] == [ 76, 77 ] && $payload['aps']['badge'] == 2, 'several: latest id, all ids, badge count' );
$payload = ActivityNotification::payload( [ $run ], [ 77 ], 'metric', 2 );
check( ! isset( $payload['aps']['content-available'] ), 'push type 2 has no background fetch' );
check( strlen( json_encode( ActivityNotification::payload( array_fill( 0, 10, $run ), range( 1, 10 ) ) ) ) < 4096, 'payload under the 4 KB APNs limit for 10 activities' );

printf( "\n%d tests, %d failed\n", $count, $failures );
exit( $failures == 0 ? 0 : 1 );
?>
