<?php
/**
 *  Integration tests for the PHP side of the MCP sign-in (api/lib/McpPairing.php): the rules of
 *  pairing, and that access ends with every sign-out. The MCP service's part is played by plain
 *  UPDATEs; both real sides together are in connectstats_test/test_mcp.py.
 *
 *      php setup/test_mcp_db.php [-v]   # exit code 0 when all pass, -v shows the server log
 *
 *  Needs config.php on the include path, like every api script (test.py full runs it). It only
 *  touches its own rows (cs_user_id 990311-990314, invented) and deletes them before and after.
 *  Except one check, which ends every connection there is: local database only ('dev' table).
 */

chdir( __DIR__ . '/../api/garmin' );
include_once( '../shared.php' );

$failures = 0;
$count = 0;
$verbose = in_array( '-v', $argv );

function check( $cond, $name, $detail = '' ){
    global $failures, $count, $verbose;
    $logs = $verbose ? '' : ob_get_clean();
    $count++;
    if( $cond ){
        printf( "  ok   %s\n", $name );
    }else{
        $failures++;
        printf( "  FAIL %s %s\n", $name, is_string( $detail ) ? $detail : json_encode( $detail ) );
        echo $logs;
    }
    if( ! $verbose ){
        ob_start();
    }
}

const A = 990311;        // on the list, two OAuth 2.0 logins and one OAuth 1.0
const B = 990312;        // on the list, another user
const C = 990313;        // not on the list
const GONE = 990314;     // on the list, no such user
const SCOPES = [ 'activities:read' ];

$log = tempnam( sys_get_temp_dir(), 'cs_test_mcp_' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $log );
if( ! $verbose ){
    ob_start();
}

$p = new GarminProcess();
$p->verbose = false;
$p->ensure_schema();
if( ! $p->sql->table_exists( 'dev' ) ){
    fwrite( STDERR, "no `dev` table: local database only\n" );
    exit( 2 );
}
$sql = $p->sql;
$x = function( $s ) use ( $sql ){
    if( ! $sql->execute_query( $s ) ){
        fwrite( STDOUT, sprintf( "  SQL ERROR %s: %s\n", $s, $sql->lasterror ) );
    }
};
$one = function( $s ) use ( $sql ){ return array_values( $sql->query_first_row( $s ) ?? [ NULL ] )[0]; };
$mcp = new McpPairing( $sql, [ 'mcp_allowed_users' => [ A, B, GONE ] ] );

