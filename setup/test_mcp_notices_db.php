<?php
/**
 *  Integration tests for what follows a pairing: the pushes (api/lib/McpNotices.php) against a mock
 *  APNs, and preparing the FIT history (api/lib/McpHistory.php).
 *
 *      php setup/test_mcp_notices_db.php [-v]   # exit code 0 when all pass, -v shows the server log
 *
 *  Needs config.php on the include path (test.py full runs it). Tasks are recorded instead of
 *  queued, so the stack's worker doesn't run them. Only touches its own rows (cs_user_id
 *  990321-990322, file_id 990321000+, invented). Local database only.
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
        printf( "  FAIL %s %s\n%s", $name, is_string( $detail ) ? $detail : json_encode( $detail ), $logs );
    }
    if( ! $verbose ){
        ob_start();
    }
}

const A = 990321;
const B = 990322;
const FILE0 = 990321000;

/** Records the tasks, or refuses them */
class TestProcess extends GarminProcess {
    public $tasks = [];
    public $queue_down = false;
    function exec( $command, $logfile, $not_before_ts = NULL, $queue = NULL ){
        if( $this->queue_down ){
            return false;
        }
        $this->tasks[] = [ $command, $not_before_ts === NULL ? NULL : $not_before_ts - time() ];
        return true;
    }
    /** Slow enough for a task to run out of time after one file */
    public $slow = false;
    public $parsed = 0;
    function reprocess_fit_file( $file_id, $with_fitsession, $sleep_ms = 0, $efforts = 'kept' ){
        $this->parsed += 1;
        usleep( $this->slow ? 300000 : 0 );
        return parent::reprocess_fit_file( $file_id, $with_fitsession, $sleep_ms, $efforts );
    }
    function taken(){
        $tasks = $this->tasks;
        $this->tasks = [];
        return $tasks;
    }
}

// --- mock APNs

$work = sys_get_temp_dir() . '/cs_test_mcp_notices_' . getmypid();
mkdir( $work );
$sock = stream_socket_server( 'tcp://127.0.0.1:0' );
$port = intval( substr( strrchr( stream_socket_get_name( $sock, false ), ':' ), 1 ) );
fclose( $sock );
$server = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/mock/apns.php' ],
                     [ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'file', "$work/server.log", 'a' ], 2 => [ 'file', "$work/server.log", 'a' ] ],
                     $pipes, NULL, [ 'MOCK_APNS_LOG' => "$work/apns.log" ] );
for( $i = 0; $i < 50 && ! ( $s = @fsockopen( '127.0.0.1', $port ) ); $i++ ){
    usleep( 100000 );
}
/** What APNs got since the last call, by device */
function pushes(){
    global $work;
    $rv = [];
    foreach( file_exists( "$work/apns.log" ) ? file( "$work/apns.log", FILE_IGNORE_NEW_LINES ) : [] as $line ){
        $r = json_decode( $line, true );
        $rv[basename( $r['path'] )][] = $r;
    }
    @unlink( "$work/apns.log" );
    ksort( $rv );
    return $rv;
}

