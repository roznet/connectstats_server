<?php
/**
 *  A downloaded FIT file whose write to S3 fails is stored in the database, and read from there
 *  (GarminProcess::file_callback_one, data_from_asset_row).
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
    function get_url_data_for_user( $url, $user ){
        return $this->data;
    }
}

function cleanup( $sql ){
    $sql->execute_query( sprintf( "DELETE FROM assets WHERE tablename = 'fitfiles' AND file_id IN (SELECT file_id FROM fitfiles WHERE cs_user_id = %d)", USER ) );
    foreach( [ 'fitfiles', 'tokens', 'users_usage', 'users' ] as $table ){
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

function callback( $p, $sql, $summary ){
    $sql->insert_or_update( 'fitfiles', [ 'cs_user_id' => USER, 'userId' => 'storage-test', 'summaryId' => $summary, 'fileType' => 'FIT',
                                          'startTimeInSeconds' => time(), 'callbackURL' => 'https://apis.garmin.com/wellness-api/rest/activityFile?id=1' ] );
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

cleanup( $sql );
if( is_dir( $dir ) ){
    foreach( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $f ){
        $f->isDir() ? rmdir( $f ) : unlink( $f );
    }
    rmdir( $dir );
}
printf( "%d failures\n", $failures );
exit( $failures == 0 ? 0 : 1 );
