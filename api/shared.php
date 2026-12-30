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


error_reporting(E_ALL & ~E_DEPRECATED);

/*
 * 
 *  ----- Typical Workflow ----
 *  1. Garmin API:       oauth process with garmin, returns accessToken and accessTokenSecret
 *  2. ConnectStats API: Register user on connectstats and get cs_user_id 
 *                        uri: api/connectstats/user_register 
 *                        php: register_user()
 *  3. ConnectStats API: Validate the token id is correct and get information about the user
 *                        uri: api/connectstats/validateuser
 *                        php: validate_user()
 *
 *  6. Garmin API:        Callback from garmin with new activities
 *                        uri: api/garmin/activities
 *                        php: save_to_cache('activities')
 *                        desc: save into table cache_activities
 *                        next: push to the queue 'runactivities.php #insertIdInCache#'
 *        6.2             run: php runactivities.php #cache_id#
 *                        php: process('activities', cache_id )
 *                        desc: update activities table with info in cache_activities @ cache_id, try to link to existing fitfiles
 *  7. Garmin API:        Callback from garmin with new files and callbackURL (one for new activities, multiple for backfill callback)
 *                        uri: api/garmin/file
 *                        php: save_to_cache('fitfiles')
 *                        desc: update fitfiles table with info in cache_fitfiles @ cache_id, try to link to existing fitfiles
 *                        next: push to the queue 'runfitfiles.php #insertIdIncache#'
 *        7.2             run: php runfitfiles.php cache_id
 *                        php: process('activities', cache_id )
 *                        next: if callbackURL, will start a runcallback.php file_id to trigger the download
 *        7.3             run: php runcallback.php file_id
 *                        php: run_file_callback( 'fitfiles', [ file_id1, file_id2, ... ] )
 *                        desc: do the callback to the service to get the file and save in assets table reference
 *        7.4             run: php runfitextract.php file_id
 *                        desc: if file from active user and valid: extract fit session info and potentially download weather info
 *                        php: fit_extract( file_id, fit->data_mesgs ) 
 *                             
 *                        
 * 11. Connectstats API:  Maintenance of the database state 
 *                        uri: api/garmin/maintenance
 *                        Trying to download missing callback calls: maintenance_fix_missing_callback()
 *                        Trying to link activities to files calls: maintenance_link_activity_files()
 * 12. Connectstats API:  Get extra json data for activity, for example weather or fit file session information
 *                        uri: api/connectstats/json
 *                        php: query_json()
 */


include_once( 'queue.php');
include_once( 'sql_helper.php');
include_once( 'S3.php' );
include_once( 'lib/Auth.php' );
include_once( 'lib/McpPairing.php' );
include_once( 'lib/McpHistory.php' );
include_once( 'lib/McpNotices.php' );
include_once( 'lib/SnapshotReader.php' );
include_once( 'lib/AppEndpoint.php' );
include_once( 'lib/McpEndpoint.php' );
include_once( 'lib/GarminOAuth2.php' );
include_once( 'lib/Apns.php' );
include_once( 'lib/Backfill.php' );
include_once( 'lib/ActivityMetrics.php' );
include_once( 'lib/ActivityEfforts.php' );
include_once( 'lib/EffortsHistory.php' );
include_once( 'lib/EffortsApp.php' );
include_once( 'lib/ActivityTracks.php' );
include_once( 'lib/HealthSummary.php' );
include_once( 'lib/Health.php' );
include_once( 'lib/HealthApp.php' );
include_once( 'lib/HealthEndpoint.php' );
include_once( 'lib/Weather.php' );
include_once( 'lib/UserDeletion.php' );
include_once( 'lib/AccountDeletion.php' );

class garmin_sql extends sql_helper{
	function __construct() {
        include( 'config.php' );
		parent::__construct( $api_config );
	}
}

class StatusCollector {
    function __construct( ){
        $this->messages = array();
        $this->table = NULL;
        $this->verbose = false;

        if( isset( $_SERVER['HTTP_USER_AGENT'] ) ){
            $this->HTTP_USER_AGENT = $_SERVER['HTTP_USER_AGENT'];
        }else{
            $this->HTTP_USER_AGENT = 'Not available';
        }
        if( isset( $_SERVER['REMOTE_ADDR'] ) ){
            $this->REMOTE_ADDR = $_SERVER['REMOTE_ADDR'];
        }else{
            $this->REMOTE_ADDR = 'Not available';
        }
    }

    function clear($table){
        $this->table = $table;
        $this->messages = array();
    }
    
    function log(){
        if( !isset( $this->start_ts ) ){
            $this->start_ts = microtime(true);
        }
        
        $args = func_get_args();
        $tag = array_shift( $args );
        $fmt = array_shift( $args );

        // No arguments: $fmt is the message itself; a '%' in it makes vsprintf throw on PHP 8
        $msg = count( $args ) > 0 ? vsprintf( $fmt, $args ) : $fmt;
        
        printf( "%s:%.3f: %s".PHP_EOL, $tag, microtime(true)-$this->start_ts, $msg );
    }
    
    function error( $msg ){
        if( $this->verbose ){
            $this->log( "ERROR", $msg );
        }
        array_push( $this->messages, $msg );
    }

    function success() {
        return( count( $this->messages ) == 0);
    }
    function hasError() {
        return( count( $this->messages ) > 0 );
    }

    function record($sql,$rawdata) {
        if(  $sql && $this->table !== NULL ){
            $error_table = sprintf( "error_%s", $this->table );

            if( ! $sql->table_exists( $error_table ) ){
                $sql->create_or_alter( $error_table, array(
                    'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                    'json' => 'MEDIUMTEXT',
                    'message' => 'TEXT',
                    'user_agent' => 'TEXT',
                    'remote_addr' => 'TEXT'
                ) );
                                                        
            }
            if( gettype( $rawdata ) == 'array' ){
                $rawdata = json_encode( $rawdata );
            }
            $row = array( 'json' => $rawdata,
                          'message' => implode(', ', $this->messages ),
                          'user_agent' => $this->HTTP_USER_AGENT,
                          'remote_addr' => $this->REMOTE_ADDR,
            );

            if( ! $sql->insert_or_update( $error_table, $row ) ){
                $this->log('ERROR', 'Failed To Record: %s', $sql->lasterror );
            }
        }else{
            print( "ERRORS".PHP_EOL );
            print_r( $this->messages );
        }
    }
}

/**
 *   This is the main functionality for paging activities and files in queries
 *   It constructs the proper where and paging construct for a select query
 *   The parameters are extracted from the GET params.
 * 
 *   Several style of paging are supported:
 *   - start & limit: the first activitity will be at `start` offset from the latest activities 
 *   and a maximum of `limit` activities are returned
 *
 *   - activity_id: will only return data for that activity id, limit will be irrelevant
 *   
 *   - from_activity_id: will return only activities with a higher activity_id than `from_activity_id`
 *
 *   - after_activity_id: sync cursor, see GarminProcess::query_activities_cursor().
 *     Returns the user's activities with activity_id > after_activity_id in activity_id order,
 *     `limit` defaults to and is capped at CURSOR_MAX_LIMIT. Other paging parameters are ignored.
 */
class Paging {
    const SYSTEM_TOKEN = -1;
    const CURSOR_MAX_LIMIT = 100;

    /** @var int|null sync cursor: only activities with activity_id > after_activity_id */
    public $after_activity_id = null;
    /** @var int|null highest activity_id covered by the answer, reported in paging */
    public $max_activity_id = null;
    /** @var bool|null cursor mode: more rows exist after max_activity_id */
    public $more = null;

    function __construct( $getparams, $token_id, $sql ){
        $this->sql = $sql;
        $this->token_id = $token_id;

        if( isset( $getparams['start'] ) ){
            $this->start = intval( $getparams['start']);
        }

        if( isset( $getparams['from_activity_id' ] ) ){
            $this->from_activity_id = intval( $getparams['from_activity_id'] );
        }

        if( isset( $getparams['to_activity_id' ] ) ){
            $this->to_activity_id = intval( $getparams['to_activity_id'] );
            if( isset( $this->from_activity_id ) ){
                $this->limit = ($this->to_activity_id - $this->from_activity_id);
            }
        }

        if( isset( $getparams['activity_id'] ) ){
            $this->activity_id = intval( $getparams['activity_id'] );
        }

        if( isset( $getparams['file_id'] ) ){
            $this->file_id = intval( $getparams['file_id'] );
        }

        if( isset( $getparams['limit'] ) ){
            $this->limit = intval($getparams['limit']);
        }else{
            if( isset( $getparams['summaryStartTimeInSeconds'] ) && isset( $getparams['summaryEndTimeInSeconds'] ) ){
                $this->summary_start_time_in_seconds = intval($getparams['summaryStartTimeInSeconds']); 
                $this->summary_end_time_in_seconds = intval($getparams['summaryEndTimeInSeconds']); 
            }else{
                $this->limit = 1;
            }
        }

        if( isset( $getparams['summary_id'] ) ){
            $this->summary_id = intval( $getparams['summary_id'] );
        }

        if( isset( $getparams['after_activity_id'] ) ){
            $this->after_activity_id = max( 0, intval( $getparams['after_activity_id'] ) );
            $limit = isset( $getparams['limit'] ) ? intval( $getparams['limit'] ) : 0;
            $this->limit = ( $limit >= 1 && $limit <= Paging::CURSOR_MAX_LIMIT ) ? $limit : Paging::CURSOR_MAX_LIMIT;
        }

        if( $token_id != Paging::SYSTEM_TOKEN ){
            $token = $this->sql->query_first_row( "SELECT cs_user_id FROM tokens WHERE token_id = $token_id" );

            if( isset( $token['cs_user_id' ] ) ){
                $this->cs_user_id = intval($token['cs_user_id']);
            }else{
                $this->cs_user_id = 0; // invalid user
            }
        }
    }

    function activities_where(){
        $conditions = array();

        if( isset( $this->cs_user_id ) && $this->token_id != Paging::SYSTEM_TOKEN ){
            array_push( $conditions, sprintf( 'activities.cs_user_id = %d', $this->cs_user_id ) );
        }
        
        if( isset( $this->activity_id ) ){
            array_push( $conditions, sprintf( 'activities.activity_id = %d', $this->activity_id ) );
        }else if( isset( $this->from_activity_id ) ){
            array_push( $conditions, sprintf( 'activities.activity_id >= %d', $this->from_activity_id ) );
        }else if( isset( $this->summary_start_time_in_seconds ) && isset( $this->summary_end_time_in_seconds ) ){
            array_push( $conditions, sprintf( 'activities.startTimeInSeconds >= %d AND activities.startTimeInSeconds < %d',
                            $this->summary_start_time_in_seconds,
                            $this->summary_end_time_in_seconds
            ) );
        }else if( isset( $this->summary_id ) ){
            array_push( $conditions, sprintf( "summaryId = '%d'", $this->summary_id ) );
        }
        return implode( ' AND ', $conditions );
    }


    function cursor_mode(){
        return isset( $this->after_activity_id );
    }

    /**
     * Highest activity_id of the user, all rows (NULL json included), 0 if none.
     * Reported as paging.max_activity_id on non cursor calls, so the app can seed its cursor.
     */
    function user_max_activity_id(){
        if( ! isset( $this->cs_user_id ) || $this->token_id == Paging::SYSTEM_TOKEN ){
            return null;
        }
        $row = $this->sql->query_first_row( sprintf( 'SELECT MAX(activity_id) AS max_id FROM activities WHERE cs_user_id = %d', $this->cs_user_id ) );
        return isset( $row['max_id'] ) ? intval( $row['max_id'] ) : 0;
    }

    function activities_only_one(){
        return $this->limit ==1 || ( !isset( $this->summary_start_time_in_seconds ) );
    }
    
    function activities_paging(){
        if( isset( $this->start ) ){
            return sprintf( 'LIMIT %d OFFSET %d', $this->limit, $this->start );
        }else if( isset( $this->limit ) ){
            return sprintf( 'LIMIT %d', $this->limit );
        }else{
            return '';
        }
    }
    
    function filename_identifier(){
        if( isset( $this->activity_id ) ){
            return sprintf( '%d', $this->activity_id );
        }else if( isset( $this->from_activity_id ) ){
               return sprintf( '%d', $this->from_activity_id );
        }else if( isset( $this->summary_start_time_in_seconds ) && isset( $this->summary_end_time_in_seconds ) ){
            return sprintf( '%d_%d_%d',
                            $this->cs_user_id,
                            $this->summary_start_time_in_seconds,
                            $this->summary_end_time_in_seconds-$this->summary_start_time_in_seconds
            );
        }else if( isset( $this->summary_id ) ){
            return sprintf( "%d", $this->summary_id );
        }else{
            return sprintf( '%d', $this->cs_user_id );
        }
    }

    function activities_total_count(){
        if( ! isset( $this->activities_total_count ) ){
            if( isset( $this->cs_user_id ) && $this->cs_user_id != Paging::SYSTEM_TOKEN ){
                $query = sprintf( 'SELECT COUNT(json) FROM activities WHERE cs_user_id = %d', $this->cs_user_id );
            }else{
                $query = sprintf( 'SELECT COUNT(json) FROM activities' );
            }
            $count = $this->sql->query_first_row( $query );
            if( isset($count['COUNT(json)']) ){
                $this->activities_total_count = intval( $count['COUNT(json)'] );
            }else{
                $this->activities_total_count = 0;
            }
        }
        return $this->activities_total_count;
    }

    function json(){
        $count = $this->activities_total_count();
        if( $this->cursor_mode() ){
            return array( 'total' => $count,
                          'after_activity_id' => $this->after_activity_id,
                          'limit' => $this->limit,
                          'max_activity_id' => $this->max_activity_id ?? $this->after_activity_id,
                          'more' => (bool)$this->more );
        }
        $rv = $this->json_offset();
        $max_activity_id = $this->max_activity_id ?? $this->user_max_activity_id();
        if( isset( $max_activity_id ) ){
            // lets the app detect a server with the sync cursor and seed it
            $rv['max_activity_id'] = $max_activity_id;
        }
        return $rv;
    }

    function json_offset(){
        $count = $this->activities_total_count();
        if( isset( $this->limit ) ){
            return array( 'total' => $count, 'start' => $this->start??0, 'limit' => $this->limit );
        }elseif( isset( $this->summary_end_time_in_seconds ) && isset( $this->summary_start_time_in_seconds ) ){
            return array( 'total' => $count, 'summaryStartTimeInSeconds' => $this->summary_start_time_in_seconds, 'summaryEndTimeInSeconds' => $this->summary_end_time_in_seconds );
        }else{
            return array( 'total' => $count );
        }
    }
                              
    function direct_file_query(){
        return isset( $this->file_id );
    }

    function summary_file_query() {
        return isset( $this->summary_id );
    }
    
    function file_where(){
        if( isset( $this->summary_id ) ){
            return sprintf("summaryId = '%d'", $this->summary_id );
        }
        return sprintf('file_id = %d', $this->file_id );
    }

    /**
     *  For a user's request: the SQL condition restricting rows to that user, as
     *  ` AND <column> = <cs_user_id>`. Empty for the system token, which may read anything.
     *  Rows are never stored with cs_user_id 0: one without a known user has NULL.
     */
    function owner_condition( $column ){
        if( $this->token_id == Paging::SYSTEM_TOKEN ){
            return '';
        }
        return sprintf( ' AND %s = %d', $column, $this->cs_user_id ?? 0 );
    }

    function file_paging() {
        return sprintf( 'LIMIT %d', $this->limit );
    }

    
}

class GarminProcess {
    var $debug = false;

    /**
     *  Garmin userId of the synthetic account used by smoke_test.php (created by
     *  smoke_account.php, no Garmin behind it). Scripts that disconnect users or delete their
     *  data must skip it: see smoke_exclusion_sql().
     */
    const SMOKE_USER_ID = 'cs-smoke-test';

    /** SQL condition excluding the smoke account, for a column holding the Garmin userId */
    static function smoke_exclusion_sql( $column ){
        return sprintf( "COALESCE(%s, '') <> '%s'", $column, self::SMOKE_USER_ID );
    }
    
    function __construct() {
        $this->use_queue = true;
        $this->start_ts = microtime(true);
        $this->sql = new garmin_sql();
        $this->sql->start_ts = $this->start_ts;
        $this->sql->verbose = false;
        $this->verbose = false;
        $this->status = new StatusCollector();

        include( 'config.php' );
        $this->api_config = $api_config;

        // Initialize Auth handler
        $this->auth = new Auth($this->sql, $this->api_config);
        $this->auth->set_status($this->status);

        // Garmin OAuth 2.0 credentials (inactive until a user has some)
        $this->oauth2 = new GarminOAuth2($this->sql, $this->api_config);
        $this->auth->set_oauth2($this->oauth2);

        // Queries and traces go to the output: from the environment only, never from a request
        if( intval(getenv('ROZNET_VERBOSE'))==1){
            $this->set_verbose( true );
        }
        if( intval(getenv('ROZNET_DEBUG'))==1){
            $this->debug = true;
            $this->sql->debug = true;
        }
    }

    /**
     *  'queue_autostart' (default true): when a task is added, also start missing queue
     *  workers from this process. Set to false where a dedicated process owns the
     *  workers (the Docker worker container), so web requests only add tasks.
     */
    function queue_autostart(){
        return ! isset( $this->api_config['queue_autostart'] ) || $this->api_config['queue_autostart'];
    }

    /**
     *  'sandbox' (default false): for environments running on a copy of real data.
     *  Skips side effects outside the box: push notifications, weather queries,
     *  S3 writes and deletes (S3 reads still work).
     */
    function sandbox(){
        return isset( $this->api_config['sandbox'] ) && $this->api_config['sandbox'];
    }

    function set_verbose($verbose){
        $this->verbose = $verbose;
        $this->auth->set_verbose($verbose);
        if( isset( $this->oauth2 ) ){
            $this->oauth2->set_verbose($verbose);
        }
        $this->sql->verbose = $verbose;
        $this->status->verbose = $verbose;
    }

    function log(){
        if( !isset( $this->start_ts ) ){
            $this->start_ts = microtime(true);
        }
        
        $args = func_get_args();
        $tag = array_shift( $args );
        $fmt = array_shift( $args );

        // No arguments: $fmt is the message itself; a '%' in it makes vsprintf throw on PHP 8
        $msg = count( $args ) > 0 ? vsprintf( $fmt, $args ) : $fmt;
        if( isset( $this->sql ) ){
            $msg = $this->sql->redact( $msg );
        }
        if( $this->debug ){
            $bt = debug_backtrace(false);
            foreach( $bt as $frame ){
                printf( '  %s[%s] %s.%s'.PHP_EOL, $frame['file'], $frame['line'], $frame['class'] ?? '', $frame['function'] );
            }
        }
            
        printf( "%s:%.3f: %s".PHP_EOL, $tag, microtime(true)-$this->start_ts, $msg );
    }
    
    // Reset Database schema from scratch 
    function reset_schema() {
        // For development database only
        if( $this->sql->table_exists( 'dev' ) ){
            $tables = array(
                // ensure_schema tables
                'usage', 'users', 'users_usage', 'tokens',
                'cache_activities', 'cache_activities_map',
                'cache_fitfiles', 'cache_fitfiles_map',
                'activities', 'weather', 'fitsession', 'fitfiles', 'activity_metrics', 'activity_efforts', 'activity_tracks',
                'assets', 'assets_s3', 'garmin_oauth2', 'schema',
                'health_settings', 'health_summaries', 'health_daily',
                'mcp_pairings', 'mcp_logins', 'mcp_connections', 'mcp_tokens', 'mcp_history', 'efforts_history', 'user_deletions',
                // dynamic tables
                'notifications', 'notifications_devices', 'notifications_activities',
                'users_active', 'backfills',
                // error tables
                'error_cache_activities', 'error_cache_fitfiles', 'error_users', 'error_garmin_oauth2', 'error_backfills', 'error_health'
            );
            foreach( $tables as $table ){
                $this->sql->execute_query( "DROP TABLE IF EXISTS `$table`" );
            }
            return true;
        }else{
            return false;
        }
    }

    /**
     *    This function will ensure that the script is called from the command line
     */
    function ensure_commandline($argv, $min_args = 0){
        if( ! isset( $argv[$min_args] ) || count( $argv ) < $min_args || isset( $_SERVER['HTTP_HOST'] ) || isset( $_SERVER['REQUEST_METHOD'] ) ){
            header('HTTP/1.1 403 Forbidden');
            die;
        }
        if( $this->verbose ){
            $this->log( 'STARTING','%s', implode( ' ', $argv ) );
        }
        return true;
    }