openssl_pkey_export( openssl_pkey_new( [ 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ] ), $pem );
file_put_contents( "$work/key.p8", $pem );
if( ! $verbose ){
    ob_start();
}
$p = new TestProcess();
$p->api_config = array_merge( $p->api_config, [
    'apn_keyfile' => "$work/key.p8", 'apn_keyid' => 'TEST' . getmypid(), 'apn_teamid' => 'TEAMTEST01', 'apn_bundleid' => 'net.ro-z.connectstats',
    'apn_url' => "http://127.0.0.1:$port/production", 'apn_url_sandbox' => "http://127.0.0.1:$port/sandbox",
    'apn_allow_in_sandbox' => true, 'tmp' => $work, 'mcp_allowed_users' => [ A, B ],
] );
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
function cleanup(){
    global $x;
    $ids = A . ',' . B;
    foreach( [ 'mcp_connections', 'mcp_pairings', 'mcp_history', 'notifications', 'notifications_devices', 'activities', 'fitfiles', 'fitsession', 'activity_metrics', 'activity_efforts', 'activity_tracks', 'users' ] as $table ){
        $x( "DELETE FROM `$table` WHERE cs_user_id IN ($ids)" );
    }
    $x( 'DELETE FROM fitsession WHERE file_id BETWEEN ' . FILE0 . ' AND ' . ( FILE0 + 99 ) );
    $x( 'DELETE FROM activity_metrics WHERE file_id BETWEEN ' . FILE0 . ' AND ' . ( FILE0 + 99 ) );
    $x( 'DELETE FROM activity_efforts WHERE file_id BETWEEN ' . FILE0 . ' AND ' . ( FILE0 + 99 ) );
    $x( 'DELETE FROM activity_tracks WHERE file_id BETWEEN ' . FILE0 . ' AND ' . ( FILE0 + 99 ) );
    $x( 'DELETE FROM assets WHERE asset_id BETWEEN ' . FILE0 . ' AND ' . ( FILE0 + 99 ) );
    $x( 'DELETE FROM mcp_logins WHERE login_id >= 980000000 AND login_id < 990000000' );
}
cleanup();
$x( sprintf( "INSERT INTO users (cs_user_id, userId) VALUES (%d, 'mcp-notice-a'), (%d, 'mcp-notice-b')", A, B ) );
$device = function( $token, $user, $enabled, $type, $environment = 'NULL' ) use ( $x ){
    $x( "INSERT INTO notifications_devices (device_token, cs_user_id, enabled, push_type, environment) VALUES ('$token', $user, $enabled, $type, $environment)" );
};
$device( 'phone', A, 1, 1 );
$device( 'debugphone', A, 1, 1, "'sandbox'" );
$device( 'quiet', A, 0, 0 );        // activity notifications turned off in the app
$device( 'gone', A, 0, 1 );         // APNs refused its token for good
$device( 'stranger', B, 1, 1 );

/** As the MCP service: typed in a browser, then the connection */
function type_code( $pairing ){
    global $x;
    $login = 980000000 + $pairing['pairing_id'];
    $x( sprintf( "INSERT INTO mcp_logins (login_id, browser_hash, step, client_id, client_name, browser, redirect_uri, oauth_state, code_challenge, scopes, created_at, expires_at) "
                 . "VALUES (%d, '%s', 'typed', 'https://client.example', 'Claude', 'Chrome on a Mac', 'https://client.example/back', 's', 'c', 'activities:read', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 600)",
                 $login, hash( 'sha256', "notice $login" ) ) );
    $x( sprintf( "UPDATE mcp_pairings SET pairing_state = 'typed', login_id = %d, typed_at = UNIX_TIMESTAMP(), expires_at = UNIX_TIMESTAMP() + 120 WHERE pairing_id = %d", $login, $pairing['pairing_id'] ) );
}
function connection( $pairing ){
    global $x, $one;
    $x( "UPDATE mcp_pairings SET pairing_state = 'used' WHERE pairing_id = {$pairing['pairing_id']}" );
    $x( sprintf( "INSERT INTO mcp_connections (cs_user_id, pairing_id, client_id, client_name, browser, scopes, created_at, expires_at) "
                 . "VALUES (%d, %d, 'https://client.example', 'Claude', 'Chrome on a Mac', 'activities:read', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 86400)", A, $pairing['pairing_id'] ) );
    return intval( $one( 'SELECT LAST_INSERT_ID()' ) );
}
$look = function( $id, $asked = 0, $tries = 0 ){ return [ "php ../notifications/mcp.php $id $asked $tries", 5 ]; };
$scopes = [ 'activities:read' ];
$notices = $p->mcp_notices();

// --- "wants to connect"

