<?php
/**
 *  The only route of the `fit-reader` service: a stored FIT file as JSON, for the MCP service
 *  (api/lib/FitReader.php, designs/mcp-tools.md, "Reading FIT files").
 *
 *      GET /fit?file_id=N&cs_user_id=N[&records=1[&location=1]]      header X-Fit-Reader-Secret
 *
 *  Here and not in api/, so that `app` never serves it: its vhost refuses docker/, and it has
 *  neither the secret nor the password this needs.
 */
error_reporting( E_ALL & ~E_DEPRECATED );
ob_start(); // the library may print: the answer is the JSON and nothing else

function answer( int $http, array $body ) : never {
    ob_end_clean();
    http_response_code( $http );
    header( 'Content-Type: application/json' );
    header( 'Cache-Control: no-store' );
    echo json_encode( $body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    exit;
}

$secret = (string)getenv( 'CS_FIT_READER_SECRET' );
if( strlen( $secret ) < 24 || ! getenv( 'CS_FIT_READER_DB_USER' ) || ! getenv( 'CS_FIT_READER_DB_PASSWORD' ) ){
    error_log( 'fit-reader: CS_FIT_READER_SECRET (24 characters or more) and CS_FIT_READER_DB_PASSWORD must be set' );
    answer( 503, array( 'status' => 'unavailable' ) );
}
// Before anything else is read: the default network has other containers on it
if( ! hash_equals( $secret, (string)( $_SERVER['HTTP_X_FIT_READER_SECRET'] ?? '' ) ) ){
    answer( 403, array( 'status' => 'refused' ) );
}
$file_id = filter_input( INPUT_GET, 'file_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
$cs_user_id = filter_input( INPUT_GET, 'cs_user_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
if( $_SERVER['REQUEST_METHOD'] !== 'GET' || ! $file_id || ! $cs_user_id ){
    answer( 400, array( 'status' => 'bad_request' ) );
}

try {
    include_once( __DIR__.'/../../api/shared.php' );
    include_once( __DIR__.'/../../api/lib/FitReader.php' );
    include( 'config.php' );
    $api_config['db_username'] = getenv( 'CS_FIT_READER_DB_USER' );
    $api_config['db_password'] = getenv( 'CS_FIT_READER_DB_PASSWORD' );
    $rv = ( new FitReader( $api_config ) )->read( $file_id, $cs_user_id, ( $_GET['records'] ?? '' ) === '1', ( $_GET['location'] ?? '' ) === '1' );
} catch( \Throwable $e ){
    error_log( sprintf( 'fit-reader: file %d: %s', $file_id, $e->getMessage() ) );
    answer( 503, array( 'status' => 'unavailable' ) );
}
answer( 200, $rv );