    /**
     */
    function ensure_schema() {
        $schema_version = 23;
        $schema = array(
            "usage" => array(
                'usage_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'cs_user_id' => 'BIGINT(20) UNSIGNED',
                'status' => 'INT UNSIGNED',
                'REQUEST_URI' => 'VARCHAR(256)',
                'SCRIPT_NAME' => 'VARCHAR(256)',
            ),
            "users" => array(
                'cs_user_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'userId' => 'VARCHAR(128)',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'created_ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'
            ),
            "users_usage" => array(
                'cs_user_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'days' => 'BIGINT(20) UNSIGNED',
                'last_ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'first_ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'
            ),
            "tokens" => array(
                'token_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'cs_user_id' => 'BIGINT(20) UNSIGNED',
                'userAccessToken' => 'VARCHAR(128)',
                'userId' => 'VARCHAR(128)',
                'userAccessTokenSecret' => 'VARCHAR(128)',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'created_ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
                // OAuth 2.0 logins: SHA-256 of the server_token the app sends as Bearer (v9)
                'server_token_hash' => 'CHAR(64)',
                // When this OAuth 1.0 token was exchanged for OAuth 2.0 (v10, exchange_oauth2_tokens.php)
                'oauth2_exchanged_ts' => 'DATETIME',
            ),
            // Garmin OAuth 2.0 credentials, one row per Garmin user (v9, see lib/GarminOAuth2.php)
            "garmin_oauth2" => array(
                'userId' => 'VARCHAR(128) PRIMARY KEY',
                'access_token' => 'TEXT',
                'refresh_token' => 'TEXT',
                'access_expires_ts' => 'BIGINT(20) UNSIGNED',
                'refresh_expires_ts' => 'BIGINT(20) UNSIGNED',
                'scope' => 'TEXT',
                'permissions' => 'TEXT',
                'source' => 'VARCHAR(16)',
                'refresh_failures' => 'INT UNSIGNED DEFAULT 0',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'created_ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
            ),
            "cache_activities" => array(
                'cache_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'started_ts' => 'DATETIME',
                'processed_ts' => 'DATETIME',
                'json'=>'MEDIUMTEXT'
            ),
            "cache_activities_map" => array(
                'activity_id' => 'BIGINT(20) UNSIGNED PRIMARY KEY',
                'cache_id' => 'BIGINT(20) UNSIGNED',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
            ),
            "cache_fitfiles" => array(
                'cache_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'started_ts' => 'DATETIME',
                'processed_ts' => 'DATETIME',
                'json'=>'MEDIUMTEXT'
            ),
            "cache_fitfiles_map" => array(
                'file_id' => 'BIGINT(20) UNSIGNED PRIMARY KEY',
                'cache_id' => 'BIGINT(20) UNSIGNED',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
            ),
            "activities" =>  array(
                'activity_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'cs_user_id' => 'BIGINT(20) UNSIGNED',
                'file_id' => 'BIGINT(20) UNSIGNED',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'json' => 'TEXT',
                'startTimeInSeconds' => 'BIGINT(20) UNSIGNED',
                'userId' => 'VARCHAR(128)',
                'userAccessToken' => 'VARCHAR(128)',
                'summaryId' => 'VARCHAR(128)',
                'created_ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
                'parent_activity_id' => 'BIGINT(20) UNSIGNED'
            ),
            "weather" =>  array(
                'file_id' => 'BIGINT(20) UNSIGNED PRIMARY KEY',
                'cs_user_id' => 'BIGINT(20) UNSIGNED',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'json' => 'TEXT',
            ),
            "fitsession" =>  array(
                'file_id' => 'BIGINT(20) UNSIGNED PRIMARY KEY',
                'cs_user_id' => 'BIGINT(20) UNSIGNED',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'json' => 'TEXT',
            ),
            "fitfiles" => array(
                'file_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'activity_id' => 'BIGINT(20) UNSIGNED',
                'asset_id' => 'BIGINT(20) UNSIGNED',
                'cs_user_id' => 'BIGINT(20) UNSIGNED',
                'fileType' => 'VARCHAR(16)',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'userId' => 'VARCHAR(128)',
                'userAccessToken' => 'VARCHAR(128)',
                'callbackURL' => 'TEXT',
                'startTimeInSeconds' => 'BIGINT(20) UNSIGNED',
                'summaryId' => 'VARCHAR(128)',
                'created_ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'
            ),
            'assets' => array(
                'asset_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'file_id' => 'BIGINT(20) UNSIGNED',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'tablename' => 'VARCHAR(128)',
                'filename' => 'VARCHAR(32)',
                'path' => 'VARCHAR(128)',
                'data' => 'MEDIUMBLOB',
                'created_ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'
            ),
            'assets_s3' => array(
                'asset_id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'file_id' => 'BIGINT(20) UNSIGNED',
                'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                'tablename' => 'VARCHAR(128)',
                'filename' => 'VARCHAR(32)',
                'path' => 'VARCHAR(128)',
                'data' => 'MEDIUMBLOB',
                'created_ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'
            ),
            // Only the columns added after create_notification_table (v11): APNs environment
            // ('sandbox' | 'production', NULL = production) and units of the push text ('metric' | 'imperial')
            'notifications_devices' => array(
                'environment' => 'VARCHAR(16)',
                'units' => 'VARCHAR(16)',
            ),
            // One row per session of a FIT file, for stats over time (v13, lib/ActivityMetrics.php)
            'activity_metrics' => ActivityMetrics::COLUMNS,
            // Best efforts, one row per session and metric, for every user (v19, lib/ActivityEfforts.php)
            'activity_efforts' => ActivityEfforts::COLUMNS,
            // A light track per session, only for users who connected a client (v20, lib/ActivityTracks.php)
            'activity_tracks' => ActivityTracks::COLUMNS,
            // Garmin health data (v14, lib/Health.php, lib/HealthSummary.php): the per-user flag,
            // Garmin's records (latest version only) and one row per user and day
            'health_settings' => Health::SETTINGS_COLUMNS,
            'health_summaries' => HealthSummary::SUMMARY_COLUMNS,
            'health_daily' => HealthSummary::daily_columns(),
            // Sign-in to the MCP service (v15, lib/McpPairing.php, mcp_server/)
            'mcp_pairings' => McpPairing::PAIRING_COLUMNS,
            'mcp_logins' => McpPairing::LOGIN_COLUMNS,
            'mcp_connections' => McpPairing::CONNECTION_COLUMNS,
            'mcp_tokens' => McpPairing::TOKEN_COLUMNS,
            // FIT history of the users who connected a client (v16, lib/McpHistory.php)
            'mcp_history' => McpHistory::COLUMNS,
            // The best efforts of a user for the app: who asked, how far the job is (v21, lib/EffortsHistory.php)
            'efforts_history' => EffortsHistory::COLUMNS,
            // Users who asked in the app to be deleted, until it's done (v23, lib/AccountDeletion.php)
            'user_deletions' => AccountDeletion::COLUMNS,
        );
        // Composite keys, set when the table is created
        $keys = array(
            'activity_metrics' => ActivityMetrics::KEYS,
            'activity_efforts' => ActivityEfforts::KEYS,
            'activity_tracks' => ActivityTracks::KEYS,
            'health_settings' => Health::SETTINGS_KEYS,
            'health_summaries' => HealthSummary::SUMMARY_KEYS,
            'health_daily' => HealthSummary::DAILY_KEYS,
            'mcp_pairings' => McpPairing::PAIRING_KEYS,
            'mcp_logins' => McpPairing::LOGIN_KEYS,
            'mcp_connections' => McpPairing::CONNECTION_KEYS,
            'mcp_tokens' => McpPairing::TOKEN_KEYS,
            'efforts_history' => EffortsHistory::KEYS,
            'user_deletions' => AccountDeletion::KEYS,
        );
        $create = false;
        if( ! $this->sql->table_exists('schema') ){
            $create = true;
            $this->sql->create_or_alter('schema', array( 'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP', 'version' => 'BIGINT(20) UNSIGNED' ) );
        }else{
            $r = $this->sql->query_first_row('SELECT MAX(version) AS v FROM `schema`' );
            if( $r['v'] < $schema_version ){
                $create = true;
            }
        }

        if( $create ){
            // creates the notification tables with their keys, the loop below only adds columns
            $this->create_notification_table();
            // Garmin backfill windows (v12, lib/Backfill.php)
            Backfill::create_table( $this->sql );
            foreach( $schema as $table => $defs ){
                $this->sql->create_or_alter( $table, $defs, false, false, $keys[$table] ?? array() );
            }
            $this->sql->insert_or_update('schema', array( 'version' => $schema_version ) );
        }
    }

    function deregister_user(){
        $this->ensure_schema();
        
        $this->status->clear('users');
        
        $end_points_fields = array(
            'userId' => 'VARCHAR(1024)',
        );

        $rawdata = file_get_contents("php://input");
        if( ! $rawdata ){
            $this->status->error('Input from query appears empty' );
        }

        if( $this->status->success() ) {
            $data = json_decode($rawdata,true);
            if( ! $data ) {
                $this->status->error( 'Failed to decode json' );
            }
            foreach( $data as $summary_type => $infos){
                foreach( $infos as $info){
                    $where = NULL;
                    $userId = NULL;
                    $users = NULL;
                    if( isset( $info['userAccessToken'] ) ){
                        // OAuth 1.0: that token was disconnected. The user's other tokens stay valid.
                        $token = $this->validate_token( $info['userAccessToken'] );
                        if( $token ){
                            $where = "userAccessToken = '$token'";
                            // Their MCP connections stay with them, but not without them: they end when this
                            // was the last login, or when we don't know the token Garmin talks about. FOR UPDATE:
                            // another deregistration of the same user waits, and then sees what this one did
                            $id = isset( $info['userId'] ) ? $this->validate_token( $info['userId'] ) : '';
                            $users = "SELECT c.cs_user_id FROM (SELECT cs_user_id FROM tokens WHERE $where"
                                   . ( $id ? " UNION SELECT cs_user_id FROM users WHERE userId = '$id'" : '' ) . ") c"
                                   . " WHERE NOT EXISTS (SELECT 1 FROM tokens k WHERE k.$where)"
                                   . " OR NOT EXISTS (SELECT 1 FROM tokens o WHERE o.cs_user_id = c.cs_user_id AND NOT (o.userAccessToken <=> '$token')"
                                   . " AND (o.userAccessTokenSecret IS NOT NULL OR o.server_token_hash IS NOT NULL) FOR UPDATE)";
                        }
                    }else if( isset( $info['userId'] ) ){
                        // OAuth 2.0: only the userId is sent, so the whole Garmin user is disconnected.
                        $userId = $this->validate_token( $info['userId'] );
                        if( $userId ){
                            $where = "userId = '$userId'";
                        }
                    }
                    if( ! $where ){
                        $this->status->error( 'Deregistration without a valid userAccessToken or userId' );
                        continue;
                    }
                    if( $userId ){
                        // Also the Garmin OAuth 2.0 credentials, the app's server tokens and the MCP
                        // connections: all or nothing, so that Garmin's retry does it again
                        if( ! $this->oauth2->remove_user( $userId ) ){
                            $this->status->error( sprintf( 'Failed to remove credentials for userId %s', $userId ) );
                        }
                        continue;
                    }
                    $query = "UPDATE tokens SET userAccessTokenSecret = NULL WHERE $where";
                    if( ! $this->mcp()->sign_out( array( $query ), $users, 'deregistered' ) ){
                        $this->status->error( 'Failed to clear the login of a deregistered token' );
                    }
                }
            }
        }
        if( $this->status->hasError() ){
            $this->status->record( $this->sql, $rawdata );
        }
        return $this->status->success();
    }
    
    function register_user( $userAccessToken, $userAccessTokenSecret ){
        $this->ensure_schema();
        
        $this->status->clear('users');

        $values = array( 'userAccessToken' => $userAccessToken,
                         'userAccessTokenSecret' => $userAccessTokenSecret
        );

        // Kept with an error: who it was about, never the secret
        $for_record = array( 'userAccessToken' => substr( $userAccessToken, 0, 4 ).'...' );

        // A login we already have only changes once Garmin confirmed the token and secret sent
        $existing = $this->sql->query_first_row( sprintf( "SELECT userAccessTokenSecret FROM tokens WHERE userAccessToken = '%s'", $this->sql->escape( $userAccessToken ) ) );

        # Check the token is valid and we can get a user id from garmin
        $user = $this->get_url_data( $this->api_config['url_user_id'], $userAccessToken, $userAccessTokenSecret );
        if( $user ){
            $userjson = json_decode( $user, true );
            if( ! empty( $userjson['userId'] ) ){
                $userId = $userjson['userId'];
                $values['userId'] = $userId;
                
                // Not while the data of an account they deleted is still there (designs/user-deletion.md)
                list( $signed_in, $cs_user_id ) = $this->account_deletion()->sign_in( $userId,
                    function() use ( $userId, $values ){ return $this->store_login_oauth1( $userId, $values ); },
                    function() use ( $userId, $userAccessToken, $userAccessTokenSecret ){
                        $this->account_deletion()->add_oauth1_login( $userId, $userAccessToken, $userAccessTokenSecret );
                    } );
                if( $signed_in !== AccountDeletion::ALLOWED || ! $cs_user_id ){
                    if( $this->status->hasError() ){
                        $this->status->record( $this->sql, $for_record );
                    }
                    list( $http, $answer ) = self::login_not_allowed( $signed_in );
                    http_response_code( $http );
                    print( json_encode( $answer ) );
                    die;
                }
            }else{
                # Garmin answered without a userId: nothing is stored, the app has to log in again
                $this->status->error( "missing userId in response $user" );
                $this->status->record( $this->sql, $for_record );
                # If we didn't get a user id from garmin, just die as unauthorized
                # this will avoid people registering random token
                header('HTTP/1.1 401 Unauthorized error');
                die;
            }
        }else{
            $this->status->error( sprintf( 'failed to get url data for %s', substr( $userAccessToken, 0, 4 ).'...' ) );
            // Garmin can't be reached: a login we have is answered only to who already knows its secret,
            // and a new one is stored only once Garmin confirmed it
            if( !$existing || (string)$existing['userAccessTokenSecret'] === '' || ! hash_equals( $existing['userAccessTokenSecret'], $userAccessTokenSecret ) ){
                $this->status->record( $this->sql, $for_record );
                header('HTTP/1.1 401 Unauthorized error');
                die;
            }
        }

        $query = sprintf( "SELECT userAccessToken,userId,token_id,cs_user_id FROM tokens WHERE userAccessToken = '%s'", $this->sql->escape( $userAccessToken ) );

        $rv = $this->sql->query_first_row( $query );

        if( $this->status->hasError() ) {
            $this->status->record( $this->sql, $for_record );
        }
        
        return $rv;
    }

    /**
     *  Login with Garmin OAuth 2.0 (PKCE). The app did the authorization and sends the code;
     *  the server exchanges it with the client secret, which never leaves the server, and
     *  keeps Garmin's tokens. The app gets a token_id and a server_token for Bearer auth.
     *
     *  @return array [http status, response for the app]
     */
    function register_user_oauth2( $code, $code_verifier, $redirect_uri ){
        $this->ensure_schema();
        $this->status->clear('users');

        list( $status, $json, $body ) = $this->oauth2->exchange_authorization_code( $code, $code_verifier, $redirect_uri );
        if( $status != 200 || empty( $json['access_token'] ) ){
            $this->status->error( sprintf( 'oauth2 code exchange failed http=%d %s', $status, substr( (string)$body, 0, 200 ) ) );
            $this->status->record( $this->sql, array( 'redirect_uri' => $redirect_uri ) );
            return array( 401, array( 'error' => 'Garmin did not accept the authorization code' ) );
        }
        $access_token = $json['access_token'];

        list( $status, $body ) = $this->oauth2->get_with_access_token( $this->oauth2->url( 'url_oauth2_user_id' ), $access_token );
        $user = $status == 200 ? json_decode( $body, true ) : NULL;
        $userId = isset( $user['userId'] ) ? $this->validate_token( $user['userId'] ) : '';
        if( ! $userId ){
            $this->status->error( sprintf( 'oauth2 user id failed http=%d %s', $status, substr( (string)$body, 0, 200 ) ) );
            $this->status->record( $this->sql, array( 'step' => 'user_id' ) );
            return array( 502, array( 'error' => 'Could not get the Garmin user id' ) );
        }

        list( $status, $body ) = $this->oauth2->get_with_access_token( $this->oauth2->url( 'url_oauth2_user_permissions' ), $access_token );
        $permissions = GarminOAuth2::permissions_in( $status, $body );
        if( $permissions === NULL ){
            // Not fatal: the login works, we just can't tell the app about missing permissions
            $this->status->error( sprintf( 'oauth2 permissions failed http=%d', $status ) );
        }

        // Not while the data of an account they deleted is still there (designs/user-deletion.md)
        list( $signed_in, $login ) = $this->account_deletion()->sign_in( $userId,
            function() use ( $userId, $json, $permissions ){ return $this->store_login_oauth2( $userId, $json, $permissions ); },
            function() use ( $userId, $json, $permissions ){ $this->oauth2->store( $userId, $json, 'login', $permissions ); } );
        if( $signed_in !== AccountDeletion::ALLOWED ){
            return self::login_not_allowed( $signed_in );
        }
        if( ! $login ){
            $this->status->record( $this->sql, array( 'userId' => $userId ) );
            return array( 500, array( 'error' => 'Failed to register' ) );
        }
        list( $cs_user_id, $token_id, $server_token ) = $login;
        if( $this->status->hasError() ){
            $this->status->record( $this->sql, array( 'userId' => $userId ) );
        }

        // Here rather than at the first search, so the app knows right after the login if the
        // user's history is missing a permission; also restarts a backfill refused earlier
        // First counted as use of the app: files of inactive users aren't extracted, and the
        // backfill's can arrive before the first search
        $this->record_daily_use( $cs_user_id );
        $this->maybe_start_initial_backfill( $cs_user_id, true );
        $this->maybe_start_health_backfill( $cs_user_id );

        return array( 200, array(
            'token_id' => $token_id,
            'cs_user_id' => $cs_user_id,
            'userId' => $userId,
            'server_token' => $server_token,
            'permissions' => $permissions,
            // Unknown permissions: don't warn the user about something we couldn't check
            'activity_export' => $permissions === NULL || in_array( 'ACTIVITY_EXPORT', $permissions ),
        ) + $this->backfill_for_app( $cs_user_id ) + $this->health_for_app( $cs_user_id ) );
    }

    /**
     *  Store a new OAuth 2.0 login: Garmin's credentials, the user if new, and the app's token.
     *  @return array|null [cs_user_id, token_id, server_token], NULL with the reason in $this->status
     */
    private function store_login_oauth2( $userId, $json, $permissions ){
        if( ! $this->oauth2->store( $userId, $json, 'login', $permissions ) ){
            $this->status->error( 'failed to store oauth2 credentials: '.$this->oauth2->last_error );
            return NULL;
        }

        $prev = $this->sql->query_first_row( sprintf( "SELECT cs_user_id FROM users WHERE userId = '%s'", $this->sql->escape( $userId ) ) );
        if( $prev ){
            $cs_user_id = intval( $prev['cs_user_id'] );
        }else{
            $this->sql->insert_or_update( 'users', array( 'userId' => $userId ) );
            $cs_user_id = intval( $this->sql->insert_id() );
            $this->efforts_history()->new_user( $cs_user_id );
        }

        list( $server_token, $server_token_hash ) = Auth::new_server_token();
        $stmt = $this->sql->connection->prepare( 'INSERT INTO tokens (cs_user_id, userId, server_token_hash) VALUES (?, ?, ?)' );
        $token_id = 0;
        if( $stmt ){
            $stmt->bind_param( 'iss', $cs_user_id, $userId, $server_token_hash );
            if( $stmt->execute() ){
                $token_id = intval( $stmt->insert_id );
            }
            $stmt->close();
        }
        if( $cs_user_id <= 0 || $token_id <= 0 ){
            $this->status->error( sprintf( 'failed to save user %d / token %d: %s', $cs_user_id, $token_id, $this->sql->connection->error ) );
            return NULL;
        }
        return array( $cs_user_id, $token_id, $server_token );
    }

    /** What a login gets that AccountDeletion didn't let in: [http status, response]. Every app build shows a failed login */
    private static function login_not_allowed( $why ){
        header( 'Retry-After: 300' );
        return $why === AccountDeletion::REFUSED ? array( 409, array( 'error' => 'deletion_in_progress' ) )
                                                 : array( 503, array( 'error' => 'try again' ) );
    }

    /** Store an OAuth 1.0 login that Garmin has confirmed, and its user if new. @return int cs_user_id, 0 when the user could not be stored */
    private function store_login_oauth1( $userId, array $values ){
        $prev = $this->sql->query_first_row( sprintf( "SELECT cs_user_id FROM users WHERE userId = '%s'", $this->sql->escape( $userId ) ) );
        if( $prev ){
            $cs_user_id = $prev['cs_user_id'];
        }else{
            $cs_user_id = $this->sql->insert_or_update( 'users', array( 'userId' => $userId ) ) ? intval( $this->sql->insert_id() ) : 0;
            if( $cs_user_id <= 0 ){
                $this->status->error( 'failed to store a new user' );
                return 0;
            }
            $this->efforts_history()->new_user( $cs_user_id );
        }
        $values['cs_user_id'] = $cs_user_id;
        if( !$this->sql->insert_or_update( 'tokens', $values, array( 'userAccessToken' ) ) ){
            $this->status->error( sprintf( 'failed to get save data for %s', substr( $values['userAccessToken'], 0, 4 ).'...' ) );
        }
        return $cs_user_id;
    }

    /**
     *  The user logged out of the app: remove their consent at Garmin, as Garmin requires
     *  wherever a user would reasonably believe they're disconnecting, then their credentials.
     *  With OAuth 2.0 the grant is per Garmin user, so all of that user's rows are cleared;
     *  with OAuth 1.0 only this row's token.
     *
     *  Local credentials are cleared even if Garmin's call fails: the user asked to leave.
     *
     *  The user's MCP connections end first, and again with each login removed. If that fails
     *  nothing else is done, so the app can ask again: its login is what lets it.
     *
     *  @return array response for the app; with 'error' when our database failed (user_disconnect: 503)
     */
    function disconnect_user( $token_id ){
        $this->ensure_schema();
        $this->status->clear('users');

        $user = $this->user_info_for_token_id( $token_id );
        $userId = $user['userId'] ?? NULL;
        $cs_user_id = intval( $user['cs_user_id'] ?? 0 );
        if( ! $user || ! $this->mcp()->revoke_users( array( $cs_user_id ), 'logout' ) ){
            $this->status->error( 'disconnect: could not end the MCP connections, nothing changed' );
            $this->status->record( $this->sql, array( 'token_id' => intval( $token_id ) ) );
            return array( 'status' => 0, 'garmin' => 'none', 'garmin_http' => 0, 'error' => 'try again' );
        }
        $method = 'none';
        $http = 0;
        $removed = true;
        if( $userId && $this->oauth2->has_credentials( $userId ) ){
            $method = 'oauth2';
            list( $http, $body ) = $this->oauth2->delete_registration( $userId );
            $removed = $this->oauth2->remove_user( $userId, 'logout' );
        }else if( ! empty( $user['userAccessToken'] ) && ! empty( $user['userAccessTokenSecret'] ) && isset( $this->api_config['url_user_registration'] ) ){
            $method = 'oauth1';
            $url = $this->api_config['url_user_registration'];
            $header = $this->auth->authorization_header( $url, $user['userAccessToken'], $user['userAccessTokenSecret'], NULL, NULL, 'DELETE' );
            list( $http, $body ) = $this->oauth2->http( 'DELETE', $url, array( $header ) );
            $token = $this->sql->escape( $user['userAccessToken'] );
            $removed = $this->mcp()->sign_out( array( "UPDATE tokens SET userAccessTokenSecret = NULL, server_token_hash = NULL WHERE userAccessToken = '$token'" ),
                                               "SELECT cs_user_id FROM tokens WHERE userAccessToken = '$token'", 'logout' );
        }
        // Whatever happened above, this row can't be used any more
        $where = sprintf( 'token_id = %d', intval( $token_id ) );
        $removed = $this->mcp()->sign_out( array( "UPDATE tokens SET userAccessTokenSecret = NULL, server_token_hash = NULL WHERE $where" ),
                                           "SELECT cs_user_id FROM tokens WHERE $where", 'logout' ) && $removed;
        if( ! $removed ){
            $this->status->error( 'disconnect: could not remove the credentials' );
            $this->status->record( $this->sql, array( 'token_id' => intval( $token_id ), 'userId' => $userId ) );
            return array( 'status' => 0, 'garmin' => $method, 'garmin_http' => $http, 'error' => 'try again' );
        }

        $ok = $method == 'none' || ( $http >= 200 && $http < 300 );
        if( ! $ok ){
            $this->status->error( sprintf( 'Garmin deregistration failed (%s) http=%d %s', $method, $http, substr( (string)( $body ?? '' ), 0, 200 ) ) );
            $this->status->record( $this->sql, array( 'token_id' => intval( $token_id ), 'userId' => $userId ) );
        }
        return array( 'status' => $ok ? 1 : 0, 'garmin' => $method, 'garmin_http' => $http );
    }

