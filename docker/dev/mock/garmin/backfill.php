<?php
/**
 *  Mock of Garmin's backfill endpoint (GET wellness-api/rest/backfill/activities, or a health
 *  type with ?type=<name>: backfill.php?type=dailies, see url_oauth2_backfill_health),
 *  for the dev stack (http://app/mock/garmin/backfill.php) and setup/test_backfill_db.php
 *  (served by `php -S`). Standalone: no config, no database.
 *
 *  Bearer tokens are the OAuth 2.0 mock's: at.<base64url userId>.<random>, ".stale" gets a 401.
 *  The userId decides the answer:
 *      nohistory...  412 (the user didn't grant historical data)
 *      nohealth...   412 for health types only, a message that doesn't name historical data
 *      flaky...      503
 *      anything else 202, or 409 for a range already requested
 *  A range over 30 days, or a missing or reversed one, gets a 400.
 *  So does a health window that starts more than 31 days ago ("before min start time"). That is
 *  Garmin's own limit, on purpose not the server's Backfill::HEALTH_MAX_DAYS, which is a day less.
 *  The 409 is per type. Each request is appended as one JSON line to $MOCK_BACKFILL_LOG (default
 *  /var/www/tmp/mock_backfill_requests), which also remembers the ranges for the 409.
 */
function reply( $code, $data = null ){
    http_response_code( $code );
    if( $data !== null ){
        header( 'Content-Type: application/json' );
        print( json_encode( $data ) );
    }
    exit;
}

$log = getenv( 'MOCK_BACKFILL_LOG' ) ?: '/var/www/tmp/mock_backfill_requests';
$headers = function_exists( 'getallheaders' ) ? array_change_key_case( getallheaders(), CASE_LOWER ) : [];
$auth = $headers['authorization'] ?? '';
$token = stripos( $auth, 'Bearer ' ) === 0 ? trim( substr( $auth, 7 ) ) : '';
$parts = explode( '.', $token );
$userId = count( $parts ) >= 3 && $parts[0] === 'at' ? base64_decode( strtr( $parts[1], '-_', '+/' ) ) : '';
$start = intval( $_GET['summaryStartTimeInSeconds'] ?? 0 );
$end = intval( $_GET['summaryEndTimeInSeconds'] ?? 0 );
$type = preg_replace( '/[^A-Za-z]/', '', (string)( $_GET['type'] ?? 'activities' ) );

$seen = [];
if( is_file( $log ) ){
    foreach( file( $log, FILE_IGNORE_NEW_LINES ) as $line ){
        $r = json_decode( $line, true );
        if( ( $r['code'] ?? 0 ) == 202 ){
            $seen[] = sprintf( '%s:%s:%d:%d', $r['userId'], $r['type'] ?? 'activities', $r['start'], $r['end'] );
        }
    }
}

if( $_SERVER['REQUEST_METHOD'] !== 'GET' ){
    $code = 405;
}else if( ! $userId || substr( $token, -6 ) === '.stale' ){
    $code = 401;
}else if( $start <= 0 || $end <= $start || $end - $start > 30 * 86400 ){
    $code = 400;
}else if( $type !== 'activities' && $start < time() - 31 * 86400 ){
    $code = 400;
}else if( strpos( $userId, 'nohistory' ) === 0 ){
    $code = 412;
}else if( strpos( $userId, 'nohealth' ) === 0 && $type !== 'activities' ){
    $code = 412;
}else if( strpos( $userId, 'flaky' ) === 0 ){
    $code = 503;
}else if( in_array( sprintf( '%s:%s:%d:%d', $userId, $type, $start, $end ), $seen, true ) ){
    $code = 409;
}else{
    $code = 202;
}
file_put_contents( $log, json_encode( [ 'userId' => $userId, 'type' => $type, 'start' => $start, 'end' => $end, 'code' => $code ] ) . "\n", FILE_APPEND | LOCK_EX );
$message = $code == 412 && strpos( $userId, 'nohistory' ) === 0 ? 'mock 412: required HISTORICAL_DATA_EXPORT' : ( $code == 412 ? "mock 412: $type not shared" : "mock $code" );
reply( $code, $code >= 400 ? [ 'errorMessage' => $message ] : null );