function cleanup(){
    global $x;
    $ids = implode( ',', [ A, B, C, GONE ] );
    $x( "DELETE FROM mcp_tokens WHERE connection_id IN (SELECT connection_id FROM mcp_connections WHERE cs_user_id IN ($ids))" );
    $x( "DELETE FROM mcp_logins WHERE login_id >= 990000000" );
    foreach( [ 'mcp_connections', 'mcp_pairings', 'mcp_history', 'health_settings', 'users_usage', 'tokens', 'users' ] as $table ){
        $x( "DELETE FROM `$table` WHERE cs_user_id IN ($ids)" );
    }
    $x( "DELETE FROM garmin_oauth2 WHERE userId LIKE 'mcp-test-%'" );
}
cleanup();
$t = [];
/** The rows of a signed-in user, again after a test signed them out */
function sign_in(){
    global $x, $one, $t;
    cleanup();
    foreach( [ A => 'mcp-test-a', B => 'mcp-test-b', C => 'mcp-test-c' ] as $id => $userId ){
        $x( "INSERT INTO users (cs_user_id, userId) VALUES ($id, '$userId')" );
        $x( "INSERT INTO garmin_oauth2 (userId, access_token, refresh_token) VALUES ('$userId', 'at.x', 'rt.x')" );
    }
    foreach( [ 'a1' => [ A, 'mcp-test-a', true ], 'a2' => [ A, 'mcp-test-a', true ], 'a_old' => [ A, 'mcp-test-a', false ],
               'b' => [ B, 'mcp-test-b', true ], 'c' => [ C, 'mcp-test-c', true ] ] as $name => [ $id, $userId, $oauth2 ] ){
        $x( sprintf( "INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret, server_token_hash) VALUES (%d, '%s', 'mcp-test-%s', 'secret', %s)",
                     $id, $userId, $name, $oauth2 ? "'" . hash( 'sha256', "mcp-test-$name" ) . "'" : 'NULL' ) );
        $t[$name] = intval( $one( "SELECT token_id FROM tokens WHERE userAccessToken = 'mcp-test-$name'" ) );
    }
}
/** As the MCP service: the code is typed in a browser that carries a sign-in */
function type_code( $pairing ){
    global $x, $one;
    $login = max( 990000000, intval( $one( 'SELECT MAX(login_id) FROM mcp_logins WHERE login_id >= 990000000' ) ) ) + 1;
    $x( sprintf( "INSERT INTO mcp_logins (login_id, browser_hash, step, client_id, client_name, browser, redirect_uri, oauth_state, code_challenge, scopes, created_at, expires_at) "
                 . "VALUES (%d, '%s', 'typed', 'https://client.example', 'Claude Code', 'Chrome on a Mac', 'http://localhost:1234/callback', 's', 'c', 'activities:read', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 600)",
                 $login, hash( 'sha256', "browser $login" ) ) );
    $x( sprintf( "UPDATE mcp_pairings SET pairing_state = 'typed', login_id = %d, typed_at = UNIX_TIMESTAMP(), expires_at = UNIX_TIMESTAMP() + 120 WHERE pairing_id = %d", $login, $pairing['pairing_id'] ) );
}
/** As the MCP service: a live connection of this user */
function connection( $id ){
    global $x, $one;
    $x( sprintf( "INSERT INTO mcp_connections (cs_user_id, pairing_id, client_id, client_name, browser, scopes, created_at, expires_at) "
                 . "SELECT %d, COALESCE(MAX(pairing_id), 0) + 990000000, 'https://client.example', 'Claude Code', 'Chrome on a Mac', 'activities:read', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 86400 FROM mcp_connections", $id ) );
    return intval( $one( 'SELECT LAST_INSERT_ID()' ) );
}
function why( $connection ){
    global $one;
    return $one( "SELECT revoked_why FROM mcp_connections WHERE connection_id = $connection AND revoked_at IS NOT NULL" );
}
function state( $pairing ){
    global $one;
    return $one( 'SELECT pairing_state FROM mcp_pairings WHERE pairing_id = ' . $pairing['pairing_id'] );
}

// --- who may connect

fwrite( STDOUT, "Who may connect\n" );
sign_in();
foreach( [ 'missing' => [], 'empty' => [ 'mcp_allowed_users' => [] ], 'not a list' => [ 'mcp_allowed_users' => '*' ], 'true' => [ 'mcp_allowed_users' => true ],
           'text' => [ 'mcp_allowed_users' => [ 'all', '*' ] ] ] as $name => $config ){
    $m = new McpPairing( $sql, $config );
    check( ! $m->is_allowed( A ) && ! $m->is_allowed( 0 ) && $m->start( A, SCOPES ) === false && $m->last_error == 'not_allowed', "list $name: nobody" );
}
check( $mcp->start( C, SCOPES, $t['c'] ) === false && $mcp->last_error == 'not_allowed', 'user not on the list' );
check( $mcp->start( GONE, SCOPES ) === false && $mcp->last_error == 'not_allowed', 'user who does not exist' );
check( $mcp->start( A, SCOPES, $t['a_old'] ) === false && $mcp->last_error == 'login_needed', 'app login with OAuth 1.0' );
check( $mcp->start( A, SCOPES, $t['b'] ) === false && $mcp->last_error == 'login_needed', 'login of another user' );
check( $mcp->start( A, SCOPES, 0 ) === false && $mcp->start( A, SCOPES, 999999999 ) === false, 'login that does not exist' );
check( $mcp->start( A, [] ) === false && $mcp->start( A, [ 'health:read' ] ) === false && $mcp->start( A, [ 'activities:read', 'admin' ] ) === false
       && $mcp->last_error == 'bad_scopes', 'permissions we do not have' );
check( $one( 'SELECT COUNT(*) FROM mcp_pairings WHERE cs_user_id IN (' . A . ',' . C . ')' ) == 0, 'no code was created by any of these' );

// --- health, once a tool needs it

