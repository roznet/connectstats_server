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

// Bug reports: a text made to stop the check for hidden characters is still shown whole
include_once( '../bugreport/review.php' );
check( ReportReview::visible( "a\u{200B}é\xff" ) === 'a[U+200B]é[byte FF]', 'bug report: hidden and broken characters written out' );
$limits = array( 'pcre.jit' => ini_get( 'pcre.jit' ), 'pcre.backtrack_limit' => ini_get( 'pcre.backtrack_limit' ) );
ini_set( 'pcre.jit', '0' );
ini_set( 'pcre.backtrack_limit', '1' );
$shown = ReportReview::visible( 'START ' . str_repeat( 'é', 5000 ) . "\xff\u{200B} END" );
check( preg_last_error() != PREG_NO_ERROR, 'bug report: (this text does stop the check)' );
check( $shown === 'START ' . str_repeat( '[byte C3][byte A9]', 5000 ) . '[byte FF][byte E2][byte 80][byte 8B] END', 'bug report: and is written out to its end all the same' );
foreach( $limits as $name => $value ){
    ini_set( $name, $value );
}

$paging = ( new ReflectionClass( 'Paging' ) )->newInstanceWithoutConstructor();
$paging->token_id = 7;
$paging->cs_user_id = 42;
check( $paging->owner_condition( 'fitfiles.cs_user_id' ) === ' AND fitfiles.cs_user_id = 42', 'user request limited to own rows' );
unset( $paging->cs_user_id );
check( $paging->owner_condition( 'cs_user_id' ) === ' AND cs_user_id = 0', 'token without user matches nothing' );
$paging->token_id = Paging::SYSTEM_TOKEN;
check( $paging->owner_condition( 'cs_user_id' ) === '', 'system token not limited' );

// Storage paths built from webhook data stay under assets/users/
foreach( array(
    array( array( 'file_id' => 12, 'cs_user_id' => 5, 'fileType' => 'FIT' ), 'assets/users/5/fit/12.fit' ),
    array( array( 'file_id' => 12, 'cs_user_id' => 5, 'fileType' => 'TCX' ), 'assets/users/5/tcx/12.tcx' ),
    array( array( 'file_id' => 12, 'userId' => 'ab-12', 'fileType' => 'gpx' ), 'assets/users/ab-12/gpx/12.gpx' ),
    array( array( 'file_id' => 12, 'cs_user_id' => 5, 'fileType' => 'x/../../../../var/www/html/prod/api/s.php' ), 'assets/users/5/fit/12.fit' ),
    array( array( 'file_id' => 12, 'userId' => '../../../etc', 'fileType' => 'fit' ), 'assets/users/unknown/fit/12.fit' ),
    array( array( 'file_id' => '12/../x', 'cs_user_id' => '5/..', 'fileType' => 'fit' ), 'assets/users/5/fit/12.fit' ),
    ) as list( $row, $expected ) ){
    $got = $p->file_path_for_file_row( $row );
    check( $got === $expected, sprintf( 'file path %s', $got ) );
}
foreach( array( 'assets/users/5/fit/12.fit' => true, '../x' => false, 'assets/../../x' => false, '/etc/passwd' => false, '' => false, 'a/..' => false, 'a/..b/c' => true ) as $path => $expected ){
    check( GarminProcess::is_safe_storage_path( $path ) === $expected, sprintf( 'storage path %s %s', $path === '' ? '(empty)' : $path, $expected ? 'allowed' : 'refused' ) );
}

// --- S3: https to the region's host, and a write that fails says so

$p = process_with_config( array( 's3_access_key' => 'test', 's3_secret_key' => 'test', 's3_region' => 'eu-west-2' ) );
$p->status = new StatusCollector();
$p->s3();
check( S3::$useSSL && S3::$useSSLValidation, 'S3 over https, certificate checked' );
check( S3::$endpoint === 's3.eu-west-2.amazonaws.com' && S3::getRegion() === 'eu-west-2', 'S3 host of the region' );
check( S3::$timeout === GarminProcess::S3_REQUEST_SECONDS, 'S3 requests have a time limit' );
check( GarminProcess::s3_endpoint( '' ) === 's3.amazonaws.com', 'S3 host without a region' );
S3::$endpoint = '127.0.0.1:1'; // nothing listens there
check( @$p->save_to_s3_bucket( 'test.bucket', 'assets/x.fit', 'data' ) === false, 'S3 write refused: false' );
$p->api_config['sandbox'] = true;
ob_start();
$sandboxed = $p->save_to_s3_bucket( 'test.bucket', 'assets/x.fit', 'data' );
ob_end_clean();
check( $sandboxed === true, 'S3 write skipped in the sandbox: true' );
$dir = sys_get_temp_dir() . '/cs_test_storage_' . getmypid();
check( $p->save_to_s3_bucket( "localhost:$dir", 'assets/x.fit', 'data' ) === true && file_get_contents( "$dir/assets/x.fit" ) === 'data', 'local write: true' );
check( @$p->save_to_s3_bucket( "localhost:$dir/assets/x.fit", 'assets/y.fit', 'data' ) === false, 'local write refused: false' );
check( $p->save_to_s3_bucket( "localhost:$dir", '../x.fit', 'data' ) === false, 'unsafe path: false' );
unlink( "$dir/assets/x.fit" );
rmdir( "$dir/assets" );
rmdir( $dir );

printf( "%d failed".PHP_EOL, $failed );
exit( $failed > 0 ? 1 : 0 );
