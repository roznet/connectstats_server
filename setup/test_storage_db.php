<?php
/**
 *  A downloaded FIT file whose write to S3 fails is stored in the database, and read from there
 *  (GarminProcess::file_callback_one, data_from_asset_row). Files of inactive users are downloaded too,
 *  a skipped file has its reason in error_fitfiles, and fitfiles_report.php shows it.
 *
 *      php setup/test_storage_db.php   # exit code 0 when all pass
 *
 *  Needs config.php on the include path, like every api script (test.py full runs it).
 *  It only touches its own rows (cs_user_id 990401), deletes them before and after, and talks
 *  neither to Garmin nor to S3: the download is a stub, S3 is a closed local port.
 */
chdir( __DIR__ . '/../api/garmin' );
include_once( '../shared.php' );

const USER = 990401;
$failures = 0;
function check( $cond, $name, $detail = '' ){
    global $failures;
    printf( "  %s %s %s\n", $cond ? 'ok  ' : 'FAIL', $name, $cond ? '' : json_encode( $detail ) );
    $failures += $cond ? 0 : 1;
}

/** Garmin's answer, without Garmin */
class StubAuth {
    public $data;
    public $calls = 0;
    function get_url_data_for_user( $url, $user ){
        $this->calls++;
        return $this->data;
    }
}

function cleanup( $sql ){
    foreach( [ 'error_fitfiles', 'error_assets' ] as $table ){
        if( $sql->table_exists( $table ) ){
            $sql->execute_query( sprintf( "DELETE FROM %s WHERE JSON_EXTRACT(json, '$.file_id') IN (SELECT file_id FROM fitfiles WHERE cs_user_id = %d)", $table, USER ) );
        }
    }
    $sql->execute_query( "DELETE FROM user_deletions WHERE userId = 'storage-test'" );
    $sql->execute_query( sprintf( "DELETE FROM assets WHERE tablename = 'fitfiles' AND file_id IN (SELECT file_id FROM fitfiles WHERE cs_user_id = %d)", USER ) );
    foreach( [ 'activities', 'fitfiles', 'tokens', 'users_usage', 'users' ] as $table ){
        $sql->execute_query( sprintf( 'DELETE FROM %s WHERE cs_user_id = %d', $table, USER ) );
    }
}

$p = new GarminProcess();
$p->ensure_schema();
$sql = $p->sql;
cleanup( $sql );
$sql->insert_or_update( 'users', [ 'cs_user_id' => USER, 'userId' => 'storage-test' ] );
$sql->insert_or_update( 'users_usage', [ 'cs_user_id' => USER, 'last_ts' => date( 'Y-m-d H:i:s' ) ] );
$sql->insert_or_update( 'tokens', [ 'cs_user_id' => USER, 'userId' => 'storage-test', 'userAccessToken' => 'storage-test', 'userAccessTokenSecret' => 'x' ] );

$p->auth = new StubAuth();
// Every byte value, as in a real file
$p->auth->data = "\x0e\x10\x00\x00\x00\x00\x00\x00.FIT\x00\x00" . implode( '', array_map( 'chr', range( 0, 255 ) ) );
$p->api_config['garmin_callback_origins'] = [ 'https://apis.garmin.com' ];

function callback( $p, $sql, $summary, $start = NULL ){
    $sql->insert_or_update( 'fitfiles', [ 'cs_user_id' => USER, 'userId' => 'storage-test', 'summaryId' => $summary, 'fileType' => 'FIT',
                                          'startTimeInSeconds' => $start ?? time(), 'callbackURL' => 'https://apis.garmin.com/wellness-api/rest/activityFile?id=1' ] );
    $file_id = $sql->insert_id();
    ob_start();
    @$p->file_callback_one( 'fitfiles', $file_id );
    $log = ob_get_clean();
    $row = $sql->query_first_row( sprintf( "SELECT f.asset_id, a.path, a.data FROM fitfiles f LEFT JOIN assets a ON a.asset_id = f.asset_id WHERE f.file_id = %d", $file_id ) );
    return [ $row, $log, $file_id ];
}

// S3 doesn't answer
$p->api_config = [ 'sandbox' => false, 'save_to_s3_bucket' => 'test.bucket', 's3_access_key' => 'test', 's3_secret_key' => 'test', 's3_region' => 'eu-west-2' ] + $p->api_config;
$p->s3();
S3::$endpoint = '127.0.0.1:1';
[ $row, $log, $file_id ] = callback( $p, $sql, 990401001 );
check( $p->status->success(), 'S3 down: the callback succeeds', $p->status->messages );
check( ! empty( $row['asset_id'] ) && empty( $row['path'] ), 'S3 down: the file has an asset without an S3 path', $row['path'] ?? null );
check( ( $row['data'] ?? '' ) === $p->auth->data, 'S3 down: the database has every byte' );
check( $p->data_from_asset_row( $row ) === $p->auth->data, 'S3 down: the file reads back' );
check( strpos( $log, 'S3 write failed' ) !== false, 'S3 down: logged without verbose', $log );

// Another file, with a working storage
$dir = sys_get_temp_dir() . '/cs_test_storage_db_' . getmypid();
$p->api_config['save_to_s3_bucket'] = "localhost:$dir";
[ $row, $log, $file_id ] = callback( $p, $sql, 990401002 );
check( ! empty( $row['path'] ) && $row['data'] === null, 'storage works: a path, no data in the database', $row['path'] ?? null );
check( $p->data_from_asset_row( $row ) === $p->auth->data, 'storage works: the file reads back' );
check( strpos( $log, 'S3 write failed' ) === false, 'storage works: nothing logged as failed', $log );