/** McpPairing when health:read can be asked for */
class WithHealth extends McpPairing {
    const SCOPES = [ 'activities:read', 'health:read' ];
}
$h = new WithHealth( $sql, [ 'mcp_allowed_users' => [ A, B ] ] );
$both = [ 'activities:read', 'health:read' ];
check( $mcp->available_scopes( A ) == SCOPES, 'today: activities only' );
check( $h->available_scopes( A ) == SCOPES && ! $h->start( A, $both, $t['a1'] ) && $h->last_error == 'bad_scopes', 'health needs the user\'s flag' );
$x( sprintf( "INSERT INTO health_settings (cs_user_id, userId, enabled) VALUES (%d, 'mcp-test-a', 0), (%d, 'mcp-test-b', 1)", A, B ) );
check( $h->available_scopes( A ) == SCOPES && ! $h->start( A, $both, $t['a1'] ), 'turned off is not on, and another user\'s does not count' );
$x( 'UPDATE health_settings SET enabled = 1 WHERE cs_user_id = ' . A );
$both_code = $h->start( A, $both, $t['a1'] );
check( $h->available_scopes( A ) == $both && $both_code && $h->state( $both_code['pairing_id'], A, $t['a1'] )['scopes'] == $both, 'on: it can be chosen' );
$x( 'RENAME TABLE health_settings TO health_settings_gone' );
$r = [ $h->available_scopes( A ), $h->start( A, $both, $t['a1'] ), $h->last_error ];
$x( 'RENAME TABLE health_settings_gone TO health_settings' );
check( $r === [ false, false, 'database' ], 'the flag can not be read: no code', $r );
$x( 'UPDATE mcp_pairings SET pairing_state = \'refused\' WHERE cs_user_id = ' . A );

// --- the code

fwrite( STDOUT, "The code\n" );
$one_code = $mcp->start( A, SCOPES, $t['a1'] );
check( preg_match( '/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/D', $one_code['code'] ) && $one_code['expires_in'] == 180, 'format and lifetime' );
$row = $sql->query_first_row( 'SELECT * FROM mcp_pairings WHERE pairing_id = ' . $one_code['pairing_id'] );
check( $row['code_hash'] === hash( 'sha256', str_replace( '-', '', $one_code['code'] ) ) && ! in_array( $one_code['code'], $row )
       && $row['expires_at'] - $row['created_at'] == 180 && $row['pairing_state'] == 'waiting', 'only its hash is stored' );
$codes = [];
for( $i = 0; $i < 2000; $i++ ){
    $codes[McpPairing::new_code()] = true;
}
check( count( $codes ) == 2000, 'codes differ' );
$other = $mcp->start( B, SCOPES, $t['b'] );
$first_current = $mcp->current( A, $t['a1'] );
$second = $mcp->start( A, SCOPES, $t['a2'] );
check( state( $one_code ) == 'refused' && state( $second ) == 'waiting' && state( $other ) == 'waiting', 'a new code cancels the previous one of that user only' );

check( $first_current == $one_code['pairing_id'] && $mcp->current( A, $t['a1'] ) === NULL && $mcp->current( A, $t['a2'] ) == $second['pairing_id']
       && $mcp->current( B, $t['a2'] ) === NULL, 'the one in progress, for the login that started it' );

// --- allow

fwrite( STDOUT, "Allow\n" );
$mine = $mcp->start( A, SCOPES, $t['a1'] );
check( ! $mcp->allow( $mine['pairing_id'], A, $t['a1'] ) && $mcp->last_error == 'too_late' && state( $mine ) == 'waiting', 'without a typed code' );
type_code( $mine );
$s = $mcp->state( $mine['pairing_id'], A, $t['a1'] );
check( $s['state'] == 'typed' && $s['client'] == 'Claude Code' && $s['browser'] == 'Chrome on a Mac' && $s['returns_to'] == 'localhost' && $s['expires_in'] > 100, 'the login that started it sees what is connecting', $s );
check( $mcp->state( $mine['pairing_id'], A, $t['a2'] ) === NULL && $mcp->state( $mine['pairing_id'], B, $t['b'] ) === NULL
       && $mcp->state( $mine['pairing_id'], A ) === NULL, 'no other login sees it, nor the command line' );