fwrite( STDOUT, "A code is typed\n" );
$a = $p->mcp_start( A, $scopes );
$id = $a['pairing_id'];
check( $p->taken() == [ $look( $id ) ], 'a code comes with the task that watches it' );
check( $notices->run( $id, false, 0 ) && $p->taken() == [ $look( $id ) ] && pushes() == [], 'not typed: look again, say nothing' );
type_code( $a );
check( $notices->run( $id, false, 0 ) && $p->taken() == [ $look( $id, 1 ) ], 'typed: look again, knowing it was said' );
$got = pushes();
check( array_keys( $got ) == [ 'debugphone', 'phone', 'quiet' ], 'to the user\'s devices, also with activity notifications off, not to a dead token', array_keys( $got ) );
$r = $got['phone'][0];
check( $r['body']['mcp'] == 'asks' && $r['body']['aps']['alert']['title'] == 'Claude wants to connect' && strpos( $r['body']['aps']['alert']['body'], 'Chrome on a Mac' )
       && ! isset( $r['body']['activity_id'] ) && ! isset( $r['body']['aps']['content-available'] ), 'what it says', $r['body'] );
check( $r['headers']['apns-expiration'] <= time() + 121 && $r['headers']['apns-push-type'] == 'alert' && $r['headers']['apns-collapse-id'] == "mcp-pairing-$id"
       && strpos( $got['debugphone'][0]['path'], '/sandbox/' ) === 0, 'expires with the code, to the right APNs' );
check( $notices->run( $id, true, 0 ) && $p->taken() == [ $look( $id, 1 ) ] && pushes() == [], 'only once' );

// --- the connection

fwrite( STDOUT, "A new connection\n" );
connection( $a );
check( $notices->run( $id, true, 0 ) && $p->taken() == [ [ 'php ../connectstats/mcp_history.php ' . A, NULL ] ], 'the end of the watch: the history is queued' );
$got2 = pushes();
check( array_keys( $got2 ) == [ 'debugphone', 'phone', 'quiet' ] && $got2['quiet'][0]['body']['mcp'] == 'connected'
       && $got2['quiet'][0]['body']['aps']['alert']['title'] == 'Claude is connected' && $got2['quiet'][0]['headers']['apns-expiration'] > time() + 6 * 86400,
       'every device is told, and a phone that is off for days', $got2 );
$code = str_replace( '-', '', $a['code'] );
check( strpos( json_encode( [ $got, $got2 ] ), $a['code'] ) === false && strpos( json_encode( [ $got, $got2 ] ), $code ) === false, 'no code in any push' );
$b = $p->mcp_start( A, $scopes );
$p->taken();
type_code( $b );
connection( $b );
check( $notices->run( $b['pairing_id'], false, 0 ) && $p->taken() == [] && count( pushes() ) == 3, 'a second connection is told too, its history is not queued again' );

$x( "UPDATE notifications_devices SET device_token = 'fail1' WHERE device_token = 'phone'" );
check( $notices->run( $b['pairing_id'], true, 0 ) && $p->taken() == [ [ "php ../notifications/mcp.php {$b['pairing_id']} 1 1", 60 ] ], 'APNs fails: again in a minute' );
check( ! $notices->run( $b['pairing_id'], true, 4 ) && $p->taken() == [], 'five times, then the task fails' );
$x( "UPDATE notifications_devices SET device_token = 'dead1' WHERE device_token = 'quiet'" );
$x( "UPDATE notifications_devices SET device_token = 'phone' WHERE device_token = 'fail1'" );
pushes();
check( $notices->run( $b['pairing_id'], true, 0 ) && $p->taken() == [] && isset( pushes()['dead1'] ), 'a dead token is not a failure to try again' );
$notices->run( $b['pairing_id'], true, 0 );
check( ! isset( pushes()['dead1'] ), 'and gets nothing more, also with notifications off' );

// --- the end without a connection

