<?php
/*
 * Import one user's old activities and FIT files, exported by setup/garmin_history/ on their
 * computer (designs/garmin-history.md). Adds only what the server lacks.
 *
 * Usage: php import_history.php --user=CS_USER_ID --from=EXPORT_FOLDER [options]   (from api/connectstats)
 *        php import_history.php --user=CS_USER_ID --from=EXPORT_FOLDER --repair [--execute --log=FILE --keep=FOLDER]
 *        php import_history.php --user=CS_USER_ID --undo=LOG [--execute]
 *
 * Without --execute this only counts. No personal data in the output: ids and counts.
 *
 * Options:
 *   --execute       Do it
 *   --log=FILE      Where to note the new ids, for --undo. Required with --execute, appended to
 *   --before=DATE   Only activities that started before this day (YYYY-MM-DD, UTC)
 *   --limit=N       At most N activities, newest first
 *   --sleep-ms=N    Pause after each one (default 50)
 *   --repair        Instead of adding: in the activities the server has, correct the climb and run cadence that Garmin sent too
 *                   small until October 2019, and restore the files that are damaged or absent, with all that is computed
 *                   from them. With --execute, --keep is an existing folder for the damaged files that are replaced
 *   --undo=LOG      Remove what LOG lists. A phone that has synced it keeps its copy
 *
 * Stops at the first failure (exit code 1). Run it again to go on: what is done is skipped.
 */

include_once('../shared.php');
include_once('../lib/HistoryImport.php');

$process = new GarminProcess();
$process->ensure_commandline( $argv ?? NULL );

$options = getopt( '', [ 'user:', 'from:', 'undo:', 'execute', 'repair', 'keep:', 'log:', 'before:', 'limit:', 'sleep-ms:' ] );
$execute = isset( $options['execute'] );
$repair = isset( $options['repair'] );
$before = isset( $options['before'] ) ? DateTime::createFromFormat( '!Y-m-d', $options['before'], new DateTimeZone( 'UTC' ) ) : NULL;
if( intval( $options['user'] ?? 0 ) <= 0 || isset( $options['from'] ) == isset( $options['undo'] ) || $before === false
    || ( $execute && isset( $options['from'] ) && empty( $options['log'] ) )
    || ( $repair && ( isset( $options['undo'] ) || $before || ( $execute && ! is_dir( $options['keep'] ?? '' ) ) ) ) ){
    fwrite( STDERR, "Usage: php import_history.php --user=ID (--from=FOLDER [--execute --log=FILE] [--before=YYYY-MM-DD] [--limit=N] [--sleep-ms=N] [--repair [--keep=FOLDER]] | --undo=LOG [--execute])\n" );
    exit( 2 );
}

$process->ensure_schema();
$prefix = $execute ? '' : '[DRY-RUN] ';
try {
    if( isset( $options['undo'] ) ){
        if( ! is_readable( $options['undo'] ) ){
            throw new RuntimeException( 'cannot read the log' );
        }
        $import = new HistoryImport( $process, $options['user'] );
        $counts = $import->undo( HistoryImport::read_lines( $options['undo'] ), $execute );
        printf( "%s%d activities and %d files %s\n", $prefix, $counts['activities'], $counts['files'], $execute ? 'removed' : 'to remove' );
        exit( 0 );
    }

    $log = NULL;
    if( $execute ){
        $handle = fopen( $options['log'], 'a' );
        if( ! $handle ){
            throw new RuntimeException( 'cannot write the log' );
        }
        $log = function( $entry ) use ( $handle ){
            if( fwrite( $handle, json_encode( $entry ) . "\n" ) === false || ! fflush( $handle ) ){
                throw new RuntimeException( 'cannot write the log' );
            }
        };
    }
    $import = new HistoryImport( $process, $options['user'], $options['from'], $log );
    list( $items, $counts ) = $repair ? $import->plan_repair() : $import->plan( $before ? $before->getTimestamp() : NULL );
    foreach( $counts as $what => $n ){
        printf( "%s%6d %s\n", $prefix, $n, $what );
    }
    if( isset( $options['limit'] ) ){
        $items = array_slice( $items, 0, max( 0, intval( $options['limit'] ) ) );
    }
    if( ! $execute ){
        printf( "DRY RUN - nothing %s, %d would be. Add --execute --log=FILE%s to run.\n", $repair ? 'repaired' : 'imported', count( $items ), $repair ? ' --keep=FOLDER' : '' );
        exit( 0 );
    }
    $done = array();
    foreach( $items as $n => $item ){
        try {
            $status = $repair ? $import->repair( $item, $options['keep'] ) : $import->import( $item );
        } catch( Throwable $e ){
            throw new RuntimeException( sprintf( 'activity %s, after %d done: %s', $repair ? $item['summaryId'] : $item['activity']['summaryId'], $n, $e->getMessage() ) );
        }
        $done[$status] = ( $done[$status] ?? 0 ) + 1;
        if( ! in_array( $status, [ 'parsed', 'no file', 'summary' ] ) ){
            printf( "activity %s: %s\n", $repair ? $item['summaryId'] : $item['activity']['summaryId'], $status );
        }
        if( ( $n + 1 ) % 100 == 0 ){
            printf( "%s %d of %d\n", date( 'H:i:s' ), $n + 1, count( $items ) );
        }
        usleep( max( 0, intval( $options['sleep-ms'] ?? 50 ) ) * 1000 );
    }
    printf( "%s %d: %s\n", $repair ? 'repaired' : 'imported', count( $items ), json_encode( $done ) );
} catch( RuntimeException $e ){
    printf( "STOPPED: %s\n", $e->getMessage() );
    exit( 1 );
}
?>
