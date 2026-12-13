<?php
/**
 *  Mock of Garmin's activity backfill endpoint (GET wellness-api/rest/backfill/activities),
 *  for the dev stack (http://app/mock/garmin/backfill.php) and setup/test_backfill_db.php
 *  (served by `php -S`). Standalone: no config, no database.
 *
 *  Bearer tokens are the OAuth 2.0 mock's: at.<base64url userId>.<random>, ".stale" gets a 401.
 *  The userId decides the answer:
 *      nohistory...  412 (the user didn't grant historical data)
 *      flaky...      503
 *      anything else 202, or 409 for a range already requested
 *  A range over 30 days, or a missing or reversed one, gets a 400.
 *  Each request is appended as one JSON line to $MOCK_BACKFILL_LOG (default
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

$seen = [];
if( is_file( $log ) ){
    foreach( file( $log, FILE_IGNORE_NEW_LINES ) as $line ){
        $r = json_decode( $line, true );
        if( ( $r['code'] ?? 0 ) == 202 ){
            $seen[] = sprintf( '%s:%d:%d', $r['userId'], $r['start'], $r['end'] );
        }
    }
}

if( $_SERVER['REQUEST_METHOD'] !== 'GET' ){
    $code = 405;
}else if( ! $userId || substr( $token, -6 ) === '.stale' ){
    $code = 401;
}else if( $start <= 0 || $end <= $start || $end - $start > 30 * 86400 ){
    $code = 400;
}else if( strpos( $userId, 'nohistory' ) === 0 ){
    $code = 412;
}else if( strpos( $userId, 'flaky' ) === 0 ){
    $code = 503;
}else if( in_array( sprintf( '%s:%d:%d', $userId, $start, $end ), $seen, true ) ){
    $code = 409;
}else{
    $code = 202;
}
file_put_contents( $log, json_encode( [ 'userId' => $userId, 'start' => $start, 'end' => $end, 'code' => $code ] ) . "\n", FILE_APPEND | LOCK_EX );
reply( $code, $code >= 400 ? [ 'errorMessage' => "mock $code" ] : null );