fwrite( STDOUT, "No connection\n" );
$c = $p->mcp_start( A, $scopes );
$id = $c['pairing_id'];
$p->taken();
$x( "UPDATE mcp_pairings SET pairing_state = 'allowed', expires_at = UNIX_TIMESTAMP() - 10 WHERE pairing_id = $id" );
check( $notices->run( $id, true, 0 ) && $p->taken() == [ $look( $id, 1 ) ], 'just over: the connection may still be being written' );
$x( "UPDATE mcp_pairings SET expires_at = UNIX_TIMESTAMP() - 31 WHERE pairing_id = $id" );
check( $notices->run( $id, true, 0 ) && $p->taken() == [], 'over: no more task' );
$x( "UPDATE mcp_pairings SET pairing_state = 'refused', expires_at = UNIX_TIMESTAMP() + 60 WHERE pairing_id = $id" );
check( $notices->run( $id, false, 0 ) && $p->taken() == [] && $notices->run( 999999999, false, 0 ) && pushes() == [], 'refused, or unknown: nothing' );
$p->queue_down = true;
$r = $p->mcp_start( A, $scopes );
$p->queue_down = false;
check( $r === false && $p->mcp()->last_error == 'database' && $p->mcp()->current( A, NULL ) === NULL
       && $one( 'SELECT pairing_state FROM mcp_pairings ORDER BY pairing_id DESC LIMIT 1' ) == 'refused', 'the queue does not take the task: no code' );
$x( 'RENAME TABLE mcp_pairings TO mcp_pairings_gone' );
$r = $notices->run( $id, false, 0 );
$x( 'RENAME TABLE mcp_pairings_gone TO mcp_pairings' );
check( ! $r && $p->taken() == [ [ "php ../notifications/mcp.php $id 0 1", 60 ] ], 'the database fails: again in a minute' );

// --- the history

fwrite( STDOUT, "FIT history\n" );
$history = $p->mcp_history();
$next = [ 'php ../connectstats/mcp_history.php ' . A, NULL ];
$row = function() use ( $sql ){ return $sql->query_first_row( 'SELECT * FROM mcp_history WHERE cs_user_id = ' . A ); };
$fit = file_get_contents( __DIR__ . '/../docker/dev/mock/garmin/samples/gearstest.fit' );
$sport = function( $n ) use ( $one ){ return json_decode( $one( 'SELECT json FROM fitsession WHERE file_id = ' . ( FILE0 + $n ) ) ?? 'null', true )['sport'] ?? NULL; };
foreach( [ 1 => $fit, 2 => 'not a FIT file', 3 => $fit, 4 => $fit ] as $n => $data ){
    $f = FILE0 + $n;
    $stmt = $sql->connection->prepare( 'INSERT INTO assets (asset_id, file_id, tablename, data) VALUES (?, ?, "fitfiles", ?)' );
    $stmt->bind_param( 'iis', $f, $f, $data );
    $stmt->execute();
    $x( sprintf( "INSERT INTO fitfiles (file_id, cs_user_id, fileType, asset_id) VALUES (%d, %d, 'FIT', %d)", $f, A, $f ) );
    $x( sprintf( "INSERT INTO activities (cs_user_id, file_id, startTimeInSeconds, summaryId) VALUES (%d, %d, 1646136217, 'mcp-notice-%d')", A, $f, $n ) );
    $x( sprintf( "INSERT INTO fitsession (file_id, cs_user_id, json) VALUES (%d, %d, '{\"sport\":2}')", $f, A ) );
}
check( $row()['history_state'] == 'running' && $row()['next_file_id'] === NULL, 'started by the first connection' );
check( $history->run( A, 0 ) && $p->taken() == [ $next ] && $row()['history_state'] == 'running' && $sport( 4 ) == 2, 'no time left: the next task goes on' );
$p->slow = true;
check( $history->run( A, 0.2 ) && $p->taken() == [ $next ] && $row()['next_file_id'] == FILE0 + 4 && $sport( 4 ) == 'cycling' && $sport( 3 ) == 2, 'newest first, a few at a time', $row() );
$p->slow = false;
$x( 'RENAME TABLE activity_metrics TO activity_metrics_gone' );
$r = [ $history->run( A ), $row()['attempts'], $row()['next_file_id'], $p->taken() ];
$x( 'RENAME TABLE activity_metrics_gone TO activity_metrics' );
check( $r == [ false, 1, FILE0 + 4, [ [ $next[0], 120 ] ] ], 'a failed write: the same file again, later', $r );
check( $history->run( A ) && $p->taken() == [] && $row()['history_state'] == 'done' && $row()['finished_at'] > 0 && $sport( 1 ) == 'cycling' && $sport( 3 ) == 'cycling' && $sport( 2 ) == 2
       && $one( 'SELECT COUNT(*) FROM activity_metrics WHERE cs_user_id = ' . A ) == 3, 'then all of it, an unreadable file included', $row() );