    function user_info_for_token_id( $token_id ){
        $query = sprintf( "SELECT * FROM tokens WHERE token_id = %d", $token_id );

        $rv = $this->sql->query_first_row( $query );

        return $rv;
    }

    function create_active_users(){
        $this->log( 'INFO', 'Create active Users Table' );
        $query = "DROP TABLE IF EXISTS users_active";
        $this->sql->execute_query( $query );
        $query = "CREATE TABLE users_active (cs_user_id BIGINT(20) UNSIGNED PRIMARY KEY, cnt BIGINT(20) UNSIGNED, last_ts TIMESTAMP, first_ts TIMESTAMP)";
        $this->sql->execute_query( $query );
        $query = "INSERT INTO users_active SELECT cs_user_id,COUNT(*) AS cnt,MAX(ts) AS last_ts,MIN(ts) AS first_ts FROM `usage` GROUP BY cs_user_id ORDER BY last_ts DESC";
        $this->sql->execute_query( $query );
        $query = "SELECT * FROM users_active";
        $rv = $this->sql->query_as_array( $query );
        return $rv;
    }        
    
    /**
     *  Days without using the app after which cleanup_inactive_users.php and cleanup_orphan_s3.php delete a
     *  user's data and FIT files, unless run with another --days. Both must use the same number: each deletes
     *  files. 365 since 2026-12-30 (owner's decision), so that someone back within a year finds everything.
     */
    const INACTIVE_DATA_DAYS = 365;

    /**
     *  'active_user_days' (default 180, was 45 until 2026-11-29): a user who hasn't used the app
     *  for longer gets no FIT extraction (weather is a paid call) or push notifications. Their FIT
     *  files are still downloaded, as Garmin's links expire. Their data is
     *  deleted later, after INACTIVE_DATA_DAYS.
     */
    function active_user_days(){
        return max( 1, intval( $this->api_config['active_user_days'] ?? 180 ) );
    }

    function user_is_active( $cs_user_id ){
        $query = sprintf( "SELECT cs_user_id,last_ts FROM `users_usage` WHERE cs_user_id = %d LIMIT 1", $cs_user_id );
        $rv = $this->sql->query_first_row( $query );
        $threshold = time() - ( 24.0 * 3600.0 * $this->active_user_days() );
        if( $rv && isset( $rv['last_ts'] ) && strtotime( $rv['last_ts'] ) > $threshold ) {
            return( true );
        }
        if( $this->verbose ){
            if( isset( $rv['last_ts'] ) ){
                $this->log( 'WARNING', 'User %d inactive since %s', $cs_user_id, $rv['last_ts'] );
            }else{
                $this->log( 'WARNING', 'User %d inactive', $cs_user_id );
            }
        }
        return false;
    }
    
    function user_info( $userAccessToken ){
        $query = sprintf( "SELECT * FROM tokens WHERE userAccessToken = '%s'", $this->sql->escape( $userAccessToken ) );

        $rv = $this->sql->query_first_row( $query );

        return $rv;
    }

    /**
     *  Token row for a Garmin userId. Several rows can share one (one per login),
     *  so prefer a row linked to a user, then one still live, then the newest.
     */
    function user_info_for_garmin_user_id( $userId ){
        $query = sprintf( "SELECT * FROM tokens WHERE userId = '%s' ORDER BY cs_user_id IS NULL, (userAccessTokenSecret IS NULL AND server_token_hash IS NULL), token_id DESC LIMIT 1",
                          $this->sql->escape( $userId ) );

        return $this->sql->query_first_row( $query );
    }

    /**
     *  Token row for a Garmin notification: by userAccessToken when it has one,
     *  otherwise by userId, the only identifier sent after the OAuth 2.0 migration.
     */
    function user_info_for_notification( $row ){
        if( ! empty( $row['userAccessToken'] ) ){
            return $this->user_info( $row['userAccessToken'] );
        }
        if( ! empty( $row['userId'] ) ){
            return $this->user_info_for_garmin_user_id( $row['userId'] );
        }
        return NULL;
    }


    function cache_for_table($table){
        return sprintf( 'cache_%s', $table);
    }
    
    /**
     * Called from the garmin health API. 
     * It will save the output from the api call back and add to the queue
     * a command to process it later
     */
    /**
     *  Garmin's OAuth 2.0 spec says notifications carry the user id "in the header", while
     *  every example has `userId` in the body. Best guess: body (designs/oauth2-migration.md).
     *  If an entry has no `userId`, take it from a user id header if there is one, and record
     *  the request headers in error_<cachetable> either way, so the real format shows up.
     */
    function add_user_id_from_headers( $data, $cachetable ){
        if( ! is_array( $data ) ){
            return $data;
        }
        $missing = false;
        foreach( $data as $summary_type => $entries ){
            if( is_array( $entries ) ){
                foreach( $entries as $entry ){
                    if( is_array( $entry ) && empty( $entry['userId'] ) ){
                        $missing = true;
                    }
                }
            }
        }
        if( ! $missing ){
            return $data;
        }

        $headers = function_exists( 'apache_request_headers' ) ? apache_request_headers() : array();
        $userId = NULL;
        foreach( $headers as $name => $value ){
            // e.g. Garmin-User-Id, X-Garmin-UserId; not Garmin-Client-Id
            if( preg_match( '/user-?id$/i', $name ) && $this->validate_token( $value ) ){
                $userId = $value;
                break;
            }
        }
        if( $userId ){
            foreach( $data as $summary_type => $entries ){
                if( is_array( $entries ) ){
                    foreach( $entries as $i => $entry ){
                        if( is_array( $entry ) && empty( $entry['userId'] ) ){
                            $data[$summary_type][$i]['userId'] = $userId;
                        }
                    }
                }
            }
        }

        $status = new StatusCollector();
        $status->clear( $cachetable );
        $status->error( $userId ? 'notification without userId in the body, taken from a header' : 'notification without userId in the body or a header' );
        unset( $headers['Authorization'] );
        $status->record( $this->sql, array( 'headers' => $headers ) );
        return $data;
    }

    function save_to_cache($table){
        $success = false;
        $start_time = time();
        $last_insert = NULL;
        
        $this->ensure_schema();

        $cachetable = $this->cache_for_table($table);

        $this->status->clear($cachetable);

        $rawdata = file_get_contents("php://input");
        if( ! $rawdata ){
            $this->status->error('Input from query appears empty' );
        }

        if( $this->status->success() ) {
            $data = json_decode($rawdata,true);
            if( ! $data ) {
                $this->status->error( 'Failed to decode json' );
            }else{
                $data = $this->add_user_id_from_headers( $data, $cachetable );
                if( is_array( $data ) ){
                    $data = $this->account_deletion()->without_deleted_users( $data );
                    if( count( $data ) == 0 ){
                        // Only about users who deleted their account: received, and not kept
                        return true;
                    }
                }
                $query = sprintf( 'INSERT INTO %s (started_ts,json) VALUES (FROM_UNIXTIME(%d),?)', $cachetable, $start_time);

                $stmt = $this->sql->connection->prepare($query);
                if( $stmt ){
                    if( $this->verbose ){
                        $this->log( 'EXECUTE', $query );
                    }
                    $json = json_encode($data);
                    $stmt->bind_param('s', $json);
                    if (!$stmt->execute()) {
                        $this->status->error(  "Execute failed: (" . $stmt->errno . ") " . $stmt->error );
                        if( $this->verbose ){
                            $this->log( 'ERROR','%s [%s] ',  $stmt->error, $query);
                        }
                    }else{
                        $success = true;
                        $last_insert = $stmt->insert_id;
                    }
                    $stmt->close();
                }else{
                    $this->status->error(  "Execute failed: (" . $stmt->errno . ") " . $stmt->error );
                    if( $this->verbose ){
                        $this->log( 'ERROR', '%s [%s] ',  $stmt->error, $query);
                    }
                }
            }
        }
        if( $success && $last_insert ){
            $this->exec_activities_cmd( $table, $last_insert );
        }else{
            $this->status->record($this->sql,$rawdata);
        }
        return $success;
    }
    
    /**
     * Main process function for the API entry point call back from the 
     * garmin service
     *
     * if unique_keys null will use required, but sometimes
     * you wnat to exclude some keys from required to determine uniqueness
     * of the rows, for example skip callbackURL
     *
     *    table: the table for the cache information
     *    insert_id: the cache_id to process inside table
     *    required: an array of fields that from the cache info to save as a column in the database. In addition, userId and, if present, userAccessToken will always be saved
     *    unique_keys: the array of columns to use in insert or update to ensure only one entry per values in these columns
     */
    function process($table, $insert_id, $required, $unique_keys = NULL ) {
        $this->ensure_schema();
        
        $this->status->clear($table);

        $end_points_fields = array(
            'userId' => 'VARCHAR(1024)',
            'userAccessToken' => 'VARCHAR(512)',
        );
        $cachetable = $this->cache_for_table($table);
        $rawdata = $this->sql->query_first_row(sprintf('SELECT json FROM %s WHERE cache_id = %d', $cachetable, $insert_id));
        if( ! isset($rawdata['json'] ) ){
            $this->status->error('Input from query appears empty' );
        }

        if( $this->status->success() ) {
            $data = json_decode($rawdata['json'],true);
            if( ! $data ) {
                $this->status->error( 'Failed to decode json' );
            }
            if( $this->status->success() ){
                // Received before the user asked for the deletion of their account
                $data = $this->account_deletion()->without_deleted_users( $data );
                $command_ids = array();
                $notification_ids = array();
                foreach( $data as $summary_type => $activities){
                    foreach( $activities as $activity){
                        $row = array();
                        // First build the insert row data with the end_points_fields
                        foreach( $end_points_fields as $key => $value ){
                            if( array_key_exists( $key, $activity ) ){
                                $row[ $key ] = $activity[$key];
                            }else if( $key != 'userAccessToken' ){
                                // Garmin stops sending userAccessToken once a user has moved to OAuth 2.0
                                $this->status->error( sprintf( 'Missing end point field %s', $key ) );
                            }
                        }

                        // fileType names the stored file: only the types Garmin sends
                        // An unknown one skips that entry only, recorded in error_fitfiles
                        if( $table == 'fitfiles' && isset( $activity['fileType'] ) && ! in_array( strtolower( (string)$activity['fileType'] ), self::FILE_TYPES, true ) ){
                            $skipped = new StatusCollector();
                            $skipped->clear( $table );
                            $skipped->error( sprintf( 'Unknown fileType %s, entry skipped', substr( json_encode( $activity['fileType'] ), 0, 40 ) ) );
                            $skipped->record( $this->sql, array( 'summaryId' => $activity['summaryId'] ?? NULL, 'cache_id' => intval( $insert_id ) ) );
                            continue;
                        }

                        // Add to the row data all the required fields from the information from the cache
                        foreach( $required as $key ){
                            if( array_key_exists( $key, $activity ) ) {
                                $row[$key] = $activity[$key];
                            }else{
                                $this->status->error( sprintf( 'Missing required field %s', $key ) );
                            }
                        }

                        // if any fields not in required or end_points_fields save it as an extra json data for reference
                        $extra = array();
                        foreach( $activity as $key => $value ){
                            if( ! array_key_exists( $key, $required ) && ! array_key_exists( $key, $end_points_fields ) ){
                                $extra[$key] = $value;
                            }
                        }
                        
                        if( $table == 'activities' && $summary_type == 'manuallyUpdatedActivities' && $this->status->success() ){
                            $extra = $this->keep_recorded_fields( $extra, $row );
                        }

                        if( count( $extra ) > 0 ){
                            $row['json'] = json_encode( $extra ) ;
                        }

                        $callbackURL = false;
                        if( isset( $row['callbackURL'] ) ){
                            $callbackURL = true;
                        }

                        // Save the processed data in the database
                        if( $this->status->success() ){
                            if( ! $this->sql->insert_or_update($table, $row, ($unique_keys != NULL ? $unique_keys : $required) ) ) {
                                $this->status->error( sprintf( 'SQL error %s', $this->sql->lasterror ) );
                            }
                        }

                        // Now save a link between the data and the cache_id for reference later
                        if( $this->status->success() ){
                            $table_insertid = $this->sql->insert_id();
                            // only if new insert (>0) else it was an update and no need to save
                            if( $table_insertid > 0 ){
                                $cache_map_key = NULL;
                                if( $table == 'activities' ){
                                    $cache_map_key = 'activity_id';
                                    array_push( $notification_ids, $table_insertid );
                                }else if( $table == 'fitfiles' ){
                                    $cache_map_key = 'file_id';
                                }
                                if( $cache_map_key ){
                                    $cache_map_table = sprintf( '%s_map', $cachetable );
                                }
                                if( !$this->sql->insert_or_update( $cache_map_table, [ $cache_map_key => $table_insertid, 'cache_id' => $insert_id ] ) ){
                                    $this->status->error( sprintf( 'SQL error %s', $this->sql->lasterror ) );
                                }
                            }
                        }
                       

                        // If callback, record ids that will need to be process in new command
                        if( $this->status->success() ){
                            if( $callbackURL ) {
                                // If it has a callback URL, find out the file_id for matching summaryId so we can
                                // later start a command to get the data from the callback url
                                $found = $this->sql->query_first_row( sprintf( "SELECT file_id FROM `%s` WHERE summaryId = '%s'", $table, $this->sql->escape( $row['summaryId'] ) ) );
                                if( $found ){
                                    array_push( $command_ids, $found['file_id'] );
                                }
                            }
                        }
                        if( $this->status->success() ){
                            $this->maintenance_after_process($table, $row, $extra);
                        }
                    }
                    if( $command_ids ){
                        $this->exec_callback_cmd( $table, $command_ids );
                    }
                    if( $notification_ids ){
                        $this->exec_notification_cmd( $notification_ids );
                    }
                }
            }
        }
        $rv = $this->status->success();

        if( $this->status->hasError() ) {
            $this->status->record($this->sql,$rawdata);
        }else{
            $query = sprintf( 'UPDATE %s SET processed_ts = FROM_UNIXTIME(%d) WHERE cache_id = %d', $cachetable, time(), $insert_id );
            $this->sql->execute_query( $query );
        }
        return $rv;
    }

    /**
     *  After an edit in Garmin Connect (and, unasked, for most runs of some watches) Garmin sends
     *  the summary again as manuallyUpdatedActivities: complete, except that it never knows what
     *  recorded the activity. Keep that from the summary we have. Nothing else: a field missing
     *  from the update can be meant, like the run cadence of a run changed to a ride.
     */
    function keep_recorded_fields( array $update, array $row ){
        $stored = $this->sql->query_first_row( sprintf( "SELECT json FROM activities WHERE summaryId = '%s' AND userId = '%s' ORDER BY activity_id DESC LIMIT 1",
                                                        $this->sql->escape( $row['summaryId'] ), $this->sql->escape( $row['userId'] ) ) );
        $stored = json_decode( $stored['json'] ?? '', true );
        if( ! is_array( $stored ) ){
            return $update;
        }
        foreach( array( 'deviceName', 'steps', 'isWebUpload' ) as $key ){
            $missing = ! isset( $update[$key] ) || ( $key == 'deviceName' && $update[$key] === 'unknown' );
            if( $missing && isset( $stored[$key] ) ){
                $update[$key] = $stored[$key];
            }
        }
        return $update;
    }

    /**
     *  A queue for exec(), NULL if none is configured. Throws if its database can't be reached,
     *  where exec() would end the request.
     */
    function open_queue(){
        return $this->use_queue ? new Queue( NULL, true ) : NULL;
    }

    /**
     *  execute a command and log output in a file
     *  Based on the configuration this function will try to:
     *      - run the command in a queue, 
     *      - start new queues if non appear running
     *  If no queue configured it will run the command in the background (not recommended)
     *  $queue: from open_queue(), to add several tasks with one connection
     *  @return bool false if the task couldn't be added to the queue
     */
    function exec( $command, $logfile, $not_before_ts = NULL, $queue = NULL ){
        if( $this->use_queue ){
            $queue = $queue ?? new Queue();
            $added = $queue->add_task( $command, getcwd(), $not_before_ts );
            if( $this->verbose ){
                if( $not_before_ts ){
                    $this->log( 'QUEUE',  'Add task `%s` not before %s', $command, date( 'Y-m-d H:i:s', $not_before_ts ) );
                }else{
                    $this->log( 'QUEUE',  'Add task `%s`', $command );
                }
            }
            if( ! $this->queue_autostart() ){
                // Workers are owned by a separate process (worker container); only add the task.
            }else if( file_exists( '../queue/queuectl.php' ) ){
                $file_lock = sprintf( '%s/start_check_lock', $this->maintenance_writable_path('log') );
                if( ! file_exists( $file_lock ) || abs( time() - filemtime( $file_lock ) ) > 5 ){
                    $start_check_log = sprintf( '%s/start_check_queue.log', $this->maintenance_writable_path('log') );
                    if( $this->verbose ){
                        $this->log( 'QUEUE',  'Checking queue is started, last check %d secs ago. Log in %s', abs( time() - filemtime( $file_lock ) ), $start_check_log );
                    }
                    touch( $file_lock );
                    chmod( $file_lock, 0775 );
                    touch( $start_check_log );
                    chmod( $start_check_log, 0775 );
                    exec( sprintf( '(cd ../queue;php queuectl.php start) > %s &', $start_check_log ) );
                }else{
                    if( $this->verbose ){
                        $this->log( 'QUEUE',  'Start Skip: last start %d secs ago', abs( time() - filemtime( $file_lock ) ) );
                    }
                }
            }else{
                $this->log( 'ERROR',  'Start queue failed, ../queue/queuectl.ph not found in %s', getcwd() );
            }
            return (bool)$added;
        }else{
            if( $this->verbose ){
                $this->log( 'RUN', $command );
            }
            if( $not_before_ts && $not_before_ts > time() ){
                exec( sprintf( '(sleep %d; %s) > %s 2>&1 &', $not_before_ts - time(), $command, $logfile ) );
            }else{
                exec( sprintf( '%s > %s 2>&1 &', $command, $logfile ) );
            }
            return true;
        }
    }
    
    function exec_activities_cmd( $table, $last_insert_id ){
        $logpath = $this->maintenance_writable_path( 'log' );
        if( is_writable( $logpath ) ){
            $logfile = sprintf( '%s/process_%s_%d_%s.log', $logpath, $table, $last_insert_id, strftime( '%Y%m%d_%H%M%S',time() ) );
            $command = sprintf( 'php run%s.php %d', $table, $last_insert_id );
        }else{
            $logfile = '/dev/null';
            $command = sprintf( 'php run%s.php %d ', $table, $last_insert_id );
        }
        if( $this->verbose ){
            $this->log( 'EXEC', $command );
        }
        $this->exec( $command, $logfile );
    }

    /**
     *  run the callback command for a list of file ids. 
     *  this is called by the main process function to start
     *  all the callback for the ping received by the service
     * 
     *  command_ids are the id from for the table containing the url to callback(typically `file_id` in `fitfiles`)
     * 
     *  If the size of the requests are too large it will break it into severacl chunk and execute each on the queue
     */
    function exec_callback_cmd( $table, $command_ids, $cmd = 'php runcallback.php %s %s' ){
        if( count($command_ids) > 25 ){
            $chunks = array_chunk( $command_ids, 5 );
        }else{
            $chunks = array( $command_ids );
        }
        foreach( $chunks as $chunk ){
            $file_ids = implode( ' ', $chunk );

            $command = sprintf( $cmd, $table, $file_ids );
            if( is_writable( 'log' ) ){
                $logfile = str_replace( ' ', '_', sprintf( 'log/callback-%s-%s-%s', $table, substr($file_ids,0,10),substr( hash('sha1', $command ), 0, 8 ) ) );
            }else{
                $logfile = '/dev/null';
            }
            if( $this->verbose ){
                $this->log( 'EXEC',  $command );
            }
            $this->exec( $command, $logfile );
        }
    }