// A user who hasn't opened the app for a year: Garmin's link expires, so their file is downloaded now or never
$sql->execute_query( sprintf( "UPDATE users_usage SET last_ts = NOW() - INTERVAL 365 DAY WHERE cs_user_id = %d", USER ) );
[ $row, $log, $file_id ] = callback( $p, $sql, 990401003 );
check( ! $p->user_is_active( USER ) && ! empty( $row['asset_id'] ), 'inactive user: downloaded', $row );
check( ! $p->should_fit_extract( $file_id ), 'inactive user: not extracted' );

// Files that are not downloaded say why, once per file
$skips = function( $file_id ) use ( $sql ){
    return array_column( $sql->table_exists( 'error_fitfiles' ) ? $sql->query_as_array( sprintf( "SELECT message FROM error_fitfiles WHERE json = '{\"file_id\":%d}'", $file_id ) ) : [], 'message' );
};
check( $skips( $file_id ) === [], 'downloaded: no reason recorded' );
$p->api_config['ignore_activities_months_threshold'] = 12;
$calls = $p->auth->calls;
[ $row, $log, $old_file ] = callback( $p, $sql, 990401004, time() - 500 * 86400 );
check( empty( $row['asset_id'] ) && $p->auth->calls == $calls && $p->status->success(), 'old activity: skipped, not an error', $p->status->messages );
@$p->file_callback_one( 'fitfiles', $old_file );
check( $skips( $old_file ) === [ 'skipped: activity older than 12 months' ], 'old activity: one reason after two tries', $skips( $old_file ) );

$sql->execute_query( sprintf( 'UPDATE tokens SET userAccessTokenSecret = NULL WHERE cs_user_id = %d', USER ) );
[ $row, $log, $no_login ] = callback( $p, $sql, 990401005 );
check( empty( $row['asset_id'] ) && $skips( $no_login ) === [ 'skipped: no Garmin credentials for the user' ], 'no credentials: reason recorded', $skips( $no_login ) );
$sql->execute_query( sprintf( "UPDATE fitfiles SET startTimeInSeconds = %d WHERE file_id = %d", time() - 500 * 86400, $no_login ) );
@$p->file_callback_one( 'fitfiles', $no_login );
check( $skips( $no_login ) === [ 'skipped: activity older than 12 months' ], 'another reason later: the latest is kept', $skips( $no_login ) );
$sql->execute_query( sprintf( "UPDATE tokens SET userAccessTokenSecret = 'x' WHERE cs_user_id = %d", USER ) );

// Someone who asked to be deleted: nothing comes back, and nothing is written about them
$sql->insert_or_update( 'user_deletions', [ 'cs_user_id' => USER, 'userId' => 'storage-test', 'requested_at' => time(), 'next_try_at' => time() + 300 ] );
$calls = $p->auth->calls;
[ $row, $log, $deleted ] = callback( $p, $sql, 990401006 );
check( empty( $row['asset_id'] ) && $p->auth->calls == $calls && $skips( $deleted ) === [], 'user being deleted: not downloaded, not recorded', $skips( $deleted ) );
$sql->execute_query( "DELETE FROM user_deletions WHERE userId = 'storage-test'" );

// The report
$sql->execute_query( sprintf( 'UPDATE users_usage SET last_ts = NOW() WHERE cs_user_id = %d', USER ) );
$sql->execute_query( sprintf( 'INSERT INTO activities (cs_user_id, file_id, summaryId, startTimeInSeconds) SELECT cs_user_id, file_id, summaryId, startTimeInSeconds FROM fitfiles WHERE cs_user_id = %d', USER ) );
$sql->execute_query( sprintf( "UPDATE fitfiles SET created_ts = NOW() - INTERVAL 40 DAY WHERE file_id = %d", $deleted ) );
$p->status->clear( 'assets' );
$p->status->error( 'Bearer call failed http=410' );
$p->status->error( 'Bearer call failed http=410' );
$p->status->record( $sql, [ 'tablename' => 'fitfiles', 'file_id' => $deleted ] );
$report = function( $args ){
    exec( 'cd ../connectstats && php fitfiles_report.php ' . $args . ' 2>&1', $out, $code );
    return $code == 0 ? implode( "\n", $out ) : "exit $code: " . implode( "\n", $out );
};
$out = $report( sprintf( '--months=24 --user=%d', USER ) );
check( preg_match( '/^total +6 +3$/m', $out ) && preg_match( '/^ +2  skipped: activity older than 12 months$/m', $out )
       && preg_match( '/^ +1  Bearer call failed http=410$/m', $out ), 'report of a user: files, missing, reasons', $out );
check( preg_match( sprintf( '/^ +%d +4 +1 /m', USER ), $report( '--limit=1000' ) ), 'report of all users', $report( '--limit=1000' ) );
$out = $report( '--link-lifetime' );
check( preg_match( '/^later +0 +1 +0$/m', $out ) && preg_match( '/^up to 1 hour +[1-9]/m', $out ), 'report of link lifetime', $out );

cleanup( $sql );
if( is_dir( $dir ) ){
    foreach( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $f ){
        $f->isDir() ? rmdir( $f ) : unlink( $f );
    }
    rmdir( $dir );
}
printf( "%d failures\n", $failures );
exit( $failures == 0 ? 0 : 1 );