check( $history->start( A ) && $history->run( A ) && $p->taken() == [], 'done is done' );
check( $row()['efforts_version'] == ActivityEfforts::VERSION && $p->efforts_history()->has_whole_history( A ) === true, 'and says with which calculation' );
$x( "UPDATE mcp_history SET history_state = 'running', efforts_version = efforts_version - 1 WHERE cs_user_id = " . A );
check( $history->run( A ) && $row()['history_state'] == 'done' && $row()['efforts_version'] === NULL && $p->efforts_history()->has_whole_history( A ) === false, 'not when it began with another one', $row() );

// Best efforts (api/lib/ActivityEfforts.php)
$efforts = function( $n ) use ( $sql ){ return array_column( $sql->query_as_array( 'SELECT metric, points FROM activity_efforts WHERE file_id = ' . ( FILE0 + $n ) . ' ORDER BY metric' ), 'points', 'metric' ); };
$all = count( ActivityEfforts::METRICS ); // rows per session
$full = $efforts( 4 );
check( array_keys( $full ) == [ 'climb_rate', 'developer_power', 'hr', 'pace', 'power' ] && $full['power'] === '[]' && json_decode( $full['hr'] )[0][0] == 60 && $efforts( 1 ) == $full && $efforts( 2 ) == [],
       'with the best efforts of each file', $full );
// Tracks (api/lib/ActivityTracks.php): the same rules. Without its file, a row says when its session began
$track = function( $n ) use ( $sql ){ return $sql->query_as_array( 'SELECT session_index, start_time, min_lat, max_lat, min_lon, max_lon, HEX(points) AS points FROM activity_tracks WHERE file_id = ' . ( FILE0 + $n ) . ' ORDER BY session_index' ); };
$line = $track( 4 );
check( count( $line ) == 1 && $line[0]['start_time'] == 1646136217 && $line[0]['min_lat'] <= 57.44959 && $line[0]['max_lat'] >= 57.44959 && strlen( $line[0]['points'] ) > 1000 && $track( 1 ) == $line && $track( 2 ) == [],
       'and its track', $line );
// Users from before the best efforts: done, and nothing starts it again but a person
$x( 'DELETE FROM activity_efforts WHERE cs_user_id = ' . A );
$x( 'DELETE FROM activity_tracks WHERE cs_user_id = ' . A );
$again = function( ...$args ){ exec( PHP_BINARY . ' ../connectstats/mcp_history_again.php ' . implode( ' ', $args ), $out, $rc ); return [ $rc, implode( "\n", $out ) ]; };
$cwd = getcwd();
chdir( __DIR__ . '/../api/connectstats' );
$r = $again( '--user=' . A );
check( $r[0] == 0 && strpos( $r[1], 'would start again' ) && $row()['history_state'] == 'done' && $again()[0] == 2 && $again( '--all', '--user=1' )[0] == 2 && $again( '--user=' . B )[0] == 1,
       'again: a dry run by default, and only who has a history', $r );