    /**
     *  New activities were inserted: push those whose FIT file is already in (it can arrive
     *  first), and schedule a fallback push for the others, in case their FIT never comes
     *  (manual activities). The usual push is sent by run_file_callback once the FIT is saved.
     */
    function exec_notification_cmd( $activity_ids ){
        if( isset( $this->api_config['apn_url'] ) ){
            $this->exec_callback_cmd( 'ready', $activity_ids, 'php ../notifications/activity.php %s %s' );
            $delay = 60 * intval( $this->api_config['notification_fallback_minutes'] ?? 10 );
            $not_before_ts = time() + $delay;
            foreach( array_chunk( $activity_ids, 25 ) as $chunk ){
                $this->exec( sprintf( 'php ../notifications/activity.php fallback %s', implode( ' ', array_map( 'intval', $chunk ) ) ), '/dev/null', $not_before_ts );
            }
        }else{
            if( $this->verbose ) {
                $this->log( 'INFO', 'Notification not setup, skipping' );
            }
        }
    }
    function authorization_header_for_token_id( $full_url, $token_id ){
        return $this->auth->authorization_header_for_token_id($full_url, $token_id);
    }

    function interpret_authorization_header( $header ){
        return $this->auth->interpret_authorization_header($header);
    }

    /**
     *   This function will check that the call has been authorised with the internal key
     *   of the server. This should be called to valid any system call or maintenance calls.
     */
    function authenticate_system_call(){
        return $this->auth->authenticate_system_call();
    }

    /**
     *   Will check that the token_id is consistent with the authorization
     *   header for the secret recorded in the database via oauth 1.0
     *   In case of inconsistency it will terminate with a 401 unauthorized error
     *
     *   This function should be called before any processing of data from the database
     *   is returned for protection of the user data
     */
    function authenticate_header($token_id){
        return $this->auth->authenticate_header($token_id, Paging::SYSTEM_TOKEN);
    }

    /**
     *   Compute the authorization header using the oauth 1.0 method
     *   nonce and timestamp can be specified to verify an existing signature
     *   otherwise they will be generated
     */
    function authorization_header( $full_url, $userAccessToken, $userAccessTokenSecret, $nonce = NULL, $timestamp = NULL){
        return $this->auth->authorization_header($full_url, $userAccessToken, $userAccessTokenSecret, $nonce, $timestamp);
    }

    /**
     *    Execute a curl query by adding a oauth 1.0 signature for the
     *    corresponding userAccessToken and tokenSecret
     */
    function get_url_data($url, $userAccessToken, $userAccessTokenSecret){
        return $this->auth->get_url_data($url, $userAccessToken, $userAccessTokenSecret);
    }

    /**
     *   This will validate that the token id exists. 
     *   It will return all the information on the token if exist with
     *   all secrets removed
     */
    function validate_user( $token_id ){
        $user = $this->user_info_for_token_id($token_id);
        unset( $user['userAccessTokenSecret'] );
        unset( $user['server_token_hash'] );

        return $user;
    }

    /**
     *   Validate input from the GET parameters for a database id
     *   It should be called for any parameter passed to an sql query as an id
     *   to protect injection attacks
     */
    function validate_input_id( $val ) : int {
        return intval($val);
    }
    
    /**
     *   Validate input from the GET parameters for a token
     *   It should be called for any parameter passed to an sql query as an token
     *   to protect injection attacks
     */
    function validate_token( $val ) : string {
        return filter_var( $val, FILTER_VALIDATE_REGEXP, array('options' => array( 'regexp' => '/^([-A-Za-z0-9]+)$/' ) ) );
    }

    /**
     *   Validate input from the GET parameters for a valid url
     *   It should be called for any parameter passed to an sql query as an url
     *   to protect injection attacks
     */
    function validate_url( $val ) : string {
        return filter_var( $val, FILTER_VALIDATE_URL );
    }

    /**
     *   Validate the data is a valid fit file by looking at
     *   expected bytes in header
     */
    function validate_fit_file( $data, $fileType ){
        if( $fileType == 'tcx' || $fileType == 'gpx' ){
            return( substr( $data, 0, 5 ) == '<?xml' );
        }
        if( strlen($data) < 13 ){
            return false;
        }
        $rv = unpack( 'c3', $data, 9 );
        // Equal to 'fit'
        return ( $rv[1] == 70 && $rv[2] == 73 && $rv[3] == 84 );
    }

    /**
     *  How many bytes a FIT file lacks compared with the size its header gives (header, data and
     *  2 bytes of CRC); 0 if it's complete. Files stored in 2018 and 2019 can have lost their
     *  backslash bytes (designs/storage.md, "Damaged FIT files"): fitjson finds no session in
     *  them, crashes, or runs until its timeout.
     */
    static function fit_missing_bytes( string $data ) : int {
        if( strlen( $data ) < 12 ){
            return 12 - strlen( $data );
        }
        $expected = ord( $data[0] ) + unpack( 'V', $data, 4 )[1] + 2;
        return max( 0, $expected - strlen( $data ) );
    }

    /**
     * Check that conditions are met to do extract of the fit file
     *   1. it is a FIT file
     *   2. some user never deregister but don't use the service anymore, so also check if the user is active
     * Any age: backfilled history needs its fitsession too (the MCP reads it). Only the weather
     * query in fit_extract keeps the 'ignore_fitextract_hours_threshold' limit, as it costs a
     * paid call per activity. Files older than 'ignore_activities_months_threshold' are only
     * downloaded for the initial backfill (file_callback_one), so others never get here.
     */
    function should_fit_extract( $file_id ){
        $query = sprintf( 'select file_id,cs_user_id,startTimeInSeconds,fileType FROM fitfiles WHERE file_id = %d', $file_id );
        $should = $this->sql->query_first_row( $query );
        if( isset( $should['fileType'] ) && strtolower( $should['fileType'] ) != 'fit' ){
            if( $this->verbose ){
                $this->log( 'INFO', "Skipping extract of non fit file %s", $should['fileType'] );
            }
            return false;
        }
        
        if( isset( $should['cs_user_id'] ) ){
            return $this->user_is_active( intval( $should['cs_user_id'] ) );
        }
        return false;
    }

