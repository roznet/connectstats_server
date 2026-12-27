<?php
/**
 * Import of one user's old activities and files, prepared on their computer by setup/garmin_history/
 * (designs/garmin-history.md). Used by connectstats/import_history.php, never by a web request.
 *
 * Adds what the server lacks and changes nothing else: an activity it has only gets its file, when it has none.
 *
 * The activity row is inserted last, in one statement, with its file linked and parsed. The app syncs by
 * activity_id and asks for the file of what it gets: a row inserted first could reach it before its file. Each
 * activity is committed on its own for the same reason: rows of a long transaction would appear below the ids
 * the app has already gone past, and never reach it.
 */
class HistoryImport {

    private $process;
    private $sql;
    private $cs_user_id;
    private $userId;
    private $folder;
    private $log;
    /** The user's activities, by summaryId and by start: [activity_id, file_id, summaryId, startTimeInSeconds] */
    private $by_summary = array();
    private $by_start = array();

    /** @param callable|null $log is given one array per change, before going on to the next: what undo() needs */
    function __construct( $process, $cs_user_id, $folder = NULL, ?callable $log = NULL ){
        $this->process = $process;
        $this->sql = $process->sql;
        $this->cs_user_id = intval( $cs_user_id );
        $this->folder = $folder;
        $this->log = $log ?? function( $entry ){};
        $user = $this->sql->query_first_row( sprintf( 'SELECT userId FROM users WHERE cs_user_id = %d', $this->cs_user_id ) );
        if( empty( $user['userId'] ) ){
            throw new \RuntimeException( sprintf( 'no user %d', $this->cs_user_id ) );
        }
        $this->userId = $user['userId'];
    }