check( ! $mcp->allow( $mine['pairing_id'], A, $t['a2'] ) && ! $mcp->allow( $mine['pairing_id'], B, $t['b'] ) && ! $mcp->allow( $mine['pairing_id'], B, $t['a1'] )
       && ! $mcp->allow( $mine['pairing_id'], A ) && state( $mine ) == 'typed', 'no other login can allow it' );
check( ! $mcp->refuse( $mine['pairing_id'], B, $t['b'] ) && ! $mcp->refuse( $mine['pairing_id'], A, $t['a2'] ) && state( $mine ) == 'typed', 'nor refuse it' );
$x( "UPDATE tokens SET server_token_hash = NULL WHERE token_id = {$t['a1']}" );
check( ! $mcp->allow( $mine['pairing_id'], A, $t['a1'] ) && $mcp->last_error == 'login_needed' && state( $mine ) == 'typed', 'a login signed out meanwhile' );
$x( "UPDATE tokens SET server_token_hash = '" . hash( 'sha256', 'mcp-test-a1' ) . "' WHERE token_id = {$t['a1']}" );
check( ! ( new McpPairing( $sql, [] ) )->allow( $mine['pairing_id'], A, $t['a1'] ) && state( $mine ) == 'typed', 'a user taken off the list meanwhile' );
$x( 'UPDATE mcp_pairings SET expires_at = UNIX_TIMESTAMP() WHERE pairing_id = ' . $mine['pairing_id'] );
check( ! $mcp->allow( $mine['pairing_id'], A, $t['a1'] ) && $mcp->last_error == 'too_late'
       && $mcp->state( $mine['pairing_id'], A, $t['a1'] )['state'] == 'expired', 'too late' );
$mine = $mcp->start( A, SCOPES, $t['a1'] );
type_code( $mine );
check( $mcp->allow( $mine['pairing_id'], A, $t['a1'] ) && state( $mine ) == 'allowed', 'the login that started it, in time' );
check( ! $mcp->allow( $mine['pairing_id'], A, $t['a1'] ), 'only once' );
check( $mcp->refuse( $mine['pairing_id'], A, $t['a1'] ) && state( $mine ) == 'refused' && ! $mcp->allow( $mine['pairing_id'], A, $t['a1'] ), 'refuse wins until it is used' );

// --- the list, and ending one

fwrite( STDOUT, "Connections\n" );
$a = connection( A );
$b = connection( B );
$list = $mcp->connections( A );
check( count( $list ) == 1 && $list[0]['connection_id'] == $a && ! array_diff( array_keys( $list[0] ),
       [ 'connection_id', 'cs_user_id', 'client_name', 'browser', 'scopes', 'created_at', 'last_used_at', 'expires_at', 'paused' ] ), 'a user lists their own', $list );
check( ! $mcp->revoke( $b, A, 'user' ) && $mcp->last_error == 'not_found' && why( $b ) === NULL, 'and can not end another user\'s' );
check( $mcp->revoke( $a, A, 'user' ) && why( $a ) == 'user' && count( $mcp->connections( A ) ) == 0 && ! $mcp->revoke( $a, A, 'user' ), 'but their own, once' );
$a = connection( A );
$paused = function() use ( $mcp, $a ){ return array_column( $mcp->connections( A ), 'paused', 'connection_id' )[$a]; };
$r = [ $paused() ];
$x( sprintf( 'INSERT INTO users_usage (cs_user_id, days, last_ts) VALUES (%d, 1, NOW() - INTERVAL 89 DAY)', A ) );
$r[] = $paused();
$x( sprintf( 'UPDATE users_usage SET last_ts = NOW() - INTERVAL 91 DAY WHERE cs_user_id = %d', A ) );
$r[] = $paused();
check( $r == [ 1, 0, 1 ], 'paused when the app was never used, or not for 90 days', $r );