chdir( $cwd );
check( $history->again( B ) === NULL && $history->again( A ) === true && $p->taken() == [ $next ] && $row()['history_state'] == 'running' && $row()['next_file_id'] === NULL
       && $row()['finished_at'] === NULL && $history->again( A ) === NULL, 'again: from the newest file, and not twice at once', $row() );
$parsed = $p->parsed;
check( $history->run( A ) && $row()['history_state'] == 'done' && $efforts( 1 ) == $full && $efforts( 3 ) == $full && $track( 1 ) == $line && $track( 3 ) == $line && $p->parsed > $parsed, 'it fills what was missing' );
$history->again( A );
$p->taken();
$parsed = $p->parsed;
check( $history->run( A ) && $p->parsed == $parsed + 1, 'a second time finds nothing to do, but for the file that is unreadable', $p->parsed - $parsed );
$x( 'UPDATE activity_efforts SET efforts_version = 0 WHERE file_id = ' . ( FILE0 + 3 ) );
check( ! $p->fit_file_is_current( FILE0 + 3, true, true ) && $p->fit_file_is_current( FILE0 + 3, true ), 'an older version is not current, but for who has no history' );

$doc = $p->fit_import_document( $fit );
$summary = $p->fit_activity_summary( $fit );
$p->save_activity_efforts( FILE0 + 3, $doc );
check( $p->fit_file_is_current( FILE0 + 3, true, true ), 'and is again once saved' );
// A user who had best efforts before there were tracks
$x( 'DELETE FROM activity_tracks WHERE file_id = ' . ( FILE0 + 3 ) );
check( ! $p->fit_file_is_current( FILE0 + 3, true, true ) && $p->fit_file_is_current( FILE0 + 3, true ), 'nor is one without a track' );
check( $p->save_activity_tracks( FILE0 + 3, $summary ) === 1 && $track( 3 )[0]['points'] === NULL && $track( 3 )[0]['min_lat'] === NULL && $p->fit_file_is_current( FILE0 + 3, true, true ),
       'without records: NULL, not empty, and not tried again', $track( 3 ) );
check( $p->save_activity_tracks( FILE0 + 3, $doc ) === 1 && $track( 3 ) == $line, 'until a good copy comes' );
$x( 'UPDATE activity_tracks SET tracks_version = 0 WHERE file_id = ' . ( FILE0 + 3 ) );
check( $p->save_activity_tracks( FILE0 + 3, $summary ) === 0 && $p->save_activity_tracks( FILE0 + 3, $doc, NULL, true ) === 0 && $track( 3 ) == $line && ! $p->fit_file_is_current( FILE0 + 3, true, true ),
       'without records, or damaged: the track of a good copy stays, also of an older version, still to be calculated again' );
