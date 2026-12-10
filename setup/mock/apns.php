<?php
/**
 *  Mock APNs for setup/test_notifications_db.php, served by `php -S`.
 *  Appends each request (path, headers, JSON body) as one JSON line to $MOCK_APNS_LOG.
 *  Device tokens decide the answer:
 *      dead...  410 Unregistered (the server must disable the device)
 *      bad...   400 BadDeviceToken (also a dead token)
 *      fail...  500 InternalServerError (a retryable failure)
 *      anything else  200 with an apns-id
 */
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$headers = function_exists( 'getallheaders' ) ? array_change_key_case( getallheaders(), CASE_LOWER ) : [];
$log = getenv( 'MOCK_APNS_LOG' );
if( $log ){
    file_put_contents( $log, json_encode( [ 'path' => $path, 'headers' => $headers, 'body' => json_decode( file_get_contents( 'php://input' ), true ) ] ) . "\n", FILE_APPEND | LOCK_EX );
}
$token = basename( $path );
$answers = [ 'dead' => [ 410, 'Unregistered' ], 'bad' => [ 400, 'BadDeviceToken' ], 'fail' => [ 500, 'InternalServerError' ] ];
foreach( $answers as $prefix => $answer ){
    if( strpos( $token, $prefix ) === 0 ){
        http_response_code( $answer[0] );
        header( 'apns-id: ERR-' . $token );
        header( 'Content-Type: application/json' );
        echo json_encode( [ 'reason' => $answer[1] ] );
        exit;
    }
}
http_response_code( 200 );
header( 'apns-id: ID-' . $token );
