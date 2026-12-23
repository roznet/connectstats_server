<?php
/**
 *  Reads one stored FIT file for the MCP service, which never gets the S3 keys
 *  (designs/mcp-tools.md, "Reading FIT files"). Used only by docker/fit-reader/index.php.
 *
 *  Of GarminProcess it uses the storage and the fitjson call. Its own constructor: a single
 *  database connection, with the reader's MySQL user, which can only SELECT what read() needs.
 */
class FitReader extends GarminProcess {
    /** What is passed on. The rest of the file isn't: it holds the user's profile (weight, age) */
    const MESSAGES = array( 'session', 'lap', 'split', 'set' );
    /** and with $records: these columns, as far as the file has them, and the timer's events (pauses) */
    const COLUMNS = array( 'timestamp', 'distance', 'speed', 'enhanced_speed', 'altitude', 'enhanced_altitude', 'heart_rate', 'power', 'cadence',
                           'fractional_cadence', 'temperature', 'respiration_rate', 'enhanced_respiration_rate' );
    /** Only when asked for: where someone was */
    const POSITION = array( 'position_lat', 'position_long' );
    const S3_SECONDS = 10;
    const PARSE_SECONDS = 10;
    /** Exit codes that say nothing about the file: 124 timeout, 126 and 127 no fitjson, 137 killed (memory) */
    const NOT_THE_FILE = array( 124, 126, 127, 137 );

    /** @param array $api_config config.php's, with the reader's own db_username and db_password */
    function __construct( array $api_config ){
        $this->start_ts = microtime( true );
        $this->verbose = false;
        $this->api_config = $api_config;
        $this->status = new StatusCollector();
        $this->sql = new sql_helper( $api_config, 'database', true );
        S3::$timeout = self::S3_SECONDS;
    }

    /**
     *  @return array 'status' and, for 'ok', 'messages' (FIT message name => list, as `fitjson activity`
     *          gives them), and 'records' (column => a value per record) when asked for. The other statuses are facts about this file:
     *            'not_found'   no such file for this user
     *            'no_fit_file' announced by Garmin but never downloaded, or not a FIT file
     *            'damaged'     shorter than its header says (designs/storage.md): never parsed
     *            'unreadable'  fitjson can't parse it
     *            'no_session'  it parses, but holds no activity
     *  @throws RuntimeException when the database, the storage or fitjson fails: says nothing about the file
     */
    function read( int $file_id, int $cs_user_id, bool $records = false, bool $location = false ) : array {
        $row = $this->sql->query_first_row( sprintf(
            'SELECT f.fileType, a.path, a.data FROM fitfiles f LEFT JOIN assets a ON a.asset_id = f.asset_id WHERE f.file_id = %d AND f.cs_user_id = %d',
            $file_id, $cs_user_id ) );
        if( $this->sql->lasterror ){
            throw new \RuntimeException( 'database: '.$this->sql->lasterror );
        }
        if( ! $row ){
            return array( 'status' => 'not_found' );
        }
        if( ( isset( $row['fileType'] ) && strtolower( $row['fileType'] ) != 'fit' ) || ( ! $row['path'] && ! $row['data'] ) ){
            return array( 'status' => 'no_fit_file' );
        }
        $data = $this->data_from_asset_row( $row );
        if( ! $data ){
            throw new \RuntimeException( 'the storage gave no data' );
        }
        if( self::fit_missing_bytes( $data ) > 0 ){
            return array( 'status' => 'damaged' );
        }
        try {
            $doc = $this->fit_activity_summary( $data, self::PARSE_SECONDS, $records );
        } catch( \RuntimeException $e ){
            if( in_array( $e->getCode(), self::NOT_THE_FILE, true ) ){
                throw $e;
            }
            return array( 'status' => 'unreadable' );
        }
        $messages = array_intersect_key( $doc['messages'] ?? array(), array_flip( self::MESSAGES ) );
        if( empty( $messages['session'] ) ){
            return array( 'status' => 'no_session' );
        }
        $rv = array( 'status' => 'ok', 'messages' => $messages );
        if( $records ){
            $rv['messages']['event'] = array_values( array_filter( $doc['messages']['event'] ?? array(),
                function( $e ){ return ( $e['event'] ?? null ) === 'timer'; } ) );
            $columns = array_merge( self::COLUMNS, $location ? self::POSITION : array() );
            // An object also when there is none, unlike a reader that doesn't know $records
            $rv['records'] = (object)array_intersect_key( $doc['records']['columns'] ?? array(), array_flip( $columns ) );
        }
        return $rv;
    }
}