// A logout told an hour late: what was paired since stays
$late = connection( A );
$from_old_code = connection( A );
$old_code = $mcp->start( A, SCOPES, $t['a1'] );
$x( "UPDATE mcp_connections SET created_at = created_at - 7200 WHERE connection_id = $late" );
$x( "UPDATE mcp_pairings SET created_at = created_at - 3700, pairing_state = 'used' WHERE pairing_id = {$old_code['pairing_id']}" );
$x( "UPDATE mcp_connections SET created_at = created_at - 3500, pairing_id = {$old_code['pairing_id']} WHERE connection_id = $from_old_code" );
$new_code = $mcp->start( A, SCOPES, $t['a1'] );
$ok = $mcp->revoke_users( [ A ], 'logout', 3600 );
check( $ok && $mcp->revoked == 2 && why( $late ) == 'logout' && why( $from_old_code ) == 'logout', 'a late logout ends what was paired before it, by the code\'s time' );
check( why( $a ) === NULL && state( $new_code ) == 'waiting' && why( $b ) === NULL, 'and leaves what was paired since' );
check( $mcp->revoke_users( [ A ], 'logout', 999999999999999999 ) && $mcp->revoked == 0 && why( $a ) === NULL, 'an absurd delay ends nothing, without an error' );
$waiting = $mcp->start( A, SCOPES, $t['a1'] );
check( $mcp->revoke_users( [ A ], 'admin' ) && $mcp->revoked == 1 && why( $a ) == 'admin' && state( $waiting ) == 'refused' && why( $b ) === NULL, 'ending a user ends codes in progress too, and only theirs' );
check( $mcp->revoke_users( [], 'admin' ) && $mcp->revoke_users( [ 0, -1, 'x' ], 'admin' ) && $mcp->revoked == 0 && why( $b ) === NULL, 'no user: nobody\'s' );
check( $mcp->revoke_all( 'admin' ) && why( $b ) == 'admin', 'everything' );

// --- every sign-out ends access

fwrite( STDOUT, "Signing out\n" );
$live = function( $userId ) use ( $one ){ return intval( $one( "SELECT COUNT(*) FROM tokens WHERE userId = '$userId' AND userAccessTokenSecret IS NOT NULL" ) ); };
// What is read-only in this process, so that a failure can be tested on real tables
$broken = function( $body ) use ( $x ){
    $x( 'RENAME TABLE mcp_connections TO mcp_connections_gone' );
    $x( 'CREATE VIEW mcp_connections AS SELECT connection_id FROM mcp_connections_gone' );   // exists, but the UPDATE fails
    $result = $body();
    $x( 'DROP VIEW mcp_connections' );
    $x( 'RENAME TABLE mcp_connections_gone TO mcp_connections' );
    return $result;
};
$pairs = function() use ( $mcp, &$t ){
    sign_in();
    return [ connection( A ), connection( A ), connection( B ), $mcp->start( A, SCOPES, $t['a1'] ) ];
};
$ended = function( $c, $why ){ return why( $c[0] ) == $why && why( $c[1] ) == $why && why( $c[2] ) === NULL && state( $c[3] ) == 'refused'; };

$c = $pairs();
check( $p->oauth2->remove_user( 'mcp-test-a' ) && $ended( $c, 'deregistered' ) && $live( 'mcp-test-a' ) == 0 && $live( 'mcp-test-b' ) == 1, 'remove_user (deregistration, refused refresh)' );
$c = $pairs();
$r = $broken( function() use ( $p, $live, $one ){
    return [ $p->oauth2->remove_user( 'mcp-test-a' ), $live( 'mcp-test-a' ), intval( $one( "SELECT COUNT(*) FROM garmin_oauth2 WHERE userId = 'mcp-test-a'" ) ) ];
} );
check( $r === [ false, 3, 1 ] && why( $c[0] ) === NULL && state( $c[3] ) == 'waiting', 'its failure is reported and changes nothing', $r );
check( $p->oauth2->remove_user( "x' OR '1'='1" ) && $live( 'mcp-test-b' ) == 1 && why( $c[2] ) === NULL, 'SQL in the user id' );

$c = $pairs();
$answer = $p->disconnect_user( $t['a_old'] );
check( empty( $answer['error'] ) && $ended( $c, 'logout' ), 'disconnect_user (logout)', $answer );
$c = $pairs();
$answer = $broken( function() use ( $p, &$t, $live ){ return $p->disconnect_user( $t['a1'] ) + [ 'live' => $live( 'mcp-test-a' ) ]; } );
check( ! empty( $answer['error'] ) && $answer['status'] == 0 && $answer['live'] == 3 && why( $c[0] ) === NULL, 'its failure is reported and changes nothing', $answer );

$x( 'RENAME TABLE mcp_pairings TO mcp_pairings_gone' );
$r = $mcp->revoke_users( [ A ], 'x' );
$x( 'RENAME TABLE mcp_pairings_gone TO mcp_pairings' );
check( $r === true, 'before the tables exist there is nothing to end' );