$inside = $doc;
unset( $inside['records']['columns']['position_lat'], $inside['records']['columns']['position_long'] );
check( $p->save_activity_tracks( FILE0 + 3, $inside ) === 1 && $track( 3 )[0]['points'] === '' && $p->fit_file_is_current( FILE0 + 3, true, true ), 'without a position: empty, and known', $track( 3 ) );
$twice = $doc;
$twice['messages']['session'][] = [ 'start_time' => 1 ] + $doc['messages']['session'][0];
check( $p->save_activity_tracks( FILE0 + 3, $twice ) === 2 && $p->save_activity_tracks( FILE0 + 3, $doc ) === 1 && $track( 3 ) == $line, 'a session that the file has no more goes, with its track' );
check( $p->save_activity_tracks( FILE0 + 3, [ 'messages' => [ 'session' => [ 'broken' ] ], 'records' => [] ] ) === 0 && $track( 3 ) == $line, 'a broken document changes no track' );
$x( 'RENAME TABLE activity_tracks TO activity_tracks_gone' );
$r = [ $p->save_activity_tracks( FILE0 + 3, $doc ), $p->reprocess_fit_file( FILE0 + 3, true )['status'], $sport( 3 ) ];
$x( 'RENAME TABLE activity_tracks_gone TO activity_tracks' );
check( $r === [ false, 'errors', 'cycling' ], 'a track that can not be saved is an error to try again', $r );
check( $p->save_activity_efforts( FILE0 + 4, $summary ) === 0 && $p->save_activity_efforts( FILE0 + 4, $doc, NULL, true ) === 0 && $efforts( 4 ) == $full, 'without records, or damaged: the curves of a good copy stay' );
$x( 'UPDATE activity_efforts SET efforts_version = 0 WHERE file_id = ' . ( FILE0 + 4 ) );
check( $p->save_activity_efforts( FILE0 + 4, $doc, NULL, true ) === 0 && $efforts( 4 ) == $full && ! $p->fit_file_is_current( FILE0 + 4, true, true ), 'also those of an older version, still to be calculated again', $efforts( 4 ) );
check( $p->save_activity_efforts( FILE0 + 4, $doc ) === $all && $efforts( 4 ) == $full && $p->fit_file_is_current( FILE0 + 4, true, true ), 'and a good copy brings them up to date' );
$x( 'DELETE FROM activity_efforts WHERE file_id = ' . ( FILE0 + 3 ) );
$nothing = array_fill_keys( array_keys( $full ), NULL );
check( $p->save_activity_efforts( FILE0 + 3, $summary ) === $all && $efforts( 3 ) === $nothing && $p->fit_file_is_current( FILE0 + 3, true, true ), 'else: NULL, not empty, and not tried again', $efforts( 3 ) );
check( $p->save_activity_efforts( FILE0 + 3, $doc ) === $all && $efforts( 3 ) == $full, 'until a good copy comes' );
$two = $doc;
$two['messages']['session'][] = [ 'start_time' => 1 ] + $doc['messages']['session'][0];
$two['efforts']['sessions'][] = $doc['efforts']['sessions'][0];
check( $p->save_activity_efforts( FILE0 + 3, $two ) === 2 * $all && $p->save_activity_efforts( FILE0 + 3, $doc ) === $all && $efforts( 3 ) == $full
       && $one( 'SELECT COUNT(*) FROM activity_efforts WHERE file_id = ' . ( FILE0 + 3 ) ) == $all, 'a session that the file has no more goes' );
check( $p->save_activity_efforts( FILE0 + 3, [ 'messages' => [ 'session' => [ 'broken' ] ], 'records' => [] ] ) === 0 && $efforts( 3 ) == $full, 'a broken document never throws, and changes nothing' );
$x( 'RENAME TABLE activity_efforts TO activity_efforts_gone' );
$r = [ $p->save_activity_efforts( FILE0 + 3, $doc ), $p->reprocess_fit_file( FILE0 + 3, true )['status'], $sport( 3 ) ];
$x( 'RENAME TABLE activity_efforts_gone TO activity_efforts' );
check( $r === [ false, 'errors', 'cycling' ], 'a failed write is an error to try again', $r );
$other = [ 'efforts' => [ 'version' => ActivityEfforts::VERSION - 1 ] + $doc['efforts'] ] + $doc;
$old = [ 'efforts' => NULL, 'efforts_failed' => 'fitjson exit 1: fitjson: unknown option --efforts' ] + $doc;
check( $p->save_activity_efforts( FILE0 + 3, $other ) === false && $p->save_activity_efforts( FILE0 + 3, $old ) === false && $efforts( 3 ) == $full, 'a fitjson of another version, or too old: nothing changes' );
$x( 'DELETE FROM activity_efforts WHERE file_id = ' . ( FILE0 + 3 ) );
check( $p->save_activity_efforts( FILE0 + 3, $other ) === false && $p->save_activity_efforts( FILE0 + 3, $old ) === false && $efforts( 3 ) == []
       && ! $p->fit_file_is_current( FILE0 + 3, false, [ 'activity_efforts' ] ), 'nor is anything stored, so the file is still to be done', $efforts( 3 ) );
