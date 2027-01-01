<?php
/*
 *  MIT Licence
 *
 *  Copyright (c) 2019 Brice Rosenzweig.
 *
 *  Permission is hereby granted, free of charge, to any person obtaining a copy
 *  of this software and associated documentation files (the "Software"), to deal
 *  in the Software without restriction, including without limitation the rights
 *  to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 *  copies of the Software, and to permit persons to whom the Software is
 *  furnished to do so, subject to the following conditions:
 *  
 *  The above copyright notice and this permission notice shall be included in all
 *  copies or substantial portions of the Software.
 *  
 *  THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 *  IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 *  FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 *  AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 *  LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 *  OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 *  SOFTWARE.
 *  
 *
 */

/*
 * Daily clean-up of the bug reports:
 *   1. The file of a report without email and description is deleted.
 *   2. A report is deleted MAX_DAYS after it was sent, with its file. The privacy policy
 *      promises it (privacy/PRIVACY.md): change both together.
 *
 * Usage: php clean.php [--dry-run]     --dry-run: says what would be deleted, changes nothing
 * Exit code 1 if something couldn't be deleted. The next run tries again.
 */


if (!isset($argv[0]) || isset($_SERVER['HTTP_HOST']) || isset($_SERVER['REQUEST_METHOD'])) {
    header('HTTP/1.1 403 Forbidden');
    die;
}

const MAX_DAYS = 365;

$unknown = array_diff( array_slice( $argv, 1 ), array( '--dry-run' ) );
if( $unknown ){
    fwrite( STDERR, 'Unknown option: ' . implode( ' ', $unknown ) . PHP_EOL );
    exit( 2 );
}
$dry_run = in_array( '--dry-run', $argv, true );
$failed = 0;

include_once( dirname( __DIR__, 1 ) ) . '/api/sql_helper.php';
include('config_bugreport.php');

$sql = new sql_helper( $bug_config );
$bug_data_directory = $bug_config['bug_data_directory'];

$rows = $sql->query_as_array( "SELECT * FROM gc_bugreports WHERE filesize IS NOT NULL AND email IS NULL AND description IS NULL" );
$to_clean = 0;
$count_total = 0;
$count_to_delete = 0;

$sql->verbose = true;

foreach( $rows as $row) {
    $count_total += 1;
    $fn = sprintf( '%s/%s', $bug_data_directory, $row['filename'] );
    if( $dry_run ){
        $count_to_delete += intval( file_exists( $fn ) );
        continue;
    }
    if( file_exists($fn) ){
        $to_clean += intval($row['filesize']);
        printf( '%s %s'.PHP_EOL, $fn, $row['filesize'] );
        $count_to_delete += 1;
        if( unlink( $fn ) ){
            $query = sprintf('UPDATE gc_bugreports SET filesize = NULL WHERE `id` = %d', $row['id']);
            $sql->execute_query($query);
        }
    }else{
        $query = sprintf('UPDATE gc_bugreports SET filesize = NULL WHERE `id` = %d', $row['id']);
        $sql->execute_query($query);
    }
}

printf( '%s: %dMb %d/%d'.PHP_EOL, $dry_run ? 'Would clean' : 'Cleaned', $to_clean / 1024 / 1024, $count_to_delete, $count_total );

// Old reports. The files go by the date in their name, whatever the table says: many old rows have
// lost their file, and a file that couldn't be deleted is found again by the next run.
$cutoff = strtotime( '-' . MAX_DAYS . ' days' );
$old_files = array();
foreach( glob( $bug_data_directory . '/[0-9][0-9][0-9][0-9]/[0-9][0-9]/bugreport_*.zip' ) ?: array() as $fn ){
    if( preg_match( '/^bugreport_([0-9]{8})_[0-9]+\.zip$/', basename( $fn ), $m ) && $m[1] < date( 'Ymd', $cutoff ) ){
        $old_files[] = $fn;
    }
}
// Databases taken out of a report by the admin page (list.php)
foreach( glob( $bug_data_directory . '/sqlite/*' ) ?: array() as $fn ){
    if( is_file( $fn ) && filemtime( $fn ) < $cutoff ){
        $old_files[] = $fn;
    }
}
if( ! $dry_run ){
    foreach( $old_files as $fn ){
        if( ! unlink( $fn ) ){
            fwrite( STDERR, 'ERROR: could not delete ' . $fn . PHP_EOL );
            $failed = 1;
        }
    }
}

// Rows without a date are old: an upload always sets it.
// The newest row stays, emptied, as the next report's id is the highest one plus 1 (bugreport.php).
$old = sprintf( "(updatetime IS NULL OR updatetime < '%s')", date( 'Y-m-d 00:00:00', $cutoff ) );
$newest = intval( $sql->query_first_row( 'SELECT MAX(id) AS id FROM gc_bugreports' )['id'] ?? 0 );
$old_rows = intval( $sql->query_first_row( "SELECT COUNT(*) AS n FROM gc_bugreports WHERE $old AND id <> $newest" )['n'] ?? 0 );
if( ! $dry_run ){
    $done = $sql->execute_query( "DELETE FROM gc_bugreports WHERE $old AND id <> $newest" )
        && $sql->execute_query( "UPDATE gc_bugreports SET description = NULL, email = NULL, filename = NULL, filesize = NULL, commonid = NULL, update_token = NULL, platformString = NULL WHERE $old AND id = $newest" );
    if( ! $done ){
        fwrite( STDERR, 'ERROR: old reports not deleted: ' . $sql->lasterror . PHP_EOL );
        $failed = 1;
    }
}
printf( '%s older than %d days: %d reports, %d files'.PHP_EOL, $dry_run ? 'Would delete' : 'Deleted', MAX_DAYS, $old_rows, count( $old_files ) );

exit( $failed );