// --- cleanup

fwrite( STDOUT, "Daily cleanup\n" );
sign_in();
$day = 86400;
$token = function( $connection, $kind, $expires, $used = 'NULL' ) use ( $x ){
    static $n = 0;
    $n++;
    $x( sprintf( "INSERT INTO mcp_tokens (token_hash, kind, connection_id, scopes, resource, created_at, expires_at, used_at) VALUES ('%s', '%s', %d, 'activities:read', 'r', 1, UNIX_TIMESTAMP() + %d, %s)",
                 hash( 'sha256', "mcp test token $n" ), $kind, $connection, $expires, $used ) );
    return hash( 'sha256', "mcp test token $n" );
};
$exists = function( $hash ) use ( $one ){ return $one( "SELECT COUNT(*) FROM mcp_tokens WHERE token_hash = '$hash'" ) == 1; };
$alive = connection( A );
$recent = connection( A );
$old = connection( B );
$expired = connection( B );
$x( "UPDATE mcp_connections SET revoked_at = UNIX_TIMESTAMP() - 89 * $day WHERE connection_id = $recent" );
$x( "UPDATE mcp_connections SET revoked_at = UNIX_TIMESTAMP() - 91 * $day WHERE connection_id = $old" );
$x( "UPDATE mcp_connections SET expires_at = UNIX_TIMESTAMP() - 91 * $day WHERE connection_id = $expired" );
$keep = [ $token( $alive, 'access', 60 ), $token( $alive, 'access', -$day + 60 ), $token( $alive, 'refresh', -20 * $day, '1' ), $token( $alive, 'code', -20 * $day, '1' ), $token( $recent, 'refresh', -20 * $day, '1' ) ];
$drop = [ $token( $alive, 'access', -$day - 60 ), $token( $old, 'refresh', -20 * $day, '1' ), $token( $expired, 'code', -20 * $day, '1' ) ];
$fresh = $mcp->start( A, SCOPES, $t['a1'] );
$stale = $mcp->start( B, SCOPES, $t['b'] );
$x( "UPDATE mcp_pairings SET expires_at = UNIX_TIMESTAMP() - $day - 60 WHERE pairing_id = {$stale['pairing_id']}" );
$dry = $mcp->cleanup( false );
check( $dry && $dry['mcp_connections'] >= 2 && $exists( $drop[0] ) && state( $stale ) == 'waiting', 'dry run deletes nothing', $dry );
$counts = $mcp->cleanup( true );
check( $counts && $counts['mcp_pairings'] >= 1 && state( $stale ) === NULL && state( $fresh ) == 'waiting', 'codes a day after they expire', $counts );
check( count( array_filter( $keep, $exists ) ) == 5, 'used codes and refresh tokens stay with their connection' );
check( count( array_filter( $drop, $exists ) ) == 0, 'old access tokens go, and all tokens of old connections' );
check( $one( "SELECT COUNT(*) FROM mcp_connections WHERE connection_id IN ($alive, $recent)" ) == 2
       && $one( "SELECT COUNT(*) FROM mcp_connections WHERE connection_id IN ($old, $expired)" ) == 0, 'ended connections go after 90 days' );
check( $broken( function() use ( $mcp ){ return $mcp->cleanup( true ); } ) === false, 'a failure is reported' );

// --- nothing secret written

fwrite( STDOUT, "Logs\n" );
$written = file_get_contents( $log );
$secrets = array_merge( [ $one_code['code'], str_replace( '-', '', $one_code['code'] ), $second['code'], $mine['code'], str_replace( '-', '', $mine['code'] ), $fresh['code'] ],
                        [ hash( 'sha256', str_replace( '-', '', $mine['code'] ) ), $keep[0] ] );
check( strpos( $written, 'mcp: pairing' ) !== false && count( array_filter( $secrets, function( $s ) use ( $written ){ return strpos( $written, $s ) !== false; } ) ) == 0,
       'no code or hash in the server log' );

cleanup();
unlink( $log );
if( ! $verbose ){
    ob_end_clean();
}
printf( "\n%d checks, %d failed\n", $count, $failures );
exit( $failures ? 1 : 0 );
