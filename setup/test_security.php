<?php
/**
 *  Security checks that need no database or web server: callbackURL allowlist and the
 *  Garmin webhook key. Run from setup/: `php test_security.php`. Exit 1 on any failure.
 *  Also run by `test.py full`.
 */
include_once( '../api/shared.php' );

$failed = 0;
function check( $ok, $name ){
    global $failed;
    printf( "%s %s".PHP_EOL, $ok ? 'PASS' : 'FAIL', $name );
    if( ! $ok ){
        $failed++;
    }
}

function process_with_config( array $config ){
    $process = ( new ReflectionClass( 'GarminProcess' ) )->newInstanceWithoutConstructor();
    $process->api_config = $config;
    return $process;
}

$p = process_with_config( array() );
foreach( array(
    'https://apis.garmin.com/wellness-api/rest/activityFile?id=1&token=x' => true,
    'https://healthapi.garmin.com/wellness-api/rest/activityFile?id=1' => true,
    'https://APIS.GARMIN.COM/wellness-api/rest/activityFile?id=1' => true,
    'http://apis.garmin.com/wellness-api/rest/activityFile?id=1' => false,
    'https://apis.garmin.com.evil.example/x' => false,
    'https://evil.example/https://apis.garmin.com/' => false,
    'https://apis.garmin.com@evil.example/x' => false,
    'https://user:pass@apis.garmin.com/x' => false,
    'https://apis.garmin.com:8443/x' => false,
    'http://169.254.169.254/metadata/v1/' => false,
    'http://db:3306/' => false,
    'file:///etc/passwd' => false,
    'https://evil.example\\@apis.garmin.com/' => false,
    'https://apis.garmin.com#@evil.example/' => false,
    'https://evil.example%2f@apis.garmin.com/' => false,
    "https://apis.garmin.com\t.evil/" => false,
    'https://apis.garmin.com' => true,
    '' => false,
    ) as $url => $expected ){
    check( $p->is_garmin_callback_url( $url ) === $expected, sprintf( 'callbackURL %s %s', $expected ? 'allowed' : 'refused', $url === '' ? '(empty)' : $url ) );
}
$mock = process_with_config( array( 'garmin_callback_origins' => array( 'http://app' ) ) );
check( $mock->is_garmin_callback_url( 'http://app/mock/garmin/activity_file.php?id=1' ), 'configured origin allowed' );
check( ! $mock->is_garmin_callback_url( 'https://apis.garmin.com/x' ), 'configured origins replace the default' );

check( $p->garmin_webhook_key_valid( NULL ), 'webhook accepted when no secret configured' );
$k = process_with_config( array( 'garmin_webhook_secret' => '0123456789abcdef' ) );
check( $k->garmin_webhook_key_valid( '0123456789abcdef' ), 'webhook accepted with the key' );
check( ! $k->garmin_webhook_key_valid( NULL ), 'webhook refused without key' );
check( ! $k->garmin_webhook_key_valid( '' ), 'webhook refused with empty key' );
check( ! $k->garmin_webhook_key_valid( '0123456789abcdeX' ), 'webhook refused with wrong key' );
check( ! $k->garmin_webhook_key_valid( array( '0123456789abcdef' ) ), 'webhook refused with array key' );

$paging = ( new ReflectionClass( 'Paging' ) )->newInstanceWithoutConstructor();
$paging->token_id = 7;
$paging->cs_user_id = 42;
check( $paging->owner_condition( 'fitfiles.cs_user_id' ) === ' AND fitfiles.cs_user_id = 42', 'user request limited to own rows' );
unset( $paging->cs_user_id );
check( $paging->owner_condition( 'cs_user_id' ) === ' AND cs_user_id = 0', 'token without user matches nothing' );
$paging->token_id = Paging::SYSTEM_TOKEN;
check( $paging->owner_condition( 'cs_user_id' ) === '', 'system token not limited' );

printf( "%d failed".PHP_EOL, $failed );
exit( $failed > 0 ? 1 : 0 );