    /**
     *  Parse FIT data with fitjson (github.com/roznet/FitFileParser, a static binary in the
     *  image at /usr/local/bin/fitjson; config 'fitjson_path' overrides it).
     *  Runs `fitjson activity --no-records -` (without that option for $with_records) with the data on stdin, no shell, under a timeout.
     *  $with_records: also ['records' => ['count' => n, 'columns' => [field => [a value per record]]]], several times the size.
     *  $with_efforts: also ['efforts' => ['version' => n, 'sessions' => [metric => ['points', 'joined']]]], the best efforts as
     *  fitjson calculates them, also without the records. Needs 2.4.0: an older one refuses the option, with exit code 1.
     *  Returns the decoded document (schema 1): ['messages' => ['session' => [...], ...], 'units' => ...].
     *  A file it couldn't fully decode also has 'incomplete' => 'truncated' or 'decode_error' (since 2.2.0), with exit code 0:
     *  a warning, as a wrong CRC after good data gives it too.
     *  Throws on any failure (binary missing, not a FIT file, timeout, bad JSON), with the exit code.
     */
    function fit_activity_summary( string $data, int $timeout_seconds = 60, bool $with_records = false, bool $with_efforts = false ){
        $binary = $this->api_config['fitjson_path'] ?? '/usr/local/bin/fitjson';
        $command = [ 'timeout', strval( $timeout_seconds ), $binary, 'activity', ...( $with_records ? [] : [ '--no-records' ] ), ...( $with_efforts ? [ '--efforts' ] : [] ), '-' ];
        $pipes = [];
        $proc = proc_open( $command, [ 0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'] ], $pipes );
        if( ! is_resource( $proc ) ){
            throw new \RuntimeException( "cannot start $binary", 127 );
        }
        // fitjson reads all of stdin before writing anything, so writing then reading can't deadlock
        fwrite( $pipes[0], $data );
        fclose( $pipes[0] );
        $output = stream_get_contents( $pipes[1] );
        $errors = stream_get_contents( $pipes[2] );
        fclose( $pipes[1] );
        fclose( $pipes[2] );
        $status = proc_close( $proc );
        if( $status != 0 ){
            throw new \RuntimeException( sprintf( 'fitjson exit %d: %s', $status, trim( $errors ) ), $status );
        }
        $doc = json_decode( $output, true );
        if( ! is_array( $doc ) || ( $doc['schema'] ?? null ) !== 1 ){
            throw new \RuntimeException( 'fitjson: unexpected output' );
        }
        return $doc;
    }

    /** Largest FIT file whose records are parsed at import. The largest seen has 3.7 MB; 2.8 MB take 50 MB of memory */
    const FIT_RECORDS_MAX_BYTES = 8000000;

    /**
     *  The document to import a file from: with its best efforts and its records, for moving_s, when that is safe.
     *  Running out of memory can't be caught and would lose the session too, so not for a huge file; and if parsing
     *  with them fails, the rest is still worth having: first without the best efforts, which are calculated and can fail
     *  on their own ('efforts_failed' then says why), then without the records. Throws like fit_activity_summary().
     */
    function fit_import_document( string $data ){
        if( strlen( $data ) <= self::FIT_RECORDS_MAX_BYTES ){
            try {
                return $this->fit_activity_summary( $data, 60, true, true );
            } catch( \RuntimeException $e ){
                $failed = $e;
            }
            try {
                if( $failed->getCode() != 124 ){ // a timeout: not another minute for the same
                    return $this->fit_activity_summary( $data, 60, true ) + array( 'efforts_failed' => $failed->getMessage() );
                }
            } catch( \RuntimeException $e ){
                // Again without the records, below: that failure is the one that counts
            }
        }
        return $this->fit_activity_summary( $data );
    }

    /**
     *  Save the activity_metrics rows of a FIT file, one per session (lib/ActivityMetrics.php).
     *  $doc is the `fitjson activity` document. $cs_user_id is looked up in fitfiles when NULL.
     *  Rows of sessions the file no longer has are removed, so running it again is safe.
     *  Returns the number of rows saved, or false on a database error.
     */
    function save_activity_metrics( $file_id, array $doc, $cs_user_id = NULL ){
        $file_id = intval( $file_id );
        if( $cs_user_id === NULL ){
            $user = $this->sql->query_first_row( sprintf( 'SELECT cs_user_id FROM fitfiles WHERE file_id = %d', $file_id ) );
            if( ! isset( $user['cs_user_id'] ) ){
                return 0;
            }
            $cs_user_id = $user['cs_user_id'];
        }
        $this->ensure_schema();

        $rows = ActivityMetrics::from_fit( $doc );
        $columns = array_values( array_diff( array_keys( ActivityMetrics::COLUMNS ), array( 'ts' ) ) );
        $updates = array_map( function( $c ){ return "`$c` = VALUES(`$c`)"; },
                              array_diff( $columns, array( 'file_id', 'session_index' ) ) );
        $query = sprintf( 'INSERT INTO `activity_metrics` (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
                          join( ',', array_map( function( $c ){ return "`$c`"; }, $columns ) ),
                          join( ',', array_fill( 0, count( $columns ), '?' ) ),
                          join( ',', $updates ) );
        $saved = 0;
        foreach( $rows as $row ){
            $row['file_id'] = $file_id;
            $row['cs_user_id'] = intval( $cs_user_id );
            // Bound as strings, NULL as NULL (insert_or_update would write '' and strict mode rejects it for DECIMAL)
            $values = array_map( function( $c ) use ( $row ){
                $v = $row[$c] ?? null;
                return $v === null ? null : strval( $v );
            }, $columns );
            $stmt = $this->sql->connection->prepare( $query );
            if( ! $stmt ){
                $this->log( 'ERROR', 'activity_metrics prepare failed for file %d: %s', $file_id, $this->sql->connection->error );
                return false;
            }
            $stmt->bind_param( str_repeat( 's', count( $values ) ), ...$values );
            if( ! $stmt->execute() ){
                $this->log( 'ERROR', 'activity_metrics save failed for file %d: %s', $file_id, $stmt->error );
                $stmt->close();
                return false;
            }
            $stmt->close();
            $saved += 1;
        }
        if( ! $this->sql->execute_query( sprintf( 'DELETE FROM `activity_metrics` WHERE file_id = %d AND session_index >= %d', $file_id, count( $rows ) ) ) ){
            $this->log( 'ERROR', 'activity_metrics cleanup failed for file %d: %s', $file_id, $this->sql->lasterror );
            return false;
        }
        return $saved;
    }

    /**
     *  Whether this user's tracks are kept, and best efforts of any age: they connected an AI client once, also when no
     *  connection is live now. A history that is `done` doesn't run again, so what arrives in between must have its rows.
     *  Everyone else has best efforts only: of every new file, and of the past they asked for in the app (EffortsHistory).
     *  @return bool|null NULL when the database can't say
     */
    function has_ai_client( $cs_user_id ){
        $res = $this->sql->connection->query( sprintf( 'SELECT 1 FROM mcp_history WHERE cs_user_id = %d', $cs_user_id ) );
        return $res ? $res->num_rows > 0 : NULL;
    }

    /** What is calculated from the records of a file: table => [its class, the column of its version, how many key columns, the part of the document it needs] */
    const FROM_RECORDS = array(
        'activity_efforts' => array( ActivityEfforts::class, 'efforts_version', 3, 'efforts' ),
        'activity_tracks' => array( ActivityTracks::class, 'tracks_version', 2, 'records' ),
    );

    /** The best efforts of a FIT file, one row per session and metric (lib/ActivityEfforts.php). See save_from_records() */
    function save_activity_efforts( $file_id, array $doc, $cs_user_id = NULL, $damaged = false ){
        return $this->save_from_records( 'activity_efforts', $file_id, $doc, $cs_user_id, $damaged );
    }

    /** The light track of a FIT file, one row per session (lib/ActivityTracks.php). See save_from_records() */
    function save_activity_tracks( $file_id, array $doc, $cs_user_id = NULL, $damaged = false ){
        return $this->save_from_records( 'activity_tracks', $file_id, $doc, $cs_user_id, $damaged );
    }

    /**
     *  Save the rows of a table of FROM_RECORDS for a FIT file. Best efforts are for every user. Tracks are GPS positions,
     *  so only for users with an AI client. $doc is the document that was just parsed: never parse a file for this alone.
     *  $damaged: bytes are missing, so what the records say can't be trusted. Then, and when the document came
     *  without its records or its best efforts, rows with NULL points say that nothing is known, and the file isn't tried
     *  again. They don't replace what an intact copy gave.
     *  When fitjson has another version of the best efforts than ActivityEfforts, nothing is saved: a mistake of the
     *  image, not of the file, so the file must be tried again.
     *  Never throws: import calls it last, and must keep the rest.
     *  @return int|false rows saved, or false on a database error or the wrong fitjson
     */
    private function save_from_records( $table, $file_id, array $doc, $cs_user_id, $damaged ){
        list( $class, , $keys, $needs ) = self::FROM_RECORDS[$table];
        $file_id = intval( $file_id );
        try {
            if( $cs_user_id === NULL ){
                $user = $this->sql->query_first_row( sprintf( 'SELECT cs_user_id FROM fitfiles WHERE file_id = %d', $file_id ) );
                $cs_user_id = $user['cs_user_id'] ?? NULL;
            }
            if( $cs_user_id === NULL ){
                return 0;
            }
            $keeps = $table !== 'activity_tracks' || $this->has_ai_client( $cs_user_id );
            if( $keeps === false ){
                return 0;
            }
            if( $keeps === NULL ){
                $this->log( 'ERROR', '%s not saved for file %d: %s', $table, $file_id, $this->sql->connection->error );
                return false;
            }
            if( $damaged ){
                unset( $doc[$needs] );
            }
            try {
                $rows = $class::from_fit( $doc );
                if( $needs == 'efforts' && isset( $doc['efforts_failed'] ) ){
                    $this->log( 'ERROR', '%s of file %d not calculated: %s', $table, $file_id, $doc['efforts_failed'] );
                }
            } catch( \UnexpectedValueException $e ){
                $this->log( 'ERROR', '%s not saved for file %d: %s', $table, $file_id, $e->getMessage() );
                return false;
            } catch( \Throwable $e ){
                $this->log( 'ERROR', '%s of file %d not calculated: %s', $table, $file_id, $e->getMessage() );
                unset( $doc[$needs] );
                $rows = $class::from_fit( $doc );
            }
            if( ! isset( $doc[$needs] ) && ( $this->is_current( $table, $file_id ) || $this->has_points( $table, $file_id ) ) ){
                return 0;
            }
            $db = $this->sql->connection;
            if( count( $rows ) ){
                // One statement: all the rows of a file or none
                $columns = array_values( array_diff( array_keys( $class::COLUMNS ), array( 'ts' ) ) );
                $binary = strpos( $class::COLUMNS['points'], 'BLOB' ) !== false;
                $values = array_map( function( $row ) use ( $columns, $db, $file_id, $cs_user_id, $binary ){
                    $row = array( 'file_id' => $file_id, 'cs_user_id' => intval( $cs_user_id ) ) + $row;
                    return '(' . join( ',', array_map( function( $c ) use ( $row, $db, $binary ){
                        $v = is_array( $row[$c] ) ? json_encode( $row[$c] ) : $row[$c];
                        if( $binary && $c == 'points' && $v !== null ){
                            return "X'" . bin2hex( $v ) . "'"; // not text: no character set to check
                        }
                        return $v === null ? 'NULL' : "'" . $db->real_escape_string( strval( $v ) ) . "'";
                    }, $columns ) ) . ')';
                }, $rows );
                $updates = array_map( function( $c ){ return "`$c` = VALUES(`$c`)"; }, array_slice( $columns, $keys ) );
                if( ! $db->query( sprintf( 'INSERT INTO %s (%s) VALUES %s ON DUPLICATE KEY UPDATE %s', $table, join( ',', $columns ), join( ',', $values ), join( ',', $updates ) ) ) ){
                    $this->log( 'ERROR', '%s save failed for file %d: %s', $table, $file_id, $db->error );
                    return false;
                }
            }
            if( ! $db->query( sprintf( 'DELETE FROM %s WHERE file_id = %d AND session_index >= %d', $table, $file_id, count( $doc['messages']['session'] ?? array() ) ) ) ){
                $this->log( 'ERROR', '%s cleanup failed for file %d: %s', $table, $file_id, $db->error );
                return false;
            }
            return count( $rows );
        } catch( \Throwable $e ){
            $this->log( 'ERROR', '%s not saved for file %d: %s', $table, $file_id, $e->getMessage() );
            return false;
        }
    }

    /** Whether an intact copy of the file gave rows, of any version */
    private function has_points( $table, $file_id ){
        return $this->sql->query_first_row( sprintf( 'SELECT 1 AS found FROM %s WHERE file_id = %d AND points IS NOT NULL LIMIT 1', $table, $file_id ) ) !== null;
    }

    private function has_efforts( $file_id ){
        return $this->sql->query_first_row( sprintf( 'SELECT 1 AS found FROM activity_efforts WHERE file_id = %d LIMIT 1', $file_id ) ) !== null;
    }

    /**
     *  The best efforts of a file got their activity, or another one: the app reads them by when they changed
     *  (EffortsApp), and it skipped them while they had none.
     */
    function efforts_were_linked( $file_id ){
        return $this->sql->connection->query( sprintf( 'UPDATE activity_efforts SET ts = CURRENT_TIMESTAMP WHERE file_id = %d', $file_id ) );
    }

    private function is_current( $table, $file_id ){
        list( $class, $version ) = self::FROM_RECORDS[$table];
        $row = $this->sql->query_first_row( sprintf( 'SELECT MIN(%s) AS v FROM %s WHERE file_id = %d', $version, $table, $file_id ) );
        return isset( $row['v'] ) && intval( $row['v'] ) >= $class::VERSION;
    }

    /**
     *  Whether a FIT file needs no reprocessing: activity_metrics has it at the current version and,
     *  $with_fitsession, its fitsession has fitjson's format. phpFITFileAnalysis wrote `sport` as a
     *  number there, fitjson as a name. $from_records: tables of FROM_RECORDS that must be up to date too, true for all.
     */
    function fit_file_is_current( $file_id, $with_fitsession, $from_records = array() ){
        $current = $this->sql->query_first_row( sprintf( 'SELECT MIN(metrics_version) AS v FROM activity_metrics WHERE file_id = %d', $file_id ) );
        if( ! isset( $current['v'] ) || intval( $current['v'] ) < ActivityMetrics::VERSION ){
            return false;
        }
        foreach( $from_records === true ? array_keys( self::FROM_RECORDS ) : ( $from_records ?: array() ) as $table ){
            if( ! $this->is_current( $table, $file_id ) ){
                return false;
            }
        }
        if( ! $with_fitsession ){
            return true;
        }
        $row = $this->sql->query_first_row( sprintf( 'SELECT json FROM fitsession WHERE file_id = %d', $file_id ) );
        $session = $row ? json_decode( $row['json'], true ) : NULL;
        return is_array( $session ) && ! is_numeric( $session['sport'] ?? NULL );
    }

    /**
     *  Fill activity_metrics from a FIT file already stored, and, $with_fitsession, rewrite its fitsession in fitjson's
     *  format. Never fetches weather. For reprocess_activity_metrics.php, McpHistory, HistoryImport and EffortsHistory.
     *  $efforts says whose best efforts are calculated:
     *      'kept'  of a user with an AI client, with the track, and of a file that has them already. Not the past of
     *              somebody who didn't ask
     *      'new'   the same, and of anybody: the file is new to the server
     *      'app'   of anybody, never the track, and the file isn't left in the S3 cache (EffortsHistory)
     *  @return array status, rows, sport, message. status: 'parsed', 'no_session', 'no_data',
     *          'damaged' (shorter than its header says: never parsed), 'unreadable' (fitjson can't
     *          read it), or 'errors' (the database refused a write, or
     *          fitjson has another version of the best efforts): to try again
     */
    function reprocess_fit_file( $file_id, $with_fitsession, $sleep_ms = 0, $efforts = 'kept' ){
        $rv = array( 'status' => 'no_data', 'rows' => 0, 'sport' => NULL, 'message' => 'no data' );
        $file = $this->sql->query_first_row( sprintf(
            'SELECT f.file_id, f.cs_user_id, f.fileType, a.path, a.data FROM fitfiles f JOIN assets a ON a.asset_id = f.asset_id WHERE f.file_id = %d', $file_id ) );
        if( ! $file || ( isset( $file['fileType'] ) && strtolower( $file['fileType'] ) != 'fit' ) ){
            return array( 'message' => 'no FIT file' ) + $rv;
        }
        // Before the read, so files that turn out unreadable are paced too
        if( $sleep_ms > 0 ){
            usleep( $sleep_ms * 1000 );
        }
        $data = $this->data_from_asset_row( $file, $efforts != 'app' );
        if( ! $data || strlen( $data ) == 0 ){
            return $rv;
        }
        $missing = self::fit_missing_bytes( $data );
        if( $missing > 0 ){
            return array( 'status' => 'damaged', 'message' => sprintf( 'damaged, %d bytes missing', $missing ) ) + $rv;
        }
        try {
            $doc = $this->fit_import_document( $data );
        } catch( \Throwable $e ){
            return array( 'status' => 'unreadable', 'message' => $e->getMessage() ) + $rv;
        }
        $saved = $this->save_activity_metrics( $file_id, $doc, $file['cs_user_id'] );
        if( $saved === false ){
            return array( 'status' => 'errors', 'message' => 'database write failed' ) + $rv;
        }
        $sessions = $doc['messages']['session'] ?? array();
        if( $with_fitsession && count( $sessions ) > 0 ){
            $this->fit_extract( $file_id, array( 'session' => $sessions[0] ), false );
        }
        // Both, also when the first fails
        $kept = array();
        // When the database can't say, they are saved: never fewer than the user should have
        if( $efforts != 'kept' || $this->has_efforts( $file_id ) || $this->has_ai_client( $file['cs_user_id'] ) !== false ){
            $kept[] = $this->save_activity_efforts( $file_id, $doc, $file['cs_user_id'] );
        }
        if( $efforts != 'app' ){
            $kept[] = $this->save_activity_tracks( $file_id, $doc, $file['cs_user_id'] );
        }
        if( in_array( false, $kept, true ) ){
            return array( 'status' => 'errors', 'message' => 'write failed, or the wrong fitjson: see the log' ) + $rv;
        }
        return array( 'status' => $saved == 0 ? 'no_session' : 'parsed', 'rows' => $saved, 'sport' => $sessions[0]['sport'] ?? NULL, 'message' => '' );
    }

    /**
     *  Extract and save information from downloaded fit files
     *  if a weather source is configured (lib/Weather.php), try to download weather
     *  Note that if the updated activity is older than $max_hours,
     *  the weather won't be uploaded
     *  $with_weather false: only save the session, never query the weather (can be a paid call)
     *  Note2: fit_mesgs are passed in as php arrays and assume fit parsing was done before
     *         so that this library does not need to include the fit library.
     *         $fit_mesgs['session'] is one session as field => value: since 6 Dec 2026 the first
     *         session of `fitjson activity` (FIT units and names, see designs/health-mcp.md),
     *         before that phpFITFileAnalysis's data_mesgs.
     */
    function fit_extract( $file_id, $fit_mesgs, $with_weather = true ){
        // First see if we have correct file_id
        $query = sprintf( 'SELECT file_id,cs_user_id FROM fitfiles WHERE file_id = %d', $file_id );
        $user = $this->sql->query_first_row( $query );
        if( isset( $user['cs_user_id'] ) ){
            $cs_user_id = intval( $user['cs_user_id'] );

            $this->ensure_schema();
                
            // Can we get gps positions?
            if( $with_weather &&
                isset( $fit_mesgs['session']['start_position_lat'] ) &&
                isset( $fit_mesgs['session']['start_position_long'] ) &&
                isset( $fit_mesgs['session']['timestamp'] ) &&
                isset( $fit_mesgs['session']['start_time'] ) ){
                $lat = $fit_mesgs['session']['start_position_lat'] ;
                $lon = $fit_mesgs['session']['start_position_long'] ;
                $ts =  $fit_mesgs['session']['timestamp'];
                $st =  $fit_mesgs['session']['start_time'];

                // Weather only for activities newer than 'ignore_fitextract_hours_threshold' (5 days):
                // a backfill would otherwise send one paid query per activity of its history
                if( $this->sandbox() ){
                    if( $this->verbose ){
                        $this->log( 'SANDBOX', 'skipping weather query for file_id %s', $file_id );
                    }
                }else if( $lat != 0.0 && $lon != 0.0 &&
                    ! $this->ignore_time_threshold( intval($ts), 'ignore_fitextract_hours_threshold', NULL ) ) {
                    // Under 'visualCrossing' whatever the source: the only name every app build reads
                    $weather = ( new Weather( $this->api_config, array( $this, 'log' ) ) )->query( intval( $file_id ), floatval( $lat ), floatval( $lon ), intval( $st ) );
                    if( $weather &&
                        ! $this->sql->insert_or_update('weather', array('cs_user_id' => $cs_user_id, 'file_id' => $file_id, 'json' => json_encode( array( Weather::VISUAL_CROSSING => $weather ) )), array('file_id')) ){
                        $this->log( 'ERROR', 'weather not saved for file_id %d: %s', $file_id, $this->sql->lasterror );
                    }
                }
            }
            if( isset( $fit_mesgs['session'] ) ){
                $fitdata = json_encode($fit_mesgs['session'] );
                $this->sql->insert_or_update( 'fitsession', array( 'cs_user_id'=>$cs_user_id, 'file_id'=> $file_id,'json'=>$fitdata ), array( 'file_id' ) );
            }
        }
    }

    /**
     *  True if a stored visualCrossing value has at least one observation. For cleanup_weather.php:
     *  rows of the old history endpoint can be a single value with info "No data available"
     */
    function weather_visualCrossing_has_data( $visualCrossing ){
        if( isset( $visualCrossing['location']['values'] ) && is_array( $visualCrossing['location']['values'] ) ){
            foreach( $visualCrossing['location']['values'] as $value ){
                if( isset( $value['temp'] ) ){
                    return true;
                }
            }
        }
        return false;
    }

    /**
     *    This function is called in the background
     *    It will query the Garmin API for each file that needs to be downloaded
     *    and if necessary will extract information from the fit file
     *    will be called for table fitfiles, cbids will be file_id of the table (fitfiles)
     */
    /**
     *  The activities linked to these FIT files, from fitfiles.activity_id (set with
     *  activities.file_id when they are linked), by primary key. activities.file_id has no
     *  index: looking it up scanned the whole table, over a minute per FIT callback.
     */
    function activity_ids_for_files( array $file_ids ){
        $file_ids = array_filter( array_map( 'intval', $file_ids ) );
        if( count( $file_ids ) == 0 ){
            return array();
        }
        $query = sprintf( 'SELECT activity_id FROM fitfiles WHERE file_id IN (%s) AND activity_id IS NOT NULL', implode( ',', $file_ids ) );
        return array_map( function( $r ){ return intval( $r['activity_id'] ); }, $this->sql->query_as_array( $query ) );
    }

    function run_file_callback( string $table, array $cbids ){
        $this->ensure_schema();
        $saved = array();
        foreach( $cbids as $cbid ){
            $this->file_callback_one( $table, $cbid );
            if( $this->status->success() ){
                $saved[] = intval( $cbid );
            }
        }

        // The FIT file is in: the activity can now be opened in full, push it
        if( $table == 'fitfiles' && count( $saved ) > 0 && isset( $this->api_config['apn_url'] ) ){
            $activity_ids = $this->activity_ids_for_files( $saved );
            if( count( $activity_ids ) > 0 ){
                $this->notification_push_for_activities( $activity_ids, true );
            }
        }

        $command = sprintf( 'php runfitextract.php %s', implode(' ', $cbids ) );
        if( $this->verbose ){
            $this->log( 'EXEC', $command );
        }
        $retval = 0;
        system( $command, $retval );
         if( $retval != 0 && $this->verbose){
            $this->log( 'ERROR','ret=%d for %s', $retval, $command );
        }
    }

    /**
     *  True if a callbackURL from a webhook may be fetched with the user's Garmin credentials:
     *  its scheme://host[:port] must be in 'garmin_callback_origins' (default: Garmin's API hosts
     *  over https). The local Docker config adds the Garmin mock.
     */
    function is_garmin_callback_url( $url ){
        $origins = $this->api_config['garmin_callback_origins'] ?? array( 'https://apis.garmin.com', 'https://healthapi.garmin.com' );
        // Strict on purpose: parse_url and curl disagree on odd URLs (backslash, userinfo,
        // control characters), so the origin is read with a regex that leaves no room for either
        if( ! is_string( $url ) || preg_match( '/[\x00-\x20\x7f\\\\]/', $url )
            || ! preg_match( '#^([A-Za-z][A-Za-z0-9+.-]*://[A-Za-z0-9.-]+(?::[0-9]{1,5})?)(?:[/?]|$)#', $url, $m ) ){
            return false;
        }
        return in_array( strtolower( $m[1] ), array_map( 'strtolower', $origins ), true );
    }

    /**
     *  Garmin webhooks (activities, file, deregistration) carry no signature. When
     *  'garmin_webhook_secret' is configured, the push URLs registered in the Garmin portal end
     *  with `/<secret>` (rewritten to `?k=<secret>` by .htaccess, as the portal drops query
     *  strings) and any post without it is refused (403). Not configured: accepted, so this can
     *  be deployed before the portal is changed.
     */
    function authenticate_garmin_webhook(){
        if( $this->garmin_webhook_key_valid( $_GET['k'] ?? NULL ) ){
            return true;
        }
        error_log( sprintf( 'garmin webhook refused: bad or missing key from %s for %s', $_SERVER['REMOTE_ADDR'] ?? '?', $_SERVER['SCRIPT_NAME'] ?? '?' ) );
        http_response_code( 403 );
        die;
    }

    function garmin_webhook_key_valid( $given ){
        $secret = (string)( $this->api_config['garmin_webhook_secret'] ?? '' );
        if( $secret === '' ){
            return true;
        }
        return is_string( $given ) && hash_equals( $secret, $given );
    }

    /** Garmin activity file types the server stores (fileType in the file webhook) */
    const FILE_TYPES = [ 'fit', 'tcx', 'gpx' ];

    /**
     *  Storage path of a file row. Every part comes from webhook data, so each is reduced to
     *  something that can't leave assets/users/: integer ids, a known file type, a userId of
     *  token characters only.
     */
    function file_path_for_file_row( $row ){
        $fileType = strtolower( (string)( $row['fileType'] ?? 'fit' ) );
        if( ! in_array( $fileType, self::FILE_TYPES, true ) ){
            $fileType = 'fit';
        }

        $fnamebase = sprintf( '%d.%s', intval( $row['file_id'] ?? 0 ), $fileType );

        if( isset( $row['cs_user_id'] ) ){
            $pathdir = sprintf( "assets/users/%d/%s", intval( $row['cs_user_id'] ), $fileType);
        }else{
            $userId = $this->validate_token( (string)( $row['userId'] ?? '' ) ) ?: 'unknown';
            $pathdir = sprintf( "assets/users/%s/%s", $userId, $fileType );
        }
        $path = sprintf( '%s/%s', $pathdir, $fnamebase );

        return $path;
    }
    
    function ignore_time_threshold( $time, $hours_config_tag, $months_config_tag ){
        $hours_threshold = 0;
        $months_threshold = 0;
        if( $months_config_tag && isset( $this->api_config[$months_config_tag] ) ){
            $months_threshold = intval( $this->api_config[$months_config_tag] );
        }
        if( $hours_config_tag && isset( $this->api_config[$hours_config_tag] ) ){
            $hours_threshold = intval( $this->api_config[$hours_config_tag] );
        }

        if( $hours_threshold > 0 || $months_threshold > 0 ){
            $time_threshold = time() - ( $months_threshold * 30*24*3600 ) - ($hours_threshold * 3600);
            if( $time < $time_threshold ){
                if( $this->verbose ){
                    $this->log( 'WARNING','time %s older than threshold %s, skipping for %s %s',
                            date("Y-m-d", $time),
                            date("Y-m-d", $time_threshold ),
                            $hours_config_tag ?? '',
                            $months_config_tag ?? ''
                    );
                }
                return true;
            }else{
                if( $this->verbose ){
                    $this->log( 'INFO','time %s within threshold %s, proceeding for %s %s',
                            date("Y-m-d", $time),
                            date("Y-m-d", $time_threshold ),
                            $hours_config_tag ?? '',
                            $months_config_tag ?? ''
                    );
                }
            }

        }
        return false;
    }

    /**
     *   Run one callback on table (typically fitfiles) and cbid (file_id)
     *   Will download the file and if successfull save it in assets table
     *   Also for a user who no longer opens the app: Garmin's link expires, so a file skipped now is lost.
     *   A file left without an asset has its reason in error_fitfiles (skipped) or error_assets (failed)
     */
    function file_callback_one( $table, $cbid ){
        
        $this->status->clear('assets');

        $cbid = intval( $cbid );
        $query = sprintf( "SELECT * FROM %s WHERE file_id = %d", $table, $cbid );
        $row = $this->sql->query_first_row( $query );
        if( ! $row ){
            $this->status->error( sprintf( 'sql error %s', $this->sql->lasterror ) );
        }
        
        if( $this->status->success() ){
            if( $this->account_deletion()->is_being_deleted( $row['userId'] ?? '' ) ){
                // Not recorded: nothing new is kept about a user we are deleting
                return;
            }
            if( isset( $row['startTimeInSeconds'] ) && $this->ignore_time_threshold( intval( $row['startTimeInSeconds'] ), NULL, 'ignore_activities_months_threshold' ) ){
                // Except the history asked for a new user, whatever its age by now
                $owner = $this->user_info_for_notification( $row );
                if( ! isset( $owner['cs_user_id'] ) || ! $this->backfill()->in_initial_backfill( $owner['cs_user_id'], $row['startTimeInSeconds'] ) ){
                    $this->record_file_skipped( $table, $cbid, sprintf( 'activity older than %d months', intval( $this->api_config['ignore_activities_months_threshold'] ) ) );
                    return;
                }
            }
            
            $callback_url = $row[ 'callbackURL' ];
            // The URL comes from the webhook body: only fetch it from Garmin, since the request
            // carries the user's Garmin credentials
            if( ! $this->is_garmin_callback_url( $callback_url ) ){
                $this->status->error( sprintf( 'callbackURL host not allowed: %s', substr( (string)$callback_url, 0, 200 ) ) );
                $this->status->record( $this->sql, array( 'cbid' => $cbid, 'table' => $table ) );
                return;
            }

            $user = $this->user_info_for_notification( $row );
            if( ! $user ){
                $this->status->error( sprintf( 'unregistered user for %s', $row['userAccessToken'] ?? $row['userId'] ?? 'unknown' ) );
            }
            // From the token row, as the file's row has no token after the OAuth 2.0 migration
            $userAccessToken = $user['userAccessToken'] ?? NULL;

            if( isset( $row['fileType'] ) ){
                $fileType = strtolower( $row['fileType'] );
            }else{
                $fileType = 'fit';
            }

            $path = $this->file_path_for_file_row( $row );

            if( $user && isset($row['userId']) && !isset($user['userId'])){
                $this->sql->insert_or_update('tokens', array('userId'=>$row['userId'], 'token_id'=>$user['token_id']), array( 'token_id' ) );
                $user['userId'] = $row['userId'];
            }

            // OAuth 1.0 secret, or OAuth 2.0 credentials for the Garmin user
            if( $user && ( isset($user['userAccessTokenSecret'] ) || $this->oauth2->has_credentials( $user['userId'] ?? NULL ) ) ){
            
                $url = $callback_url;
                $ntries = 3;
                $nextwait = 1;
                $data = false;
                while( $ntries > 0 ){
                    $data = $this->auth->get_url_data_for_user( $url, $user );
                    if( $data ){
                        $validFormat = $this->validate_fit_file($data, $fileType);
                    }else{
                        $validFormat = false;
                    }
                    if( $data && $validFormat ){
                        $ntries = 0;
                    }else{
                        if( $this->verbose ){
                            if( $data && !$validFormat){
                                $this->log( "ERROR","Invalid file data for $fileType format for $cbid, sleeping $nextwait" );
                            }else{
                                $this->log( "ERROR","Failed to get callback data for $cbid, sleeping $nextwait" );
                            }
                        }
                        $data = false;
                        $ntries-=1;
                        if( $ntries > 0 ){
                            $this->sleep( $nextwait );
                            $nextwait *= 2;
                        }
                    }
                }

                if($data === false ){
                    if( $validFormat ){
                        $this->status->error( 'Failed to get data' );
                    }else{
                        $this->status->error( "Got invalid format data for $fileType" );
                    }

                    $row = array(
                        'tablename' => $table,
                        'file_id' => $cbid,
                        'message' => 'No Data for callback url',
                        'callbackURL' => $callback_url,
                        'userAccessToken' => $userAccessToken
                    );
                    $this->status->record($this->sql, $row );
                    if( $this->verbose ){
                        $this->log( "ERROR","Failed repeatedly to get callback data for $cbid, skipping" );
                    }
                }else{
                    $this->save_file_data( $table, $cbid, $path, $data );
                }
            }else if( $user ){
                $this->record_file_skipped( $table, $cbid, 'no Garmin credentials for the user' );
            }
        }
        if( $this->status->hasError() ){
            $this->status->record( $this->sql, array( 'cbid' => $cbid, 'table'=>$table ) );
        }
    }


    /**
     *  Why a file was not asked from Garmin, in error_<table>: one row per file, with its latest reason.
     *  The table has no key on the file, but it is small (runmaintenance.php prunes it) and skips are rare.
     */
    private function record_file_skipped( $table, $cbid, $reason ){
        $error_table = sprintf( 'error_%s', $table );
        $message = sprintf( 'skipped: %s', $reason );
        $json = json_encode( array( 'file_id' => intval( $cbid ) ) );

        if( $this->sql->table_exists( $error_table ) ){
            $where = sprintf( "json = '%s' AND message LIKE 'skipped: %%'", $this->sql->escape( $json ) );
            $prev = $this->sql->query_first_row( sprintf( 'SELECT message FROM `%s` WHERE %s LIMIT 1', $error_table, $where ) );
            if( $prev ){
                if( $prev['message'] !== $message ){
                    $this->sql->execute_query( sprintf( "UPDATE `%s` SET message = '%s' WHERE %s", $error_table, $this->sql->escape( $message ), $where ) );
                }
                return;
            }
        }
        // Its own collector: a skip is not an error of the callback
        $skipped = new StatusCollector();
        $skipped->clear( $table );
        $skipped->error( $message );
        $skipped->record( $this->sql, $json );
    }

    /**
     *  Store the content of a file: in S3 at $path, or in the database when there is no bucket or it refuses the write.
     *  Links it as the asset of row $cbid of $table (typically fitfiles). Errors go in $this->status.
     */
    function save_file_data( $table, $cbid, $path, $data ){
        $save_to_s3 = $this->api_config['save_to_s3_bucket'] ?? false;
        $fnamebase = basename( $path );

        if( $save_to_s3 && $this->verbose ){
            $this->log( 'S3', 'save %s to bucket %s', $path, $save_to_s3 );
        }
        $saved = $save_to_s3 && $this->save_to_s3_bucket($save_to_s3,$path,$data);
        if( $save_to_s3 && ! $saved ){
            // Garmin's link expires: keep the file in the database rather than lose it
            $this->log( 'ERROR', 'S3 write failed for %s, stored in the database', $path );
        }
        if( $saved ){
            $row = array(
                'tablename' => $table,
                'file_id' => $cbid,
                'path' => sprintf( 's3:%s', $path ),
                'filename' => $fnamebase,
            );
            $this->sql->insert_or_update( 'assets', $row, array( 'file_id', 'tablename' ) );
            $assetid = $this->sql->insert_id();

            $this->sql->insert_or_update( $table, array( 'file_id' => $cbid, 'asset_id' => $assetid ), array( 'file_id' ) );
            
        }else{
            $exists = $this->sql->query_first_row(sprintf("SELECT asset_id FROM assets WHERE file_id=%s AND tablename='%s'",$cbid,$table));

            if( $exists ){
                $query = "UPDATE assets SET data=? WHERE file_id=? AND tablename=?";
                $stmt = $this->sql->connection->prepare( $query );
            }else{
                $query = "INSERT INTO assets (data,file_id,tablename) VALUES(?,?,?)";
                $stmt = $this->sql->connection->prepare( $query );
            }
            if( $stmt ){
                if( $this->verbose ){
                    $this->log( 'EXECUTE', $query );
                }
                $null = NULL;
                $stmt->bind_param('bis',$null,$cbid,$table );
                $stmt->send_long_data(0,$data);
                if (!$stmt->execute()) {
                    $this->status->error(  "Execute failed: (" . $stmt->errno . ") " . $stmt->error );
                    if( $this->verbose ){
                        $this->log( 'ERROR', "%s [%s]", $stmt->error, $query);
                    }
                }
                $stmt->close();
            }else{
                $this->status->error( sprintf( 'Failed to prepare %s, %s', $query, $this->sql->lasterror ) );
            }
        }

        if( $this->status->success() ){
            $exists = $this->sql->query_first_row(sprintf("SELECT asset_id FROM assets WHERE file_id=%s AND tablename='%s'",$cbid,$table));
            if( isset( $exists['asset_id'] ) ){
                $this->sql->insert_or_update( $table, array( 'asset_id' => $exists['asset_id'], 'file_id'=> $cbid ), array( 'file_id' ) );
            }else{
                $this->status->error( 'Failed to get back asset_id' );
            }
        }
    }

    /** Seconds for one S3 request, connection included, unless set before s3() (FitReader) */
    const S3_REQUEST_SECONDS = 30;
    /** A write that failed in less than this is tried once more */
    const S3_RETRY_WITHIN_SECONDS = 10;

    /** The bucket's region answers for every bucket name, over https too; the global host only redirects */
    static function s3_endpoint( $region ){
        return $region ? sprintf( 's3.%s.amazonaws.com', $region ) : 's3.amazonaws.com';
    }

    function s3(){
        if( isset( $this->s3 ) ){
            return( $this->s3 );
        }

        
        if( isset( $this->api_config['s3_access_key'] ) && isset( $this->api_config['s3_secret_key'] ) ){
            $region = $this->api_config['s3_region'] ?? '';
            $this->s3 = new S3( $this->api_config['s3_access_key'], $this->api_config['s3_secret_key'], true, self::s3_endpoint( $region ), $region );
            $this->s3->setSignatureVersion('v4');
            if( ! S3::$timeout ){
                S3::$timeout = self::S3_REQUEST_SECONDS;
            }
        }else{
            $this->s3 = NULL;
        }

        return( $this->s3 );
    }

    /** A storage path for the local cache or a localhost: bucket: relative, no `..` part */
    static function is_safe_storage_path( $path ){
        $path = (string)$path;
        return $path !== '' && substr( $path, 0, 1 ) != '/' && strpos( $path, "\0" ) === false
            && ! in_array( '..', explode( '/', $path ), true );
    }

    function retrieve_from_s3_cache_if_available( $path ){
        if( ! self::is_safe_storage_path( $path ) ){
            return NULL;
        }
        if( isset( $this->api_config['s3_cache_local'] ) && is_dir($this->api_config['s3_cache_local']) ){
            $local_cache_path = sprintf( '%s/%s', $this->api_config['s3_cache_local'], $path );
            if( is_file( $local_cache_path ) ){
                $data = file_get_contents( $local_cache_path );
                if( $this->verbose ){
                    $this->log( 'INFO', 'Read s3 file from local cache %s', $local_cache_path );
                }
                return $data;
            }
        }
        return NULL;
    }
    
    function save_to_s3_cache_if_applicable($path, $data ){
        if( ! self::is_safe_storage_path( $path ) ){
            return;
        }
        if( isset( $this->api_config['s3_cache_local'] ) && is_dir($this->api_config['s3_cache_local']) ){
            $local_cache_path = sprintf( '%s/%s', $this->api_config['s3_cache_local'], $path );
            if( is_dir( dirname( $local_cache_path ) ) || mkdir( dirname( $local_cache_path ), 0755, true ) ){
                file_put_contents( $local_cache_path, $data );
                if( $this->verbose ){
                    $this->log( 'INFO', 'Saved s3 file to local cache %s', $local_cache_path );
                }
            }
        }
    }

    function remove_from_s3_cache( $path ){
        if( ! self::is_safe_storage_path( $path ) ){
            return;
        }
        if( isset( $this->api_config['s3_cache_local'] ) && is_dir($this->api_config['s3_cache_local']) ){
            $local_cache_path = sprintf( '%s/%s', $this->api_config['s3_cache_local'], $path );
            if( is_file( $local_cache_path ) ){
                unlink( $local_cache_path );
            }
        }
    }
    /** @return bool whether the file is stored: when not, the caller keeps the data elsewhere */
    function save_to_s3_bucket($bucket,$path,$data){
        if( ! self::is_safe_storage_path( $path ) ){
            $this->status->error( sprintf( 'unsafe storage path %s', substr( (string)$path, 0, 200 ) ) );
            return false;
        }
        if( substr($bucket, 0, 10) == 'localhost:' ){
            $basepath = substr($bucket,10);
            if( !$basepath ){
                $basepath = '.';
            }
            $fullpath = sprintf( '%s/%s', $basepath, $path );
            if( is_dir( dirname( $fullpath ) ) || @mkdir( dirname( $fullpath ), 0755, true ) ){
                return file_put_contents( $fullpath, $data ) === strlen( $data );
            }
            return false;
        }else{
            $s3 = $this->s3();
            if( $this->sandbox() ){
                $this->log( 'SANDBOX', 'skipping S3 write of %s', $path );
            }else{
                $start = microtime( true );
                $saved = $s3 && $s3->putObject( $data, $bucket, $path );
                // Again after a quick refusal only: waiting twice for an S3 that hangs would use up the task's time
                if( $s3 && ! $saved && microtime( true ) - $start < self::S3_RETRY_WITHIN_SECONDS ){
                    sleep( 1 );
                    $saved = $s3->putObject( $data, $bucket, $path );
                }
                if( ! $saved ){
                    return false;
                }
            }
            $this->save_to_s3_cache_if_applicable($path, $data );
            return true;
        }
    }

    /** $cache: keep a copy for the next reader. Not for jobs that go through many files once */
    function retrieve_from_s3_bucket($bucket,$path,$cache = true){
        if( ! self::is_safe_storage_path( $path ) ){
            return NULL;
        }
        $data = $this->retrieve_from_s3_cache_if_available( $path );
        if( $data ){
            return $data;
        }
        if( substr($bucket, 0, 10) == 'localhost:' ){
            $basepath = substr($bucket,10);
            if( !$basepath ){
                $basepath = '.';
            }
            $data = file_get_contents( sprintf( '%s/%s', $basepath, $path ) );
            return $data;
        }else{
            $s3 = $this->s3();
            if( $s3 ){
                $response = $s3->getObject( $bucket, $path );
                if( isset( $response->body ) ){
                    $data = $response->body;
                    if( $cache ){
                        $this->save_to_s3_cache_if_applicable($path, $data );
                    }
                }else{
                    $data = NULL;
                }
            }else{
                $data = NULL;
            }
            return $data;
        }
    }

    /**
     * Delete many paths, using S3 bulk delete (1000 per request).
     * Returns the list of paths that could not be deleted, or false if an S3 request failed.
     */
    function delete_many_from_s3_bucket($bucket,$paths){
        $failed = array();
        foreach( $paths as $path ){
            $this->remove_from_s3_cache( $path );
        }
        if( substr($bucket, 0, 10) == 'localhost:' ){
            $basepath = substr($bucket,10);
            if( !$basepath ){
                $basepath = '.';
            }
            foreach( $paths as $path ){
                $fullpath = sprintf( '%s/%s', $basepath, $path );
                if( is_file( $fullpath ) && !unlink( $fullpath ) ){
                    $failed[] = $path;
                }
            }
            return $failed;
        }
        if( $this->sandbox() ){
            // Report failure so callers keep the DB rows that point at these objects.
            $this->log( 'SANDBOX', 'skipping S3 delete of %d objects', count( $paths ) );
            return false;
        }
        $s3 = $this->s3();
        if( !$s3 ){
            return false;
        }
        foreach( array_chunk( $paths, 1000 ) as $chunk ){
            $errors = $s3->deleteObjects( $bucket, $chunk );
            if( $errors === false ){
                return false;
            }
            $failed = array_merge( $failed, array_keys( $errors ) );
        }
        return $failed;
    }

    function backup_from_s3_bucket($bucket,$path,$s3_bucket){
        
        if( substr($bucket, 0, 10) != 'localhost:' || substr($s3_bucket, 0, 10) == 'localhost:' ){
            $this->log( 'ERROR', 'Expecting to backup s3 bucket (got %s) to a local bucket (got %s)', $s3_bucket, $bucket );
            die;
        }
        
        $basepath = substr($bucket,10);
        if( !$basepath ){
            $basepath = '.';
        }
            
        // Get the remote object
        $s3 = $this->s3();
        if( $s3 ){
            $response = $s3->getObject( $s3_bucket, $path );
            $data = $response->body;
            $target_file = sprintf( '%s/%s', $basepath, $path );
            $target_dir = dirname( $target_file );
            if( ! is_dir( $target_dir ) ){
                mkdir( $target_dir, 0755, true );
            }
            $bytes = file_put_contents( $target_file, $data );
            if( $bytes=== false ){
                $this->log( 'ERROR', 'Failed to write file %s (%s/%s)', $target_file, $bytes, strlen( $data ) );
            }
        }
    }

    function maintenance_backup_asset_from_s3($limit = 2){
        if( !isset( $this->api_config['backup_from_s3_bucket'] ) ){
            $this->log( 'INFO', 'skipping backup from s3 bucket because not setup in config' );
            return;
        }
        $save_to_bucket = $this->api_config['save_to_s3_bucket'];
        $backup_from_bucket = $this->api_config['backup_from_s3_bucket'];

        $this->create_active_users();
        
        $this->log( 'INFO','Backing up from %s to %s', $backup_from_bucket, $save_to_bucket );

        $query = 'SELECT `path` FROM `assets` a, `fitfiles` f, `users_active` u WHERE `path` IS NOT NULL AND f.asset_id = a.asset_id AND u.cs_user_id = f.cs_user_id AND u.last_ts > NOW() - INTERVAL '.$this->active_user_days().' DAY ORDER BY a.asset_id DESC';

        $found = $this->sql->query_as_array($query);
        $this->log( 'INFO', 'found %d', count( $found ) );

        $done = 0;
        $already = 0;
        
        $local_dir = substr( $save_to_bucket, 10 );
        if( ! is_dir( $local_dir ) ){
            $this->log( 'ERROR', 'backup target %s is not a directory', $local_dir );
            die;
        }

        foreach( $found as $row ){
            $full_path = $row['path'];
            $path = substr($full_path, 3 );
            $s3 = substr( $full_path, 0, 3 );
            
            if( $s3 == 's3:' ){
                $local_file = sprintf( '%s/%s',  $local_dir, $path);
                if( is_file( $local_file ) ){
                    $already += 1;
                }else{
                    if( $limit < 10 || $done % ( $limit/10 ) == 0){
                        $this->log( 'INFO', 'Saving %s to %s [%d/%d previous %d]', $path, $local_file, $done, $limit, $already );
                    }
                    $this->backup_from_s3_bucket($save_to_bucket, $path, $backup_from_bucket );
                    $done += 1;
                }
            }
            if( $done > $limit ){
                break;
            }
        }
        printf( 'Done %d/%d (this run %d, previous run %d)'.PHP_EOL, $done + $already, count( $found ), $done, $already );
    }
    
    function sleep( $seconds ){
        sleep( $seconds );
        // After sleep, sql connect likely to time out
        $this->sql = new garmin_sql();
        $this->sql->verbose = $this->verbose;
        $this->sql->start_ts = $this->start_ts;
    }
    
    function maintenance_after_process($table,$row,$json){
        $to_set = array();
        $other_to_set = array();

        // if multi sport sub activity

        if( $table == 'activities' ){
            if( isset( $json['parentSummaryId'] ) ){
                $query = sprintf( "SELECT activity_id FROM activities WHERE summaryId = '%s'", intval($json['parentSummaryId']) );
                $parentrow = $this->sql->query_first_row( $query );
                if( isset( $parentrow['activity_id'] ) ){
                    $parent_id = $parentrow['activity_id'];
                    $this->sql->execute_query( sprintf( "UPDATE activities SET parent_activity_id = %d WHERE summaryId = '%d'", $parent_id, $row['summaryId'] ) );
                }
            }

            if( isset( $json['isParent'] ) && intval($json['isParent']) == 1 ){
                if( isset( $json['startTimeInSeconds'] ) && isset( $json['startTimeInSeconds'] ) && isset( $row['userId'] ) ){
                    $startTime = intval($json['startTimeInSeconds']);
                    $endTime = $startTime + intval($json['durationInSeconds']);
                    $query = sprintf( "SELECT activity_id,json,parent_activity_id FROM activities WHERE startTimeInSeconds >= %d AND startTimeInSeconds <= %d AND userId = '%s'",  $startTime, $endTime, $this->sql->escape( $row['userId'] ) );
                    $found = $this->sql->query_as_array( $query );

                    $parent_row = $this->sql->query_first_row( sprintf( "SELECT activity_id FROM `%s` WHERE summaryId = '%s'", $table, $this->sql->escape( $row['summaryId'] ) ) );
                    if( isset( $parent_row['activity_id'] ) ){
                        foreach( $found as $child_row ){
                            // only check what does not have already parent_activity_id
                            if( !isset( $child_row['parent_activity_id'] ) ){
                                $child_json = json_decode( $child_row['json'], true );

                                if( isset( $child_json['parentSummaryId'] ) && $child_json['parentSummaryId'] == $json['summaryId'] ){
                                    $query = sprintf( "UPDATE `%s` SET parent_activity_id=%d WHERE activity_id = '%s'",  $table, $parent_row['activity_id'], $child_row['activity_id'] );
                                    if( ! $this->sql->execute_query( $query ) ){
                                        $this->log( "ERROR", $this->sql->lasterror );
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        //
        // First see if we can update users
        //
        $cs_user_id = NULL;
        if( isset( $row['summaryId'] )){
            $fullrow = $this->sql->query_first_row( sprintf( "SELECT * FROM `%s` WHERE summaryId = '%s'", $table, $this->sql->escape( $row['summaryId'] ) ) );
            if( $fullrow['cs_user_id'] ){
                $cs_user_id = $fullrow['cs_user_id'];
            }
            if( !$fullrow['cs_user_id'] && isset( $row['userId'] ) ){
            
                $userInfo = $this->user_info_for_notification($row);
                if( isset( $userInfo['token_id'] ) ){
                    $token_id = $userInfo['token_id'];
            
                    if( ! isset( $userInfo['cs_user_id'] ) ){
                        // Link the login to its user, created if new
                        $userId = $this->sql->escape( $row['userId'] );
                        $prev = $this->sql->query_first_row( "SELECT cs_user_id FROM users WHERE userId = '$userId'" );
                        if( $prev ){
                            $cs_user_id = $prev['cs_user_id'];
                        }else{
                            $this->sql->insert_or_update( 'users', array( 'userId' => $userId ) );
                            $cs_user_id = $this->sql->insert_id();
                        }
                        $this->sql->execute_query( "UPDATE tokens SET cs_user_id = $cs_user_id, userId = '$userId' WHERE token_id = $token_id" );
                    }else{
                        $cs_user_id = $userInfo['cs_user_id'];
                    }

                    if( $cs_user_id ){
                        array_push( $to_set, sprintf( 'cs_user_id = %d', $cs_user_id ) );
                    }
                }
            }

            //
            //
            // Link activities / fitfiles on userId, startTimeInSeconds
            $linked_file_id = NULL;
            if( $table == 'activities' ){
                $other_table = 'fitfiles';
                $other_key = 'file_id';
                $table_key = 'activity_id';
            }else if( $table == 'fitfiles' ) {
                $other_table = 'activities';
                $other_key = 'activity_id';
                $table_key = 'file_id';
            }else{
                $other_table = NULL;
            }

            // If we have userId and startTimeInSeconds, check if we find a row for the same in the other table
            if( $other_table && (isset( $row['userId'] ) && isset( $row['startTimeInSeconds' ] ) ) ){
                $query = sprintf( "SELECT * FROM `%s` WHERE userId = '%s' AND startTimeInSeconds = %d", $other_table, $this->sql->escape( $row['userId'] ), $row['startTimeInSeconds'] );
                $found = $this->sql->query_as_array( $query );

                // If we found 1, that means we should link them
                if( count( $found ) == 1 ){
                    $found = $found[0];
                    if( $this->verbose ){
                        $this->log( 'INFO', 'Found link between for %s.%s=%s and %s.%s=%s', $table, $table_key, $fullrow[$table_key], $other_table, $other_key, $found[$other_key] );
                    }
                    $nothing_to_do = 1;
                    // check if the other table is missing the link to this one, 
                    if( ! $found[$table_key] ){
                        if( $fullrow[$table_key] ){
                            $nothing_to_do = 0;
                            $query = sprintf( 'UPDATE `%s` SET %s = %d WHERE %s = %d', $other_table, $table_key, $fullrow[$table_key], $other_key, $found[$other_key] );
                            $this->sql->execute_query( $query );
                        }
                    }
                    // check if the table is missing the link to other, 
                    if( ! $fullrow[$other_key] ){
                        $nothing_to_do = 0;
                        array_push( $to_set, sprintf( '%s = %d', $other_key, $found[$other_key] ) );
                    }

                    if( ! $nothing_to_do ){
                        $linked_file_id = $table == 'activities' ? $found['file_id'] : $fullrow['file_id'];
                    }
                    if( $nothing_to_do && $this->verbose ){
                        $this->log( 'INFO', 'Links already done for %s.%s=%s and %s.%s=%s', $table, $table_key, $fullrow[$table_key], $other_table, $other_key, $found[$other_key] );
                    }
                }else{
                    if( $this->verbose ){
                        $this->log( 'INFO', 'Nothing found to link for %s.%s=%s in %s', $table, $table_key, $fullrow[$table_key], $other_table );
                    }
                }
            }
        
            if( count( $to_set ) ){
                $query = sprintf( "UPDATE `%s` SET %s WHERE summaryId = '%s'",  $table, implode( ', ', $to_set), $this->sql->escape( $row['summaryId'] ) );
                if( ! $this->sql->execute_query( $query ) ){
                    $this->log( "ERROR",  $this->sql->lasterror );
                }
            }
            if( $linked_file_id ){
                $this->efforts_were_linked( $linked_file_id );
            }
        }
    }

    function maintenance_process_old_cache($table,$limit=20){
        $query = sprintf( 'SELECT cache_id,ts,started_ts,timediff(now(),started_ts),now() FROM cache_%s WHERE processed_ts is null AND timediff(now(),started_ts)>3600 ORDER BY started_ts DESC LIMIT %d',
                          $table, $limit );
        $res = $this->sql->query_as_array( $query );
        foreach( $res as $row ){
            $this->exec_activities_cmd( $table, $row['cache_id'] );
        }
    }
    
    // This will update cs_user_id in table by matching userId from the service data
    function maintenance_link_cs_user($table,$limit=20){
        $this->ensure_schema();
        
        $res = $this->sql->query_as_array( "SELECT userId,COUNT(userId) FROM $table WHERE ISNULL(cs_user_id) GROUP BY userId LIMIT $limit" );

        foreach( $res as $one ){
            $userId = $this->sql->escape( $one['userId'] );

            #$prev = $this->sql->query_first_row( "SELECT * FROM users WHERE userId = '$userId'" );
            $prev = $this->sql->query_first_row( "SELECT * FROM users" );
                    
            if( isset( $prev['cs_user_id'] ) ){
                $cs_user_id = $prev['cs_user_id'];
            }else{
                $this->sql->execute_query( sprintf( "INSERT INTO users (userId) VALUES ('%s')", $userId ) );
                $cs_user_id = $this->sql->insert_id() ;
            }
            $this->sql->execute_query( sprintf( "UPDATE %s SET cs_user_id=%s WHERE userId='%s'", $table, $prev['cs_user_id'], $userId ) );
        }
    }

    // this will rerun the callback functions from fitfiles (push) that didn't succeed and are still missing
    function maintenance_fix_missing_callback($cs_user_id = NULL,$limit=20){
        if( $cs_user_id ){
            $query = sprintf( 'SELECT * FROM fitfiles WHERE ISNULL(asset_id) AND cs_user_id = %d ORDER BY ts DESC LIMIT %d', intval($cs_user_id), intval($limit) );
        }else{
            $query = "SELECT * FROM fitfiles WHERE ISNULL(asset_id) ORDER BY ts DESC LIMIT $limit";
        }
        $missings = $this->sql->query_as_array( $query );
        $command_ids = array();
        foreach( $missings as $one ){
            array_push( $command_ids, $one['file_id'] );
        }
        if( count( $command_ids ) ){
            $this->exec_callback_cmd('fitfiles', $command_ids );
        }else{
            if( $this->verbose ){
                $this->log( 'INFO', 'No missing callback found' );
            }
        }
    }

    // this will try to match to fitfiles, activities that are not having any detail files
    function maintenance_link_activity_files($cs_user_id=NULL,$limit=20){
        $this->ensure_schema();

        if( $cs_user_id ){
            $query = sprintf( "SELECT * FROM activities WHERE ISNULL(file_id ) AND cs_user_id = %d LIMIT %d", $cs_user_id, $limit );
        }else{
            $query = "SELECT * FROM activities WHERE ISNULL(file_id ) LIMIT $limit";
        }
        $res = $this->sql->query_as_array( $query );

        $mintime = NULL;
        $maxtime = NULL;
        
        foreach( $res as $one ){
            $startTime = $one['startTimeInSeconds'];
            $cs_user_id = $one['cs_user_id'];
            $found = $this->sql->query_first_row( "SELECT * FROM fitfiles WHERE startTimeInSeconds=$startTime AND cs_user_id=$cs_user_id" );
            if( $found ){
                $query = sprintf( 'UPDATE activities SET file_id = %s WHERE activity_id = %s', $found['file_id'], $one['activity_id'] );
                $this->sql->execute_query( $query );
                $this->efforts_were_linked( $found['file_id'] );
            }else{
                if( $this->verbose ){
                    $this->log( 'INFO', 'Missing activity for %s', strftime("%Y-%m-%d, %H:%M:%S", $startTime ) );
                }
                if( $mintime == NULL ||  $startTime < $mintime ){
                    $mintime = $startTime;
                }
                if( $maxtime == NULL || $startTime > $maxtime ){
                    $maxtime = $startTime;
                }
            }
        }
    }

    function maintenance_s3_upload_backup_assets( $limit ){

        if( ! $this->sql->table_exists('upload_bad_files' ) ){
            $create = true;
            $this->sql->create_or_alter('upload_bad_files', array( 'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP', 'cs_user_id' => 'BIGINT(20) UNSIGNED KEY' ) );
        }
        $last_user = $this->sql->query_first_row( 'SELECT MAX(cs_user_id) FROM `users`' );
        $last_user = $last_user['MAX(cs_user_id)'];

        $user = $this->sql->query_first_row( 'SELECT MAX(cs_user_id) FROM upload_bad_files' );
        if( ! $user ){
            $first_cs_user_id = 1;
        }else{
            $first_cs_user_id = intval($user['MAX(cs_user_id)'])+1;
        }

        $this->log( 'INFO', 'Processing %d users from %d to %d',$limit, $first_cs_user_id, $last_user );
        $done = 0;

        for( $cs_user_id = $first_cs_user_id; ($cs_user_id < $last_user && $done < $limit ); $cs_user_id++){
            if( $this->user_is_active( $cs_user_id ) ){
                $done += 1;
                $this->log('INFO', 'processing user %d [done %d/%d]',$cs_user_id, $done, $limit );

                $this->maintenance_s3_upload_backup_assets_for_user( $cs_user_id );
                $this->sql->execute_query( sprintf('INSERT INTO upload_bad_files (cs_user_id) VALUES(%d)',$cs_user_id) );
            }else{
                $this->log('INFO', 'skipping user %d',$cs_user_id );
            }                
        }
    }

    function maintenance_s3_upload_backup_assets_for_user( $cs_user_id ){
        $query = sprintf( 'SELECT cs_user_id,fitfiles.startTimeInSeconds,fitfiles.file_id,fitfiles.asset_id,path,data FROM fitfiles,assets WHERE assets.asset_id = fitfiles.asset_id AND fitfiles.asset_id IS NOT NULL AND cs_user_id = %d AND path IS NULL ORDER BY fitfiles.file_id DESC', $cs_user_id);
        $stmt = $this->sql->connection->query($query);
        $s3_bucket = $this->api_config['save_to_s3_bucket'];
        $threshold = intval($this->api_config['ignore_activities_date_threshold'] );

        if( $stmt ){
            while( $row = $stmt->fetch_array( MYSQLI_ASSOC ) ){
                $s3_path = $this->file_path_for_file_row( $row );
                $time = date("Y-m-d", $row['startTimeInSeconds']);

                if( intval($row['startTimeInSeconds']) > $threshold ){
                    $saved = $this->save_to_s3_bucket( $s3_bucket, $s3_path, $row['data']);

                    $this->log( $saved ? 'INFO' : 'ERROR', 'Uploading %s: %s. startTimeInSeconds=%s cs_user_id=%d asset_id=%d file_id=%d mysql: %s bytes', $s3_path, $saved ? 'ok' : 'failed', $time, $cs_user_id, $row['asset_id'], $row['file_id'], strlen( $row['data'] ) );

                }else{
                    $this->log( 'INFO', 'Skipping %s. startTimeInSeconds=%s cs_user_id=%d asset_id=%d file_id=%d mysql: %s bytes', $s3_path, $time, $cs_user_id, $row['asset_id'], $row['file_id'], strlen( $row['data'] ) );
                }
            }
        }
    }
    
    function maintenance_migrate_assets( $limit, $defaultstart=0 ){
        $query = sprintf( 'SELECT MAX(asset_id) FROM assets_s3' );
        $max = $this->sql->query_first_row( $query );
        if( isset( $max['MAX(asset_id)'] ) ){
            $start = $max['MAX(asset_id)'] + 1;
        }else{
            $start = $defaultstart;
        }

        if( ! isset($this->api_config['save_to_s3_bucket'] ) ){
            $this->log( 'WARNING', 'no bucket defined');
            return;
        }
        $s3_bucket = $this->api_config['save_to_s3_bucket'];
        $this->log( 'INFO', 'migrating from %s to %s using bucket %s', $start, $start + $limit, $s3_bucket );
        
        for( $cache_id = $start; $cache_id < $start+$limit; $cache_id++){
            
            $row = $this->sql->query_first_row( sprintf( 'SELECT * FROM assets WHERE asset_id = %s', $cache_id ) );
            if( $row ){
                $this->log( 'INFO', 'Processing asset_id=%d', $cache_id);
                if( strlen( $row['path'] ) > 0 && substr( $row['path'], 0, 3 )== 's3:'){
                    $this->log('INFO', 'already in c3 asset_id=%d', $cache_id);
                } else if( strlen( $row['data'] ) > 0 ){
                    $arow = $this->sql->query_first_row( sprintf( 'SELECT * FROM fitfiles WHERE file_id = %s', $row['file_id'] ) );
                    if( isset( $arow['cs_user_id'] ) ){
                        $path = $this->file_path_for_file_row( $arow );
                        $this->log( 'INFO', 'Uploading %s bytes asset_id=%d file_id=%d', strlen( $row['data'] ), $cache_id, $row['file_id']);
                        $row['path'] = 's3:' . $path;
                        $row['filename'] = basename( $path );
                        if( ! $this->save_to_s3_bucket( $s3_bucket, $path, $row['data'] ) ){
                            // The next run starts after the last row of assets_s3: stop before this one
                            $this->log( 'ERROR', 'Upload failed for asset_id=%d, stopping', $cache_id );
                            return;
                        }
                        unset( $row['data'] );
                    }
                }
                $this->sql->insert_or_update( 'assets_s3', $row );
            }
        }
    }
    
    function maintenance_export_table( $table, $key, $key_start, $key_offset = 0 ){
        $done = false;

	    $tmp_path = $this->maintenance_writable_path('tmp');

        if( is_writable( $tmp_path ) ){
            // Make sure there is anything to do
            $query = sprintf( 'SELECT MAX(%s) AS maxkey FROM `%s`', $key, $table );
            $max = $this->sql->query_first_row( $query );

            $key_max = NULL;
            if( isset( $max['maxkey'] ) ){
                $key_max = intval( $max['maxkey'] );
                if( $key_offset > 0 ){
                    $key_max =  $key_max - $key_offset;
                }
                
                if( $key_max <= intval($key_start) ){
                    # this is printed to mysql so -- as comment
                    $this->log( '-- INFO', 'nothing new' );
                    return true;
                }
            }

            
            $db = $this->api_config['database'];
            $outfile = sprintf( '%s/%s_%s.sql', $tmp_path, $table, $key_start );
            $logfile = sprintf( '%s/%s_%s.log', $tmp_path, $table, $key_start );
            $defaults = sprintf( '%s/.%s_%s.cnf', $tmp_path, $db, $table );
            file_put_contents( $defaults, sprintf( '[mysqldump]'.PHP_EOL.'password=%s'.PHP_EOL, $this->api_config['db_password'] ) );
            chmod( $defaults, 0600 );
            $limit = '';

            $mysqldump = '/usr/bin/mysqldump';
            if( ! is_executable( $mysqldump ) ){
                $mysqldump = '/usr/local/mysql/bin/mysqldump';
            }
            if( ! is_executable( $mysqldump ) ){
                header('HTTP/1.1 500 Internal Server Error');
                die;
            }
            $where = sprintf( "%s>%s", $key, $key_start );
            if( $key_max && $key_offset > 0 ){
                $where = sprintf( "%s AND %s<%s", $where, $key, $key_max );
            }
            
            $command = sprintf( '%s --defaults-file=%s --single-transaction=TRUE -t --hex-blob --result-file=%s -u %s %s %s --where "%s%s"', $mysqldump, $defaults, $outfile, $this->api_config['db_username'], $db, $table, $where, $limit );
            if( $this->verbose ){
                printf( 'Exec %s<br />'.PHP_EOL, $command );
            }
            exec( "$command > $logfile 2>&1" );
            unlink( $defaults );

            if( is_readable( $outfile ) ){
                if( $this->verbose ){
                    printf( 'Output: %s (%s bytes)<br />', $outfile, filesize( $outfile ) );
                    print( '<code>' );
                    readfile( $logfile );
                    print( '</code>' );
                }else{
                    header('Content-Type: application/sql');
                    header(sprintf('Content-Disposition: attachment; filename=%s', $outfile ));
                    readfile( $outfile );
                }
                $done = true;
                unlink( $outfile );
            }

            # don't leave 0 size log files around
            if( is_readable( $logfile ) && filesize( $logfile ) == 0 ){
                unlink( $logfile );
            }

        }else{
            if( $this->verbose ){
                $this->log( 'ERROR', 'Cannot write to tmp path %s from %s', $tmp_path, getcwd() );
            }
        }
        return $done;
    }

    function maintenance_writable_path($def = 'tmp'){
        if( isset( $this->api_config[$def] ) && is_writable( $this->api_config[$def] ) ){
            return $this->api_config[$def];
        }else{
            return $def;
        }
    }


    function maintenance_backup_table( $table, $key ){
        // optional setting

	    $tmp_path = $this->maintenance_writable_path('tmp');
        $backup_path = $this->maintenance_writable_path('backup_path');

        if( !is_writable( $tmp_path )  ){
            $this->log( 'WARNING', 'tmp (%s)_path not setup and writeable, skipping backup', $tmp_path );
            return;
        }
        if( ! is_writable( $backup_path ) ){
            $this->log( 'WARNING', 'backup_path (%s) not setup and writeable, skipping backup', $backup_path );
            return;
        }
        
        $newdata = false;
        
        if( isset( $this->api_config['url_backup_source'] ) && is_writable( $tmp_path ) && is_writable( $backup_path )){
            $last = $this->sql->query_first_row( sprintf( 'SELECT MAX(%s) FROM `%s`', $key, $table ) );
            $last_key = intval($last[ sprintf( 'MAX(%s)', $key ) ]);
            $database = $this->api_config['database'];
            $url_src = $this->api_config['url_backup_source'];
            $url = sprintf( '%s/api/garmin/backup?database=%s&table=%s&%s=%s', $url_src, $database, $table, $key, $last_key  );
            $this->log( 'CURL',  $url );

            $backup_dir = sprintf( '%s/%s', $backup_path, strftime( '%Y/%m' ) );
            if( ! is_dir( $backup_dir ) ){
                if( ! mkdir( $backup_dir, 0755, true ) ){
                    $this->log( "ERROR","failed to create directory %s", $backup_dir );
                    die;
                }
            }
            $sql_out = sprintf( '%s/backup_%s_%s.sql', $backup_dir, $table, $last_key );
            file_put_contents( $sql_out, $this->get_url_data( $url, $this->api_config['serviceKey'], $this->api_config['serviceKeySecret'] ) );

            $outsize = filesize( $sql_out );
            # Really should check it output is starts with --INFO and ends with nothing new 
            if( $outsize > 30 ){
                $this->log( 'OUT','Got new data for %s (%d bytes)', $table, $outsize );
                $defaults = sprintf( '%s/.%s.cnf', $tmp_path, $database );
                file_put_contents( $defaults, sprintf( '[mysql]'.PHP_EOL.'password=%s'.PHP_EOL, $this->api_config['db_password'] ) );
                chmod( $defaults, 0660 );
                $command = sprintf( 'mysql --defaults-file=%s -u %s -h %s %s < %s', $defaults, $this->api_config['db_username'], $this->api_config['db_host'], $database, $sql_out );
                $this->log( 'EXEC',  $command );
                system(  $command );
                $newdata = true;
            }else{
                $this->log( "OUT", "Nothing New for %s", $table );
            }
        }
        return $newdata;
    }

    function maintenance_clean_cache_for_asset_row($row){
        if (isset($this->api_config[ 's3_cache_local'] ) &&  substr($row['path'], 0, 3) == 's3:') {
            $s3_path = substr($row['path'], 3, strlen($row['path']));

            if ($this->verbose) {
                $this->log('S3', 'Clear %s from s3 cache', $s3_path );
            }
            $this->remove_from_s3_cache($s3_path );
        }
    }
    
    function data_from_asset_row($row, $cache = true){
        $rv = NULL;
        if( isset( $row['path'] ) ){
            if( substr( $row['path'], 0, 3 ) == 's3:' ){
                if( isset($this->api_config['save_to_s3_bucket'] ) ){
                    $s3_bucket = $this->api_config['save_to_s3_bucket'];
                    $s3_path = substr( $row['path'], 3, strlen( $row['path'] ) );
                    
                    if( $this->verbose ){
                        $this->log( 'S3', 'Retrieve %s from s3 bucket %s', $s3_path, $s3_bucket);
                    }
                
                    $rv = $this->retrieve_from_s3_bucket( $s3_bucket, $s3_path, $cache );
                }
            }
        }
        if( $rv == NULL && $row['data'] ){
            $rv = $row['data'];
        }
        return $rv;
    }
    
    function query_file( $paging ){
        // file_id and summary_id name any user's file: a user's request is limited to their own
        // (fitfiles.cs_user_id), the system token reads any
        if( $paging->direct_file_query() ){
            $owner = $paging->owner_condition( 'fitfiles.cs_user_id' );
            if( $owner ){
                $query = sprintf( "SELECT assets.file_id,path,data FROM assets, fitfiles WHERE assets.file_id = fitfiles.file_id AND assets.tablename = 'fitfiles' AND assets.file_id = %d%s",
                                  $paging->file_id, $owner );
            }else{
                $query = sprintf( "SELECT file_id,path,data FROM assets WHERE %s", $paging->file_where() );
            }
        }else if ($paging->summary_file_query() ){
            $query = sprintf( "SELECT fitfiles.file_id,data,path FROM fitfiles, assets WHERE fitfiles.asset_id = assets.asset_id AND fitfiles.summaryId = '%d'%s",
                              $paging->summary_id, $paging->owner_condition( 'fitfiles.cs_user_id' ) );
        }else{
            $query = sprintf( "SELECT activity_id,data,path FROM activities, assets WHERE activities.file_id = assets.file_id AND %s %s", $paging->activities_where(), $paging->activities_paging() );
        }
        if( $this->verbose ){
            $this->log( 'EXECUTE', $query );
        }
        $stmt = $this->sql->connection->query($query);
        
        $rv = NULL;
        $zip = NULL;
        $zipname = NULL;
        if( $stmt ){
            while( $results = $stmt->fetch_array( MYSQLI_ASSOC ) ){
                if( ! $rv ){
                    $onename = sprintf( '%d.fit', isset($results['activity_id']) ? $results['activity_id'] : $results['file_id'] );
                    
                    $rv = $this->data_from_asset_row( $results );
                    if ($this->verbose) {
                        $this->log('INFO', 'got fit file %s (%d bytes)', $onename, strlen($rv));
                    }
                }else{
                    // If multiple, create zip archive
                    if( ! $zip ){
                        // Its own file: two requests at once must not write the same one
                        $zipname = tempnam( $this->maintenance_writable_path( 'tmp' ), 'fit' );
                        $zip = new ZipArchive();
                        $zip->open( $zipname, ZipArchive::OVERWRITE );
                        // Add first one
                        $zip->addFromString( $onename, $rv );
                    }
                    $onename = sprintf( '%d.fit', isset($results['activity_id']) ? $results['activity_id'] : $results['file_id'] );
                    $data = $this->data_from_asset_row( $results );
                    $zip->addFromString( $onename, $data );
                }
            }
        }
        if( isset( $zip ) ){
            $zip->close();
            $zip = NULL;

            $rv = file_get_contents( $zipname );
            if( $this->verbose ){
                $this->log( 'INFO','using zip file %s (%d bytes)', $zipname, strlen( $rv ) );
            }
            unlink( $zipname );
        }
        
        return $rv;
    }

    function query_json( $tables, $paging ){

        if( $paging->direct_file_query() ){
            // fitsession and weather both carry cs_user_id: a user only reads their own rows
            $query = sprintf( "SELECT file_id,`json` FROM %%s WHERE %s%s %s", $paging->file_where(), $paging->owner_condition( 'cs_user_id' ), $paging->file_paging() );
        } else {
            $query = sprintf( "SELECT activity_id,jsontable.`json` FROM activities, %%s jsontable WHERE activities.file_id = jsontable.file_id AND activities.activity_id = COALESCE(parent_activity_id,activity_id) AND %s ORDER BY activities.startTimeInSeconds DESC %s", $paging->activities_where(),$paging->activities_paging() );
        }
        $results = array();

        foreach( $tables as $table ){
            $results[$table] = array();
            
            $table_query = sprintf( $query, $table );
            $rows = $this->sql->query_as_array( $table_query );
            foreach( $rows as $result ){
                $activity_json = json_decode($result['json'], true );
                if( isset( $result['activity_id'] ) ){
                    $activity_id = $result['activity_id'];
                    $activity_json['activity_id'] = $activity_id;
                }else if( isset( $result['file_id'] ) ){
                    $file_id = $result['file_id'];
                    $activity_json['file_id'] = $file_id;
                }
                array_push( $results[$table], $activity_json );
            }
        }
        return $results;
    }

    /**
     * This function is the main function used by connectstats
     * To retrieve the summaries of activities in that server for a specific user
     */
    function query_activities( $paging ) {
        if( $paging->cursor_mode() ){
            return $this->query_activities_cursor( $paging );
        }
        $query = sprintf( "SELECT activity_id,parent_activity_id,json FROM activities WHERE %s ORDER BY startTimeInSeconds DESC %s", $paging->activities_where(), $paging->activities_paging() );
        $json = $this->query_activities_json($query);
        $count = $paging->activities_total_count();

        $rv = array( 'activityList' => $json, 'paging' => $paging->json() ) + $this->backfill_for_app( $paging->cs_user_id ?? 0 )
            + $this->health_for_app( $paging->cs_user_id ?? 0 );
        
        print( json_encode( $rv ) );

        
        return $rv;
    }


    /**
     * This function retrieves the activities received from the garmin service
     * And reconstruct the format that garmin sends in the push, which can 
     * be useful for debugging in retriggering a push from old activities
     *
     * NOTE that this is sorted by time stamp, to simulate the order they were sent
     *      by the garmin service
     */
    function query_activities_garmin_health_format( $paging ){

        $query = sprintf( 'SELECT activity_id,json,userId,userAccessToken FROM activities WHERE %s ORDER BY activities.ts DESC %s', $paging->activities_where(), $paging->activities_paging() );
        
        $res = $this->sql->query_as_array( $query );
        $rv = array();
        foreach( $res as $one ){
            if( isset($one['json']) ){
                $activity_json = json_decode( $one['json'], true );
                $activity_json['userId'] = $one['userId'];
                $activity_json['userAccessToken'] = $one['userAccessToken'];
                array_push($rv, $activity_json);
            }
        }
        print( json_encode( array( 'activities' => $rv ) ) );
    }

    function query_file_garmin_health_format( $paging ){

        $query = sprintf( 'SELECT activity_id,file_id,userId,userAccessToken,startTimeInSeconds FROM activities WHERE NOT ISNULL(file_id) AND %s ORDER BY activities.ts DESC %s', $paging->activities_where(), $paging->activities_paging() );
        
        // Scheme as the client saw it (TLS terminates at the proxy in Docker), see Auth::get_request_url()
        $scheme = $_SERVER['REQUEST_SCHEME'] ?? 'http';
        $forwarded = strtolower( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' );
        if( $forwarded === 'https' || $forwarded === 'http' ){
            $scheme = $forwarded;
        }
        $full_url = sprintf( '%s://%s%s', $scheme, $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] );

        $url_info = parse_url( $full_url );
        $url_params = array();
        
        parse_str( $url_info['query'], $url_params );

        $file_url = sprintf( '%s://%s/%s?token_id=%d',
                             $url_info['scheme'],
                             $url_info['host'],
                             str_replace( 'api/connectstats/search', 'api/connectstats/file', $url_info['path'] ),
                             $url_params['token_id']
        );
        
        $res = $this->sql->query_as_array( $query );
        $rv = array();
        foreach( $res as $one ){
            if( isset($one['file_id']) ){
                $activity_file = array(
                    'userId' => $one['userId'],
                    'userAccessToken' => $one['userAccessToken'],
                    'summaryId' => $one['file_id'],

                    'fileType' => 'FIT',
                    'startTimeInSeconds' => intval($one['startTimeInSeconds']),
                    'callbackURL' => sprintf( '%s&file_id=%d', $file_url, $one['file_id'] )
                );

                array_push($rv, $activity_file);
            }
        }
        print( json_encode( array( 'activityFiles' => $rv ) ) );
    }

    /**
     * Sync cursor: the user's activities inserted after `after_activity_id`.
     * activity_id is AUTO_INCREMENT, so it is insertion order whatever the activity's date:
     * an old activity that arrives late (backfill, late upload) is still after the cursor.
     *
     * paging.max_activity_id is the cursor to send next, from the rows matched in SQL
     * (NULL json rows included). paging.more is true when rows exist after it.
     *
     * A multisport child stored before its parent gets parent_activity_id by UPDATE when the
     * parent arrives, so it was synced without the link. When a page holds a parent, its
     * children at or below the cursor are sent again, now with cs_parent_activity_id.
     */
    function query_activities_cursor( $paging ) {
        $rows = array();
        $more = false;
        $max_activity_id = $paging->after_activity_id;

        if( isset( $paging->cs_user_id ) && $paging->cs_user_id > 0 && $paging->token_id != Paging::SYSTEM_TOKEN ){
            $query = sprintf( 'SELECT activity_id,parent_activity_id,json FROM activities WHERE cs_user_id = %d AND activity_id > %d ORDER BY activity_id ASC LIMIT %d',
                              $paging->cs_user_id, $paging->after_activity_id, $paging->limit + 1 );
            $rows = $this->sql->query_as_array( $query );
            if( count( $rows ) > $paging->limit ){
                $more = true;
                $rows = array_slice( $rows, 0, $paging->limit );
            }

            $parent_ids = array();
            foreach( $rows as $row ){
                $max_activity_id = max( $max_activity_id, intval( $row['activity_id'] ) );
                if( isset( $row['json'] ) ){
                    $summary = json_decode( $row['json'], true );
                    if( isset( $summary['isParent'] ) && intval( $summary['isParent'] ) == 1 ){
                        $parent_ids[] = intval( $row['activity_id'] );
                    }
                }
            }

            if( count( $parent_ids ) > 0 ){
                $query = sprintf( 'SELECT activity_id,parent_activity_id,json FROM activities WHERE cs_user_id = %d AND activity_id <= %d AND parent_activity_id IN (%s) ORDER BY activity_id ASC',
                                  $paging->cs_user_id, $paging->after_activity_id, implode( ',', $parent_ids ) );
                $rows = array_merge( $this->sql->query_as_array( $query ), $rows );
            }
        }

        $paging->max_activity_id = $max_activity_id;
        $paging->more = $more;

        $rv = array( 'activityList' => $this->activities_rows_json( $rows ), 'paging' => $paging->json() ) + $this->backfill_for_app( $paging->cs_user_id ?? 0 )
            + $this->health_for_app( $paging->cs_user_id ?? 0 );
        print( json_encode( $rv ) );
        return $rv;
    }

    function query_activities_json( $query ){
        return $this->activities_rows_json( $this->sql->query_as_array( $query ) );
    }

    function activities_rows_json( $res ){
        $json = array();
        foreach( $res as  $one ){
            if( isset($one['json']) ){
                $activity_json = json_decode($one['json'], true );
                $activity_json['cs_activity_id'] = $one['activity_id'];
                if( isset( $one['parent_activity_id'] ) ){
                    $activity_json['cs_parent_activity_id'] = $one['parent_activity_id'];
                }
                              
                array_push($json, $activity_json );
            }
        }
        return $json;
    }

    function record_usage( $paging, $status = 0 ){

        if( isset( $paging->cs_user_id ) ){
            $row = array( 'cs_user_id' => $paging->cs_user_id, 'status' => $status );
            foreach( [ 'REQUEST_URI', 'SCRIPT_NAME' ] as $key ){
                if( isset( $_SERVER[$key] ) ){
                    $row[$key] = $_SERVER[$key];
                }
            }
            $this->sql->insert_or_update( 'usage', $row );

            // First use of the day (and first use ever): a new user gets their history
            if( $this->record_daily_use( $paging->cs_user_id ) && $status == 0 ){
                $this->maybe_start_initial_backfill( intval( $paging->cs_user_id ) );
            }
        }
    }

    /**
     *  Keep `users_usage` up to date, at most once a day per user: user_is_active() reads it.
     *  @return bool true if this is the user's first use in 24 hours
     */
    function record_daily_use( $cs_user_id ){
        $cs_user_id = intval( $cs_user_id );
        $check = $this->sql->query_first_row(sprintf('SELECT * FROM `users_usage` WHERE cs_user_id = %d', $cs_user_id));
        $yesterday = time() - (24.0 * 3600.0);
        if (isset($check['last_ts']) && strtotime($check['last_ts']) >= $yesterday) {
            return false;
        }
        if (isset($check['days'])) {
            $this->sql->execute_query(sprintf('UPDATE `users_usage` SET `days` = %d WHERE `cs_user_id` = %d', intval($check['days']) + 1, $cs_user_id));
        } else {
            $this->sql->execute_query(sprintf('INSERT INTO `users_usage` (`cs_user_id`,`days`) VALUES( %d,1 )', $cs_user_id));
        }
        return true;
    }


    private $backfill = NULL;
    private $health = NULL;
    private $health_app = NULL;
    private $mcp = NULL;
    private $mcp_history = NULL;
    private $mcp_notices = NULL;
    private $efforts_history = NULL;
    private $efforts_app = NULL;
    private $account_deletion = NULL;

    /**
     *  A setting that says who gets a feature: a list of cs_user_id, or 'all'.
     *  @return true|int[] true: everybody. Missing, empty or anything else: nobody
     */
    function users_in_setting( $key ){
        $allowed = $this->api_config[$key] ?? [];
        if( $allowed === 'all' ){
            return true;
        }
        return is_array( $allowed ) ? array_values( array_filter( array_map( 'intval', array_filter( $allowed, 'is_numeric' ) ), function( $id ){ return $id > 0; } ) ) : [];
    }

    /** Whether the user gets the feature of that setting */
    function is_user_in_setting( $key, $cs_user_id ){
        $allowed = $this->users_in_setting( $key );
        return intval( $cs_user_id ) > 0 && ( $allowed === true || in_array( intval( $cs_user_id ), $allowed, true ) );
    }

    /** Garmin health data: flag, pushes, deletes (lib/Health.php) */
    function health(){
        if( $this->health === NULL ){
            $this->health = new Health( $this );
        }
        return $this->health;
    }

    /** Health data as the app gets it, and its switch (lib/HealthApp.php) */
    function health_app(){
        if( $this->health_app === NULL ){
            $this->health_app = new HealthApp( $this );
        }
        return $this->health_app;
    }

    /** Pairing with the MCP service, its connections, and ending them (lib/McpPairing.php) */
    function mcp(){
        if( $this->mcp === NULL ){
            $this->mcp = new McpPairing( $this->sql, $this->api_config );
        }
        return $this->mcp;
    }

    /** Preparing the FIT history of users who connected a client (lib/McpHistory.php) */
    function mcp_history(){
        if( $this->mcp_history === NULL ){
            $this->mcp_history = new McpHistory( $this );
        }
        return $this->mcp_history;
    }

    /** The best efforts of the last 12 months for the app: the job and the cleanup (lib/EffortsHistory.php) */
    function efforts_history(){
        if( $this->efforts_history === NULL ){
            $this->efforts_history = new EffortsHistory( $this );
        }
        return $this->efforts_history;
    }

    /** Best efforts as the app gets them (lib/EffortsApp.php) */
    function efforts_app(){
        if( $this->efforts_app === NULL ){
            $this->efforts_app = new EffortsApp( $this );
        }
        return $this->efforts_app;
    }

    /** Users who delete their account from the app (lib/AccountDeletion.php) */
    function account_deletion(){
        if( $this->account_deletion === NULL ){
            $this->account_deletion = new AccountDeletion( $this );
        }
        return $this->account_deletion;
    }

    /**
     *  Extra field of the validateuser answer, only there when the app can offer to delete the account:
     *  array( 'account_deletion' => 'available' )
     */
    function account_deletion_for_app( array $user ){
        $offered = $this->account_deletion()->is_offered( $user['cs_user_id'] ?? 0, $user['userId'] ?? '' );
        return $offered ? array( 'account_deletion' => 'available' ) : array();
    }

    /** Pushes about pairings and new connections (lib/McpNotices.php) */
    function mcp_notices(){
        if( $this->mcp_notices === NULL ){
            $this->mcp_notices = new McpNotices( $this );
        }
        return $this->mcp_notices;
    }

    /**
     *  A pairing code, with the task that tells the user about it (McpNotices). Use this rather than
     *  McpPairing::start(): without the task, a connection would be made without a notice, so there
     *  is no code then. Same arguments, answer and last_error (on mcp()).
     */
    function mcp_start( $cs_user_id, array $scopes, $token_id = NULL ){
        $pairing = $this->mcp()->start( $cs_user_id, $scopes, $token_id );
        if( $pairing && ! $this->mcp_notices()->watch( $pairing['pairing_id'] ) ){
            $this->mcp()->refuse( $pairing['pairing_id'], $cs_user_id, $token_id );
            $this->mcp()->last_error = 'database';
            return false;
        }
        return $pairing;
    }

    /**
     *  Extra field of the validateuser answer, only there for a user who may connect Claude:
     *  array( 'mcp' => array( 'status' => 'available', 'scopes' => [...], 'connections' => 1 ) ), or
     *  'status' => 'login_needed' alone for a login without server_token. Left out when the
     *  database fails: the app then shows what it last knew, or nothing.
     */
    function mcp_for_app( $token_id ){
        $user = $this->user_info_for_token_id( $token_id );
        $cs_user_id = intval( $user['cs_user_id'] ?? 0 );
        if( ! $this->mcp()->is_allowed( $cs_user_id ) ){
            return array();
        }
        if( empty( $user['server_token_hash'] ) || McpEndpoint::is_oauth1() ){
            return array( 'mcp' => array( 'status' => 'login_needed' ) );
        }
        $this->ensure_schema();
        $scopes = $this->mcp()->available_scopes( $cs_user_id );
        $connections = $this->mcp()->connections( $cs_user_id );
        if( $scopes === false || $connections === false ){
            return array();
        }
        return array( 'mcp' => array( 'status' => 'available', 'scopes' => $scopes, 'connections' => count( $connections ) ) );
    }

    function backfill(){
        if( $this->backfill === NULL ){
            $this->backfill = new Backfill( $this );
        }
        return $this->backfill;
    }

    /**
     *  Queue the initial Garmin backfill of a new user (designs/backfill.md).
     */
    function maybe_start_initial_backfill( $cs_user_id, $at_login = false ){
        return $this->start_backfill_quietly( $cs_user_id, function() use ( $cs_user_id, $at_login ){
            return $this->backfill()->maybe_start_initial( $cs_user_id, $at_login );
        } );
    }

    /**
     *  Ask Garmin for the month of health history it gives, for a user who turned health on and
     *  granted it: at each login, and when they turn it on. Nothing when it was asked already.
     */
    function maybe_start_health_backfill( $cs_user_id ){
        return $this->start_backfill_quietly( $cs_user_id, function() use ( $cs_user_id ){
            return $this->backfill()->maybe_start_health( $cs_user_id );
        } );
    }

    /**
     *  Never fails the request it runs in: the user is waiting for their login or activity list.
     *  log() prints, which would end up in the JSON answer, so the output goes to the error log instead.
     */
    private function start_backfill_quietly( $cs_user_id, callable $start ){
        ob_start();
        try {
            $this->ensure_schema();
            return $start();
        } catch( \Throwable $e ){
            error_log( sprintf( 'backfill start failed for cs_user_id %d: %s', $cs_user_id, $e->getMessage() ) );
            return 0;
        } finally {
            $output = trim( (string)ob_get_clean() );
            if( $output !== '' ){
                error_log( $output );
            }
        }
    }

    /**
     *  Extra field of the login and search answers, only there when the app has something to
     *  tell the user: array( 'backfill' => 'needs_permission' ), otherwise empty.
     */
    function backfill_for_app( $cs_user_id ){
        if( intval( $cs_user_id ) > 0 && $this->backfill()->needs_permission( $cs_user_id ) ){
            return array( 'backfill' => Backfill::APP_NEEDS_PERMISSION );
        }
        return array();
    }

    /**
     *  Extra field of the login, search and validateuser answers, only there for a user who is offered
     *  health or has it on: array( 'health' => 'off' ), 'on' or 'needs_permission' (HealthApp::state()).
     *  With 'health_history' => 'needs_permission' when only the last month is missing its permission.
     *  Left out when the database fails: the app then keeps what it last knew.
     */
    function health_for_app( $cs_user_id ){
        $state = intval( $cs_user_id ) > 0 ? $this->health_app()->state( $cs_user_id ) : NULL;
        return $state ? $this->health_app()->answer( $cs_user_id, $state ) : array();
    }

    function create_notification_table(){
        if( ! $this->sql->table_exists( 'notifications' ) ){
            $query = "CREATE TABLE notifications_devices (device_token VARCHAR(128) PRIMARY KEY, cs_user_id BIGINT(20) UNSIGNED, INDEX (cs_user_id), enabled INT, push_type INT, environment VARCHAR(16), units VARCHAR(16), ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, create_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP)";
            $this->sql->execute_query( $query );
            $query = "CREATE TABLE notifications (notification_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY, device_token VARCHAR(128), cs_user_id BIGINT(20) UNSIGNED, status INT, apnid VARCHAR(128), ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, create_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP, received_ts TIMESTAMP NULL)";
            $this->sql->execute_query( $query );
            $query = "CREATE TABLE notifications_activities (activity_id BIGINT(20) UNSIGNED PRIMARY KEY,  notification_id BIGINT(20) UNSIGNED, ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, create_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP)";
            $this->sql->execute_query( $query );
            $this->sql->init_tableInfo( true );
        }
    }

    /**
     *  Register (or update) the device of a user, from the notification_* GET parameters
     *  the app sends to notifications/register and validateuser:
     *    notification_enabled (required), notification_device_token, notification_push_type,
     *    notification_environment ('sandbox' | 'production', optional, default production),
     *    notification_units ('metric' | 'imperial', optional, default metric)
     */
    function notification_register($cs_user_id, $getparams){
        $device_token = "";
        $enabled = 0;
        $push_type = 0;
        if( isset( $getparams['notification_enabled'] ) ){
            $enabled = intval( $getparams['notification_enabled'] );
        }else{
            // if notification_enabled key is not there, don't bother with the rest
            return;
        }
        if( isset( $getparams['notification_device_token'] ) ){
            $device_token = $this->validate_token( $getparams['notification_device_token'] );
        }
        if( isset( $getparams['notification_push_type'] ) ){
            $push_type = intval( $getparams['notification_push_type'] );
        }
        if( strlen( $device_token ) == 0 ){
            $enabled = 0;
        }

        $row = array( 'cs_user_id' => $this->validate_input_id( $cs_user_id ) );
        
        $row['device_token'] = $device_token;
        $row['push_type'] = $push_type;
        $row['enabled'] = $enabled;
        if( isset( $getparams['notification_environment'] ) && in_array( $getparams['notification_environment'], [ 'sandbox', 'production' ], true ) ){
            $row['environment'] = $getparams['notification_environment'];
        }
        if( isset( $getparams['notification_units'] ) && in_array( $getparams['notification_units'], [ 'metric', 'imperial' ], true ) ){
            $row['units'] = $getparams['notification_units'];
        }

        if( $row['device_token'] != "" ){
            $this->ensure_schema();
            $this->sql->insert_or_update( 'notifications_devices', $row, array( 'device_token' ) );
        }
        return( $row );
    }

    /**
     *   Kept for scripts: push one activity, without waiting for its FIT file
     */
    function notification_push_for_activity( $activity_id ){
        return $this->notification_push_for_activities( [ intval( $activity_id ) ], false );
    }

    /**
     *   Push the given activities, at most once each, one push per user.
     *
     *   Skips activities that:
     *     - were already pushed (notifications_activities)
     *     - started more than notification_max_age_hours ago (default 48), so backfills never push
     *     - started before the end of the user's backfill: the initial backfill window ends when
     *       the user first used the app, so the last 48 h of their history doesn't push either
     *     - are a leg of a multisport activity, or a transition
     *     - belong to a user who has not used the app recently
     *     - when require_ready, have no FIT file saved yet: run_file_callback pushes them
     *       once it is, and the fallback task (require_ready false) pushes them if it never comes
     *
     *   Returns the number of pushes sent.
     */
    function notification_push_for_activities( array $activity_ids, bool $require_ready = true ){
        $this->ensure_schema();
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $activity_ids ) ) ) );
        if( count( $ids ) == 0 ){
            return 0;
        }
        $max_age_hours = floatval( $this->api_config['notification_max_age_hours'] ?? 48 );
        $min_start = time() - intval( $max_age_hours * 3600 );

        $query = sprintf( 'SELECT a.activity_id, a.cs_user_id, a.startTimeInSeconds, a.json, a.parent_activity_id, f.asset_id, n.activity_id AS notified '
                          .'FROM activities a LEFT JOIN fitfiles f ON f.file_id = a.file_id '
                          .'LEFT JOIN notifications_activities n ON n.activity_id = a.activity_id '
                          .'WHERE a.activity_id IN (%s) ORDER BY a.startTimeInSeconds', implode( ',', $ids ) );
        $rows = $this->sql->query_as_array( $query );
        $backfill_end = $this->backfill()->backfill_end_for_users( array_column( $rows, 'cs_user_id' ) );

        $by_user = array();
        foreach( $rows as $row ){
            $activity_id = intval( $row['activity_id'] );
            $summary = json_decode( $row['json'] ?? '', true ) ?: array();
            $summary['startTimeInSeconds'] = intval( $row['startTimeInSeconds'] );
            if( isset( $row['notified'] ) ){
                $this->log( 'INFO', 'notification for activity_id %d already sent', $activity_id );
                continue;
            }
            if( intval( $row['cs_user_id'] ) == 0 ){
                $this->log( 'INFO', 'Skipping notification, no cs_user_id for activity_id %d', $activity_id );
                continue;
            }
            if( intval( $row['startTimeInSeconds'] ) < $min_start ){
                $this->log( 'INFO', 'Skipping notification, activity_id %d started more than %s hours ago', $activity_id, $max_age_hours );
                continue;
            }
            if( intval( $row['startTimeInSeconds'] ) < ( $backfill_end[ intval( $row['cs_user_id'] ) ] ?? 0 ) ){
                $this->log( 'INFO', 'Skipping notification, activity_id %d started before the end of its backfill', $activity_id );
                continue;
            }
            if( ! ActivityNotification::is_notifiable( $summary, $row['parent_activity_id'] ) ){
                $this->log( 'INFO', 'Skipping notification for activity_id %d (multisport leg or transition)', $activity_id );
                continue;
            }
            if( $require_ready && ! isset( $row['asset_id'] ) ){
                $this->log( 'INFO', 'Notification for activity_id %d waits for its FIT file', $activity_id );
                continue;
            }
            $by_user[ intval( $row['cs_user_id'] ) ][ $activity_id ] = $summary;
        }

        $sent = 0;
        foreach( $by_user as $cs_user_id => $activities ){
            if( ! $this->user_is_active( $cs_user_id ) ){
                $this->log( 'INFO', 'Skipping notification, cs_user_id %s inactive', $cs_user_id );
                continue;
            }
            // Claim each activity first: the FIT callback and the fallback task can run at the same time
            $claimed = array();
            foreach( $activities as $activity_id => $summary ){
                if( $this->sql->execute_query( sprintf( 'INSERT IGNORE INTO notifications_activities (activity_id, notification_id) VALUES (%d, 0)', $activity_id ) )
                    && $this->sql->connection->affected_rows == 1 ){
                    $claimed[ $activity_id ] = $summary;
                }
            }
            if( count( $claimed ) == 0 ){
                continue;
            }
            $notification_id = $this->notification_push_to_user( $cs_user_id, $claimed );
            $id_list = implode( ',', array_keys( $claimed ) );
            if( $notification_id > 0 ){
                $this->sql->execute_query( sprintf( 'UPDATE notifications_activities SET notification_id = %d WHERE activity_id IN (%s)', $notification_id, $id_list ) );
                $sent++;
            }else{
                // nothing delivered: release the claim so the fallback task can try again
                $this->sql->execute_query( sprintf( 'DELETE FROM notifications_activities WHERE notification_id = 0 AND activity_id IN (%s)', $id_list ) );
                $this->log( 'INFO', 'No valid notification for cs_user_id %s and activities %s', $cs_user_id, $id_list );
            }
        }
        return $sent;
    }

    /**
     *   Push to all the registered and enabled devices of the user.
     *   activities: activity_id => summary (activities.json + startTimeInSeconds), oldest first.
     *               Empty sends the generic text (push.php test).
     *   Returns one notification_id if at least one push was accepted, else false.
     */
    function notification_push_to_user($cs_user_id, $activities = array()){
        if( ! is_array( $activities ) ){
            // old signature: a single activity_id
            $activities = intval( $activities ) > 0 ? array( intval( $activities ) => array() ) : array();
        }
        $query = sprintf( 'SELECT * FROM notifications_devices WHERE cs_user_id = %d', $cs_user_id);
        $found = $this->sql->query_as_array( $query );
        $sample_notification_id = false;
        $collapse_id = count( $activities ) > 0 ? strval( max( array_keys( $activities ) ) ) : NULL;
        foreach( $found as $row ){
            $push_type = intval($row['push_type']);
            if( intval($row['enabled']) == 1 && $push_type>0){
                if( $push_type == 1 || $push_type == 2 ){
                    $msg = ActivityNotification::payload( array_values( $activities ), array_keys( $activities ), $row['units'] ?? 'metric', $push_type );
                    $one = $this->notification_push_to_device( $row['device_token'], $msg, $cs_user_id, $row['environment'] ?? NULL, $collapse_id );
                    if( intval($one) > 0 ){
                        $sample_notification_id = intval($one);
                    }
                }else{
                    $this->log( 'INFO', 'Skipping unknown push_type for device %s for user %s', $row['device_token'], $cs_user_id );
                }
            }else{
                $this->log( 'INFO', 'Skipping disabled device %s for user %s', $row['device_token'], $cs_user_id );
            }
        }
        return $sample_notification_id;
    }

    private $apns = NULL;
    /** The last push failed because APNs says its token is dead: no use trying again */
    public $notification_token_is_dead = false;

    function apns(){
        if( $this->apns === NULL ){
            $this->apns = new Apns( $this->api_config, $this->maintenance_writable_path( 'tmp' ) );
        }
        return $this->apns;
    }

    /**
     *   Push a message to one device. Records the result in `notifications` and disables
     *   the device when APNs says its token is dead.
     *   $expiration: when APNs gives up on it (epoch), default notification_expiration_hours.
     *   Return notification_id if APNs accepted it, else false.
     */
    function notification_push_to_device($device_token, $message, $cs_user_id, $environment = NULL, $collapse_id = NULL, $expiration = NULL)
    {
        if( $this->sandbox() && empty( $this->api_config['apn_allow_in_sandbox'] ) ){
            $this->log( 'SANDBOX', 'skipping push notification to %s for user %s', $device_token, $cs_user_id );
            return false;
        }
        $this->notification_token_is_dead = false;
        $apns = $this->apns();
        $missing = $apns->missing_config();
        if( count( $missing ) > 0 ){
            $this->log( 'INFO', 'Missing apn config %s, skipping push notification', implode( ', ', $missing ) );
            return false;
        }
        $hours = intval( $this->api_config['notification_expiration_hours'] ?? 24 );
        $expiration = $expiration ?? time() + 3600 * $hours;

        if( $this->verbose ){
            $this->log( 'INFO', 'Push to %s (%s): %s', $device_token, $environment ?? 'production', json_encode( $message ) );
        }
        $result = $apns->send( $device_token, $message, $environment, $collapse_id, $expiration );
        $status = $result['status'];

        $this->sql->insert_or_update( 'notifications', [ 'device_token' => $device_token, 'cs_user_id' => $cs_user_id, 'status' => $status, 'apnid' => $result['apns_id'] ?? '' ] );
        $notification_id = $this->sql->insert_id();

        if( $status == 200 ){
            $this->log( 'INFO', 'Successfully sent notification to %s apns-id %s', $device_token, $result['apns_id'] ?? '' );
            return $notification_id;
        }
        $this->log( 'WARNING', 'Failed to send notification to %s with status %d reason %s %s', $device_token, $status, $result['reason'] ?? '', $result['error'] ?? '' );
        if( Apns::is_dead_token( $status, $result['reason'] ) ){
            $this->log( 'INFO', 'Disabling device %s for user %s (%s)', $device_token, $cs_user_id, $result['reason'] ?? $status );
            $this->notification_token_is_dead = true;
            // push_type 0 means turned off in the app, with a token that works: not this one any more (McpNotices)
            $this->sql->execute_query( sprintf( "UPDATE notifications_devices SET enabled = 0, push_type = NULLIF(push_type, 0) WHERE device_token = '%s'", $this->sql->escape( $device_token ) ) );
        }
        return false;
    }

};
    
?>