    static function read_lines( $path ){
        $rows = array();
        foreach( @file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ?: array() as $n => $line ){
            $row = json_decode( $line, true );
            if( ! is_array( $row ) ){
                throw new \RuntimeException( sprintf( '%s line %d is not JSON', basename( $path ), $n + 1 ) );
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     *  What there is to do, newest first: [ 'action' => 'add'|'file', 'activity', 'file', 'existing' ]. Reads only.
     *  @param int|null $before only activities that started before this time
     *  @return array [ items, counts ]
     */
    function plan( $before = NULL ){
        $activities = self::read_lines( $this->folder . '/activities.jsonl' );
        if( count( $activities ) == 0 ){
            throw new \RuntimeException( 'no activities in ' . $this->folder );
        }
        $files = array_column( self::read_lines( $this->folder . '/files.jsonl' ), NULL, 'summaryId' );
        $rows = $this->sql->query_as_array( sprintf( 'SELECT activity_id,file_id,summaryId,startTimeInSeconds FROM activities WHERE cs_user_id = %d', $this->cs_user_id ) );
        $this->by_summary = array_column( $rows, NULL, 'summaryId' );
        $this->by_start = array_column( $rows, NULL, 'startTimeInSeconds' );

        $items = array();
        $counts = array( 'in the export' => count( $activities ), 'too recent' => 0, 'already there' => 0, 'same activity' => 0, 'to add' => 0, 'to add without a file' => 0, 'to give a file' => 0 );
        foreach( $activities as $activity ){
            foreach( array( 'summaryId', 'startTimeInSeconds', 'durationInSeconds', 'activityType' ) as $key ){
                if( ! isset( $activity[$key] ) ){
                    throw new \RuntimeException( sprintf( 'an activity has no %s', $key ) );
                }
            }
            if( isset( $activity['parentSummaryId'] ) || ! empty( $activity['isParent'] ) ){
                throw new \RuntimeException( 'multisport activities are not handled' );
            }
            $file = $files[ $activity['summaryId'] ] ?? NULL;
            $existing = $this->by_summary[ $activity['summaryId'] ] ?? NULL;
            if( $existing && intval( $existing['startTimeInSeconds'] ) == intval( $activity['startTimeInSeconds'] ) ){
                $counts['same activity'] += 1;
            }
            $existing = $existing ?? $this->by_start[ $activity['startTimeInSeconds'] ] ?? NULL;
            if( $before !== NULL && $activity['startTimeInSeconds'] >= $before ){
                $counts['too recent'] += 1;
            }else if( ! $existing ){
                $counts['to add'] += 1;
                $counts['to add without a file'] += $file ? 0 : 1;
                $items[] = array( 'action' => 'add', 'activity' => $activity, 'file' => $file, 'existing' => NULL );
            }else if( $file && ! $existing['file_id'] ){
                $counts['to give a file'] += 1;
                $items[] = array( 'action' => 'file', 'activity' => $activity, 'file' => $file, 'existing' => $existing );
            }else{
                $counts['already there'] += 1;
            }
        }
        // The key gives one person's account: an activity in common shows that it is this user's
        if( count( $rows ) > 0 && $counts['same activity'] == 0 ){
            throw new \RuntimeException( sprintf( 'user %d has activities, and none is in this export: is it theirs?', $this->cs_user_id ) );
        }
        usort( $items, function( $a, $b ){ return $b['activity']['startTimeInSeconds'] <=> $a['activity']['startTimeInSeconds']; } );
        return array( $items, $counts );
    }

    /** Do one item of plan(). Throws on a failure, and doing it again then goes on from where it stopped.
     *  @return string how the file was parsed (GarminProcess::reprocess_fit_file) or 'no file' */
    function import( array $item ){
        $activity = $item['activity'];
        $file_id = NULL;
        $status = 'no file';
        if( $item['action'] == 'file' ){
            // Garmin may have pushed one since plan(): stop before storing a second
            $now = $this->sql->query_first_row( sprintf( 'SELECT file_id FROM activities WHERE activity_id = %d AND cs_user_id = %d', $item['existing']['activity_id'], $this->cs_user_id ) );
            if( ! $now || $now['file_id'] ){
                throw new \RuntimeException( sprintf( 'activity %s is gone or already has a file', $activity['summaryId'] ) );
            }
        }
        if( $item['file'] ){
            list( $file_id, $status ) = $this->import_file( $activity, $item['file'] );
        }
        if( $item['action'] == 'file' ){
            $activity_id = intval( $item['existing']['activity_id'] );
            $this->run( sprintf( 'UPDATE activities SET file_id = %d WHERE activity_id = %d AND cs_user_id = %d AND file_id IS NULL', $file_id, $activity_id, $this->cs_user_id ) );
            if( $this->sql->connection->affected_rows != 1 ){
                throw new \RuntimeException( sprintf( 'activity %s got a file meanwhile', $activity['summaryId'] ) );
            }
        }else{
            // Garmin may have pushed it since plan()
            $row = array( 'summaryId' => $activity['summaryId'], 'startTimeInSeconds' => intval( $activity['startTimeInSeconds'] ) );
            if( $this->sql->row_exists( 'activities', $row, array_keys( $row ) ) ){
                throw new \RuntimeException( sprintf( 'activity %s is already there', $activity['summaryId'] ) );
            }
            $row += array( 'cs_user_id' => $this->cs_user_id, 'userId' => $this->userId, 'json' => json_encode( $activity ) );
            if( $file_id ){
                $row['file_id'] = $file_id;
            }
            $activity_id = $this->insert( 'activities', $row, 'activity_id', $file_id );
        }
        if( $item['action'] == 'file' ){
            $this->run( sprintf( 'UPDATE fitfiles SET activity_id = %d WHERE file_id = %d', $activity_id, $file_id ) );
        }
        return $status;
    }

    /**
     *  Insert a row and log its id, both or neither, so that undo() knows every row; for an activity with a file, with the
     *  file's link back to it. Nothing slow in here: until the commit, the app can't see an id it may already go past.
     */
    private function insert( $table, array $row, $key, $file_id = NULL ){
        $db = $this->sql->connection;
        $db->begin_transaction();
        try {
            if( ! $this->sql->insert_or_update( $table, $row ) ){
                throw new \RuntimeException( sprintf( 'not inserted in %s: %s', $table, $this->sql->lasterror ) );
            }
            $id = intval( $this->sql->insert_id() );
            if( $file_id ){
                $this->run( sprintf( 'UPDATE fitfiles SET activity_id = %d WHERE file_id = %d', $id, $file_id ) );
            }
            ( $this->log )( array( 'summaryId' => $row['summaryId'], $key => $id ) + ( $table == 'fitfiles' ? array( 'new_row' => true ) : array() ) );
            if( ! $db->commit() ){
                throw new \RuntimeException( 'not committed: ' . $db->error );
            }
        } catch( \Throwable $e ){
            $db->rollback();
            throw $e;
        }
        return $id;
    }

    /** @return array [ file_id, status ] */
    private function import_file( array $activity, array $file ){
        $name = basename( (string)( $file['path'] ?? '' ) );
        $type = strtolower( (string)( $file['fileType'] ?? '' ) );
        $data = @file_get_contents( $this->folder . '/files/' . $name );
        if( $data === false || hash( 'sha256', $data ) !== ( $file['sha256'] ?? '' ) ){
            throw new \RuntimeException( sprintf( 'file %s is missing or not the one exported', $name ) );
        }
        if( ! in_array( $type, GarminProcess::FILE_TYPES, true ) || ! $this->process->validate_fit_file( $data, $type )
            || ( $type == 'fit' && GarminProcess::fit_missing_bytes( $data ) > 0 ) ){
            throw new \RuntimeException( sprintf( 'file %s is not a complete %s', $name, $type ) );
        }

        // A row without content: Garmin pushed the file and it was skipped as too old, or an import stopped here
        $row = $this->sql->query_first_row( sprintf( "SELECT file_id,asset_id,cs_user_id,activity_id FROM fitfiles WHERE summaryId = '%s'", $this->sql->escape( $activity['summaryId'] ) ) );
        if( $row && $row['cs_user_id'] !== NULL && intval( $row['cs_user_id'] ) != $this->cs_user_id ){
            throw new \RuntimeException( sprintf( 'file of activity %s belongs to somebody else', $activity['summaryId'] ) );
        }
        if( $row ){
            $file_id = intval( $row['file_id'] );
            $this->run( sprintf( 'UPDATE fitfiles SET cs_user_id = %d WHERE file_id = %d', $this->cs_user_id, $file_id ) );
        }else{
            $new = array( 'summaryId' => $activity['summaryId'], 'startTimeInSeconds' => intval( $activity['startTimeInSeconds'] ),
                          'fileType' => strtoupper( $type ), 'userId' => $this->userId, 'cs_user_id' => $this->cs_user_id );
            $file_id = $this->insert( 'fitfiles', $new, 'file_id' );
        }
        if( ! $row || ! $row['asset_id'] ){
            if( $row ){
                ( $this->log )( array( 'summaryId' => $activity['summaryId'], 'file_id' => $file_id, 'new_row' => false ) );
            }
            $this->process->status->clear( 'assets' );
            $path = $this->process->file_path_for_file_row( array( 'file_id' => $file_id, 'cs_user_id' => $this->cs_user_id, 'fileType' => $type ) );
            $this->process->save_file_data( 'fitfiles', $file_id, $path, $data );
            if( $this->process->status->hasError() ){
                throw new \RuntimeException( sprintf( 'file %s not stored: %s', $name, join( ', ', $this->process->status->messages ) ) );
            }
        }
        if( $type != 'fit' ){
            return array( $file_id, 'not a FIT file' );
        }
        // Everything an import does, without the weather
        $parsed = $this->process->reprocess_fit_file( $file_id, true );
        if( $parsed['status'] == 'errors' || $parsed['status'] == 'no_data' ){
            throw new \RuntimeException( sprintf( 'file %s: %s', $name, $parsed['message'] ) );
        }
        return array( $file_id, $parsed['status'] );
    }

    /**
     *  Take back what was logged, and only that. The app keeps what it has already synced.
     *  @param array $entries the lines given to $log
     *  @return array counts of what is (or with $execute false, would be) removed
     */
    function undo( array $entries, $execute ){
        $activity_ids = array();
        $files = array();
        foreach( $entries as $entry ){
            // The ids and the summary must still go together, for this user
            $where = sprintf( "summaryId = '%s' AND cs_user_id = %d", $this->sql->escape( $entry['summaryId'] ?? '' ), $this->cs_user_id );
            if( isset( $entry['activity_id'] ) && $this->sql->query_first_row( sprintf( 'SELECT 1 AS found FROM activities WHERE activity_id = %d AND %s', $entry['activity_id'], $where ) ) ){
                $activity_ids[] = intval( $entry['activity_id'] );
            }
            if( isset( $entry['file_id'] ) && $this->sql->query_first_row( sprintf( 'SELECT 1 AS found FROM fitfiles WHERE file_id = %d AND %s', $entry['file_id'], $where ) ) ){
                // Logged again when an import stopped before storing the content: the first time tells who made the row
                $files[ intval( $entry['file_id'] ) ] = ( $files[ intval( $entry['file_id'] ) ] ?? false ) || ! empty( $entry['new_row'] );
            }
        }
        if( $execute ){
            foreach( $activity_ids as $id ){
                $this->run( sprintf( 'DELETE FROM activities WHERE activity_id = %d', $id ) );
            }
            foreach( $files as $file_id => $new_row ){
                $asset = $this->sql->query_first_row( sprintf( "SELECT asset_id,path FROM assets WHERE file_id = %d AND tablename = 'fitfiles'", $file_id ) );
                if( substr( (string)( $asset['path'] ?? '' ), 0, 3 ) == 's3:'
                    && $this->process->delete_many_from_s3_bucket( $this->process->api_config['save_to_s3_bucket'], array( substr( $asset['path'], 3 ) ) ) !== array() ){
                    throw new \RuntimeException( sprintf( 'file %d not deleted from storage', $file_id ) );
                }
                foreach( array( 'fitsession', 'activity_metrics', 'activity_efforts', 'activity_tracks' ) as $table ){
                    $this->run( sprintf( 'DELETE FROM `%s` WHERE file_id = %d', $table, $file_id ) );
                }
                $this->run( sprintf( "DELETE FROM assets WHERE file_id = %d AND tablename = 'fitfiles'", $file_id ) );
                $this->run( sprintf( 'UPDATE activities SET file_id = NULL WHERE file_id = %d AND cs_user_id = %d', $file_id, $this->cs_user_id ) );
                $this->run( sprintf( $new_row ? 'DELETE FROM fitfiles WHERE file_id = %d' : 'UPDATE fitfiles SET asset_id = NULL WHERE file_id = %d', $file_id ) );
            }
        }
        return array( 'activities' => count( $activity_ids ), 'files' => count( $files ) );
    }

    private function run( $query ){
        if( ! $this->sql->execute_query( $query ) ){
            throw new \RuntimeException( $this->sql->lasterror );
        }
    }
}
?>