check( $p->save_activity_efforts( FILE0 + 3, [ 'efforts' => NULL, 'efforts_failed' => 'fitjson exit 132: a trap' ] + $doc ) === $all && $efforts( 3 ) === $nothing,
       'curves that fail for this file: NULL, and not tried again', $efforts( 3 ) );
$x( 'DELETE FROM activity_efforts WHERE cs_user_id = ' . A );
$x( 'DELETE FROM activity_tracks WHERE cs_user_id = ' . A );
$x( 'UPDATE fitfiles SET cs_user_id = ' . B . ' WHERE file_id = ' . ( FILE0 + 3 ) );
check( $p->reprocess_fit_file( FILE0 + 3, false )['status'] == 'parsed' && $efforts( 3 ) == [] && $track( 3 ) == [] && $p->has_ai_client( A ) === true && $p->has_ai_client( B ) === false, 'the past of a user who never connected a client, nor asked: nothing' );
check( $p->save_activity_efforts( FILE0 + 3, $doc ) === $all && $efforts( 3 ) == $full && $p->save_activity_tracks( FILE0 + 3, $doc ) === 0 && $track( 3 ) == [], 'a new file of theirs: best efforts, never a track' );
$x( 'UPDATE activity_efforts SET efforts_version = 0 WHERE file_id = ' . ( FILE0 + 3 ) );
check( $p->reprocess_fit_file( FILE0 + 3, false )['status'] == 'parsed' && $p->fit_file_is_current( FILE0 + 3, false, [ 'activity_efforts' ] ) && $track( 3 ) == [], 'once there, they are brought up to date with the rest' );
$x( 'DELETE FROM activity_efforts WHERE file_id = ' . ( FILE0 + 3 ) );
$x( 'UPDATE fitfiles SET cs_user_id = ' . A . ' WHERE file_id = ' . ( FILE0 + 3 ) );
$x( 'UPDATE mcp_history SET history_state = \'running\', next_file_id = NULL WHERE cs_user_id = ' . A );
$x( 'RENAME TABLE activities TO activities_gone' );
$r = [ $history->run( A ), $row()['history_state'] ];
$x( 'RENAME TABLE activities_gone TO activities' );
check( $r === [ false, 'running' ], 'activities can not be read: not "done"', $r );

$x( 'UPDATE mcp_history SET attempts = 4 WHERE cs_user_id = ' . A );
$x( 'RENAME TABLE activity_metrics TO activity_metrics_gone' );
$r = [ $history->run( A ), $row()['history_state'], $p->taken() ];
$x( 'RENAME TABLE activity_metrics_gone TO activity_metrics' );
check( $r === [ false, 'failed', [] ], 'five failures: given up', $r );
check( in_array( A, $history->unfinished() ) && $history->start( A ) && $p->taken() == [ $next ] && $row()['history_state'] == 'running' && $row()['next_file_id'] == FILE0 + 4,
       'until the daily cleanup, past the file that failed', $row() );
check( ! in_array( A, $history->unfinished() ) && $history->start( A ) && $p->taken() == [], 'running: left alone' );
$x( 'UPDATE mcp_history SET updated_at = updated_at - 86400 WHERE cs_user_id = ' . A );
check( in_array( A, $history->unfinished() ), 'unless it has not moved for a day' );
$x( 'DELETE FROM mcp_history WHERE cs_user_id = ' . A );
check( in_array( A, $history->unfinished() ) && ! in_array( B, $history->unfinished() ), 'a connection without a history, but not a user without a connection' );

// --- end

if( ! $verbose ){
    ob_end_clean();
}
cleanup();
proc_terminate( $server );
proc_close( $server );
array_map( 'unlink', glob( "$work/*" ) );
@rmdir( $work );
printf( "\n%d checks, %d failed\n", $count, $failures );
exit( $failures ? 1 : 0 );
