<?php
error_reporting(E_ALL & ~E_DEPRECATED);

/**
 *
 */
 
class sql_helper {
	var $connection;
	var $db_database = NULL;
	var $current_query = NULL;
	var $current_query_str = NULL;
	var $lasterror = NULL;
	
	var $readOnly = 0;	
	var $verbose = false;
    var $debug = false;

    // Columns whose values never go into a log line (verbose logs print the queries)
    var $secret_columns = array( 'userAccessToken', 'userAccessTokenSecret', 'server_token_hash', 'access_token', 'refresh_token' );
    // Values seen in those columns, to mask them in INSERT ... VALUES (...) too
    private $secret_values = array();
	
	var $fieldsInfo = NULL;
	var $tableInfo = NULL;
    //
    //	
    //	Constuctor and setup
    //
    //
    //
	function toString(){
		printf( "connection: %s<br />\n", $this->connection->info );
		printf( "database: %s<br />\n", $this->db_database );
		if( $this->current_query_str ){
			printf( "query str: %s<br />\n", $this->current_query_str );
		}
		if( $this->lasterror ){
			printf( "error: %s<br />\n", $this->lasterror );
		}
	}

	function printError(){
        if( $this->lasterror ){
            print( $this->toString() );
        }
	}

	static function get_instance() {
		static $instance;
		if( ! isset( $instance ) ){
			$instance = new sql_helper();
		}
		return( $instance );
	}
	
	function make_read_only(){
		$this->readOnly = 1;
	}
	function make_read_write(){
		$this->readOnly = 0;
	}
    /**
     *  $throw_on_error: throw a RuntimeException if the connection fails, for callers that can
     *  do without it. By default it ends the request (503) or the script (exit 1).
     */
	function __construct( $input, $db_key = 'database', $throw_on_error = false ) {
        if( is_array( $input ) ){
            $api_config = $input;
            $db = $api_config[$db_key];
        }else{
            $db = $input;
            include( 'config.php');
        }

		$this->db_database = $db;
		$this->db_username = $api_config['db_username'];
		$this->db_password = $api_config['db_password'];;
		
		// PHP 8.1+ defaults to throwing mysqli_sql_exception. The code relies on failed
		// queries returning false (and recording them via lasterror / error_* tables).
		mysqli_report(MYSQLI_REPORT_OFF);
		$this->connection = new mysqli($api_config['db_host'], $this->db_username, $this->db_password );
		if( $this->connection->connect_errno ){
			$message = "Could not connect to the database: ".$this->connection->connect_error;
			if( $throw_on_error ){
				throw new RuntimeException( $message );
			}
			if( PHP_SAPI == 'cli' ){
				// Non-zero exit: recorded in tasks.exec_status, and cronjob reports a failure
				fwrite( STDERR, $message.PHP_EOL );
				exit( 1 );
			}
			// A 503, not die()'s 200: Garmin only retries webhook pushes that fail,
			// so a 200 here would silently drop them (db restart, 2026-11-06)
			if( !headers_sent() ){
				http_response_code( 503 );
				header( 'Retry-After: 60' );
			}
			die( $message );
		};
		$this->fieldsInfo = NULL;
		$this->tableInfo = NULL;
		$this->connection->select_db( $this->db_database );
		$this->connection->query( "SET NAMES 'utf8' COLLATE 'utf8_unicode_ci'" );
	}
	
	function init_tableInfo( $force = false ){
		if( $this->fieldsInfo == NULL || $force == true ){
			$this->fieldsInfo = array();
			$this->tableInfo = array();
			$result = $this->connection->query( 'show tables' );
			if( $result ){
                while ($row = mysqli_fetch_row($result)) {
                    $this->tableInfo[ $row[0] ] = array();
                }
                foreach( $this->tableInfo as $table => $dummy ){
                    $info_f = $this->connection->query( "DESCRIBE `$table`" );

                    while( $row_f = mysqli_fetch_array( $info_f ) ){
                        $this->fieldsInfo[ $row_f[ 'Field' ] ] = $row_f[ 'Type' ];
                        $this->tableInfo[ $table ][ $row_f[ 'Field' ] ] = $row_f[ 'Type' ];
                    };		
                }
            }else{
                if( $this->verbose ){
                    print( "INFO: empty db".PHP_EOL );
                }
            }
		};
	}
    //
    //	
    //	Values conversions and processing
    //
    //
    //
	function value_to_timestamp( $value ){
		if( gettype( $value ) == 'string' ){
			return( strtotime( $value ) );
		};
		return( $value );
	}
    function time_from_sqldatetime( $sqldatetime ){
        if( gettype( $value ) == 'string' ){
            return strtotime( $value );
        }
        return $sqldatetime;
    }
    
	function value_to_sqldatetime( $value ){
		$timestamp = $value;
		if( gettype( $value ) == "string" ){
			$timestamp = strtotime( $value );
		}
		return( strftime( "%Y-%m-%d %H:%M:%S", $timestamp ) );
	}
	function value_to_sqldate( $value ){
		$timestamp = $value;
		if( gettype( $value ) == "string" ){
			$timestamp = strtotime( $value );
		}
		return( strftime( "%Y-%m-%d", $timestamp ) );
	}
	/**
	 *  Escape a value to use inside a quoted string in a query.
	 */
	function escape( $value ){
		return $this->connection->real_escape_string( is_array( $value ) ? json_encode( $value ) : (string)$value );
	}
	function format_sqlvalue( $field, $value ){
		$this->init_tableInfo();
		$rv = "";
		$type = $this->fieldsInfo[ $field ];
		$strtype = (strpos( $type , 'varchar' ) !== FALSE);
		if( $type == "date" ){
			$rv = $this->value_to_sqldate( $value );
		}elseif( $type == "datetime" ){
			$rv = $this->value_to_sqldatetime( $value );
		}elseif( $strtype ){
            $rv = $this->escape( $value );
		}elseif( is_numeric( $value ) ){
			$rv = $value;
		}else{
			$rv = $this->escape( $value );
		};
		if( !is_numeric( $value ) || $type == "datetime" || $strtype ){
			$rv = "'$rv'";
		};
        if( in_array( $field, $this->secret_columns ) && strlen( (string)$value ) >= 8 ){
            if( count( $this->secret_values ) > 1000 ){
                $this->secret_values = array();
            }
            $this->secret_values[ $this->escape( $value ) ] = true;
        }
		return( $rv );
	}

    /**
     *  Mask the values of $secret_columns in a log message: `col` = '...' anywhere,
     *  and values formatted by format_sqlvalue (INSERT ... VALUES lists).
     */
    function redact( $msg ){
        $cols = join( '|', array_map( function( $c ){ return preg_quote( $c, '/' ); }, $this->secret_columns ) );
        $msg = preg_replace( "/(`?\\b(?:$cols)`?\\s*=\\s*)'(?:[^'\\\\]|\\\\.)*'/", "\\1'***'", $msg );
        foreach( array_keys( $this->secret_values ) as $value ){
            $msg = str_replace( (string)$value, '***', $msg );
        }
        return $msg;
    }
	function fields_equal_values( $table, $row, $id_array = NULL, $separator = ", " ){
		if( $id_array == NULL ){
			$id_array = array_keys( $row );
		};
		$rv_a = array();
		$rv_f = array();
		$this->init_tableInfo();
		foreach( $id_array as $field ){
            if( isset( $this->tableInfo[ $table ][ $field ] ) ){
                array_push( $rv_a, sprintf( "`%s` = %s", $field, $this->format_sqlvalue( $field, $row[ $field ] ) ) );
            }
		}
		return( join( $separator, $rv_a ) );
	}
	function fields_and_values( $table, $row, $id_array = NULL ){
		if( $id_array == NULL ){
			$id_array = array_keys( $row );
		};
		$values_a = array();
		$values_f = array();
		$this->init_tableInfo();

		foreach( $id_array as $field ){
			if( isset( $this->tableInfo[ $table ][ $field ] ) ){
				array_push( $values_a, $this->format_sqlvalue( $field, $row[ $field ] ) );
				array_push( $values_f, sprintf( '`%s`', $field ) );
			};
		}
		return( array( 'fields' => join( ", ", $values_f), 'values' => join( ", ", $values_a ) ) );
	}

    //
    //
    //	Query Functions
    //
    //
	function query_as_structure( $query, $byfield, $allowmultiple = 0 ){
		$rv = array();
		$this->query_init( $query );
		while( $row = $this->query_next() ){
			if( ! isset( $row[ $byfield ] ) ){
				die( "can't index by $byfield , fields are: ".join(", ", array_keys( $row ) ) );
			};
			if( isset( $rv[ $row[ $byfield ] ] ) ){
                if( !$allowmultiple ){
					die( "can't index by $byfield , multiple values ".$row[ $byfield ] );
                }else{
                    array_push( $rv[ $row[ $byfield ] ],  $row );
                }
			}else{
                if($allowmultiple ){
                    $rv[ $row[ $byfield ] ] = array( $row );
                }else{
                    $rv[ $row[ $byfield ] ] = $row;
                }
			}
		};
		return( $rv );
	}
	function query_as_key_value( $query, $byfield, $valfield, $allowmultiple = 0 ){
		$rv = array();
		$this->query_init( $query );
		while( $row = $this->query_next() ){
			if( ! isset( $row[ $byfield ] ) ){
				die( "can't index by $byfield , fields are: ".join(", ", array_keys( $row ) ) );
			};
			if( isset( $rv[ $row[ $byfield ] ] ) ){
				if( !$allowmultiple )
					die( "can't index by $byfield , multiple values ".$row[ $byfield ] );
			}else{
				$rv[ $row[ $byfield ] ] = $row[ $valfield]; 
			}
		};
		return( $rv );
	}
	// $escape: HTML-escape cell values (and the values put in links) that come from the
	// table; a callable link returns its own HTML and must escape what it prints
	function query_as_html_table( $query, $links = NULL, $order = NULL, $escape = false ){
		$rv = "<table class=sqltable>\n";
		$this->query_init( $query );
		$titledone = false;
		$i=0;

        $key_order = NULL;
		while( $row = $this->query_next() ){
			if( ! $titledone ){
                if( $order ){
                    $all_keys = array_keys( $row );
                    $key_order = array();
                    
                    foreach( $order as $key ){
                        if( in_array( $key, $all_keys ) ){
                            array_push( $key_order, $key );
                        }
                    }
                    foreach( $all_keys as $key ){
                        if( ! in_array( $key, $key_order ) ){
                            array_push( $key_order, $key );
                        }
                    }
                }else{
                    $key_order = array_keys( $row );
                }
                $rv .= sprintf( "<tr><th>%s</th></tr>\n", join( '</th><th>',  $key_order) );
                $titledone = true;
			}
		  	$rowKey = $key_order;
		 	$rowVal = array();
            foreach( $key_order as $key ){
                $cellVal = $row[$key];
                if( isset( $links[ $key ] ) ){
                    if( is_callable( $links[$key] ) ){
                        $cellVal = $links[$key]( $row );
                    }else{
                        $text = $escape ? htmlspecialchars( (string)$cellVal, ENT_QUOTES ) : $cellVal;
                        $href = sprintf( $links[ $key ], $escape ? rawurlencode( (string)$cellVal ) : $cellVal );
                        $cellVal = sprintf( '<a href="%s">%s</a>', $escape ? htmlspecialchars( $href, ENT_QUOTES ) : $href, $text );
                    }
                }else if( $escape ){
                    $cellVal = htmlspecialchars( (string)$cellVal, ENT_QUOTES );
                }
                
                array_push( $rowVal, $cellVal );
            }
		  	if( $i % 2 == 0 ){
                $rv .= sprintf( "<tr><td>%s</td></tr>\n", join( '</td><td>', $rowVal ) );
		  	}else{
                $rv .= sprintf( "<tr class=odd><td>%s</td></tr>\n", join( '</td><td>', $rowVal ) );
		  	};
		  	$i++;
		}
		$rv .= "</table>\n";
		return( $rv );
	}

	function query_as_array( $query ){
		$rv = array();
		$this->query_init( $query );
		while( $row = $this->query_next() ){
			array_push( $rv, $row );
		};
		return( $rv );
	}
	function query_field_as_array( $query, $field ){
		$rv = array();
		$this->query_init( $query );
		while( $row = $this->query_next() ){
            if( isset( $row[ $field ] ) ){
                array_push( $rv, $row[ $field ] );
            }else{
                array_push( $rv, NULL );
            }
		};
		return( $rv );
	}
	function query_first_row( $query ){
		$this->query_init( $query );
        $rv = $this->query_next();
        $this->query_close();
        return $rv;
	}

    function log(){
        if( !isset( $this->start_ts ) ){
            $this->start_ts = microtime(true);
        }
        
        $args = func_get_args();
        $tag = array_shift( $args );
        $fmt = array_shift( $args );

        // No arguments: $fmt is the message itself (often a query), and a '%' in it
        // would make vsprintf throw a ValueError on PHP 8
        $msg = $this->redact( count( $args ) > 0 ? vsprintf( $fmt, $args ) : $fmt );
        if( $this->debug ){
            $bt = debug_backtrace();
            foreach( $bt as $frame ){
                #if( isset( $frame['class'] ) && $frame['class'] != 'sql_helper' ){
                printf( '  %s[%s] %s.%s'.PHP_EOL, basename($frame['file']), $frame['line'], $frame['class'], $frame['function'] );
                #}
            }
        }
        
        printf( "%s:%.3f: %s".PHP_EOL, $tag, microtime(true)-$this->start_ts, $msg );
    }
    
	function query_init( $query ){
		$this->current_query_str = $query; // for ref
		$this->lasterror = NULL;
        if( $this->verbose ){
            $this->log('EXECUTE', $query );
        }
		$this->current_query = $this->connection->query( $query );
        if( ! $this->current_query ){
			$this->lasterror = $this->connection->error;
            if( $this->verbose ){
                $this->log('ERROR', $this->connection->error );
            }
		};
		return( $this->current_query );
	}
	function query_next(){
		$rv = NULL;
		if( $this->current_query ){
			$rv = $this->current_query->fetch_array( MYSQLI_ASSOC );
			if( ! $rv ){
				$this->current_query = NULL;
			}else{
				foreach( $rv as $k => $v ){
					if( is_string( $v ) ) {
						$rv[$k] = stripslashes( $v );
					};
				}
			}
		};
		return( $rv );
	}
    function query_close(){
        if( $this->current_query ){
            $this->current_query->close();
            $this->current_query = NULL;
        }
    }
    //
    //
    // Update and modify data
    //
    //
	/**
	 *  The type of a column, from a schema definition or from DESCRIBE, comparable with each other:
	 *  without attributes like DEFAULT or AUTO_INCREMENT, which DESCRIBE doesn't report as part of the
	 *  type, and without integer display widths, which MySQL 8 no longer reports.
	 */
	function normalized_column_type( $def ){
		$type = strtoupper( trim( $def ) );
		if( preg_match( '/^[A-Z]+(\([^)]*\))?( UNSIGNED)?/', $type, $matches ) ){
			$type = $matches[0];
		}
		return preg_replace( '/^(TINYINT|SMALLINT|MEDIUMINT|INT|INTEGER|BIGINT)\(\d+\)/', '$1', $type );
	}
	function create_or_alter( $table, $defs, $rebuild = false, $temporary = false ){
        $this->init_tableInfo();
        $create = false;
        if( isset( $this->tableInfo[ $table ] ) ) {
            if( $rebuild == true  ){
                $query = sprintf( 'DROP TABLE `%s`', $table );
                $this->execute_query( $query );
                $create = true;
            };
        }else{
            $create = true;
        }

        if( $create ){
            $fulldefs = array();
            foreach( $defs as $col => $def ){
                array_push( $fulldefs, sprintf( '%s %s', $col, $def ) );
            }
            if( $temporary ){
                $query = sprintf( 'CREATE TEMPORARY TABLE `%s` (%s) DEFAULT CHARSET=utf8', $table, join( ',', $fulldefs ) );
            }else{
                $query = sprintf( 'CREATE TABLE `%s` (%s) ENGINE=INNODB DEFAULT CHARSET=utf8', $table, join( ',', $fulldefs ) );
            }
            $this->execute_query( $query );
        }else{
            foreach( $defs as $col => $def ){
                if( isset( $this->tableInfo[ $table ][ $col ] ) ){
                    $existing = $this->normalized_column_type( $this->tableInfo[ $table ][ $col ] );
                    $candidate = $this->normalized_column_type( $def );
                    if( $existing != $candidate ){
                        if( $this->verbose ){
                            $this->log( 'INFO', "%s.%s: [%s] != [%s]", $table, $col, $existing, $candidate );
                        }
                        // Keep the rest of the definition, such as AUTO_INCREMENT or DEFAULT: CHANGE COLUMN replaces it all
                        $query = sprintf( 'ALTER TABLE `%s` CHANGE COLUMN `%s` `%s` %s', $table, $col, $col, str_replace( ' PRIMARY KEY', '', $def ) );
                        $this->execute_query( $query );
                    }
                }else{
                    $query = sprintf( 'ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $col, $def );
                    $this->execute_query( $query );
                }
            }
        }
        $this->init_tableInfo( true ); //reload fields as it could have changed

	}

	function insert_or_update( $table, $row, $id_array = array() ){
        $result = true;
        
		if( count( $id_array ) > 0 ){
			$exists = $this->row_exists( $table, $row, $id_array );
		}else{
			$exists = 0;
		}
		if( $exists ){
			if( $this->row_needs_update( $table, $row, $id_array ) ){
				$query = sprintf( "UPDATE `%s` SET %s WHERE %s LIMIT 1;", 
                                  $table,
                                  $this->fields_equal_values( $table, $row ), 
                                  $this->fields_equal_values( $table, $row, $id_array, " AND " ) );
			}else{
                if( $this->verbose ){
                    $this->log( 'SKIP', 'row unchanged, skipping UPDATE `%s` WHERE %s',  $table, $this->fields_equal_values( $table, $row, $id_array, " AND " ) );
                }
            }
		}else{
			$split = $this->fields_and_values( $table, $row );
			$query = sprintf( 'INSERT INTO `%s` (%s) VALUES (%s);', $table, $split[ 'fields' ], $split[ 'values' ] );			
		};
		if( isset( $query ) ){
			$result = $this->execute_query( $query );
		};
        return $result;
	}

    function insert_id() {
        return $this->connection->insert_id;
    }
	function execute_query( $query ){
		$result = true;
		if( $this->readOnly ){
            $this->log('READONLY', $query );
		}else{
			if( $this->verbose ){
                if( strlen( $query ) > 256 ){
                    $this->log('EXECUTE', '%s [...] %s', substr( $query, 0, 128 ), substr( $query, strlen( $query ) - 128 ) );
                }else{
                    $this->log('EXECUTE', '%s', $query );
                }
			};
			$this->current_query_str = $query;
			$result = $this->connection->query( $query );
			if( ! $result ) {
				$this->lasterror = $this->connection->error;
				if( $this->verbose ){
                    $this->log('ERROR', $this->lasterror );
				}
			};
		}
		return( $result );
	}

	function ensure_field( $db, $field, $def ){
		if( !$this->query_init( sprintf('select %s from %s', $field, $db ) ) ){
			$this->execute_query( sprintf( 'ALTER TABLE %s ADD %s %s', $db, $field, $def ) );
		}
	}


    //
    //
    // Helper to query info about data
    //
    //
	function row_exists( $table, $row, $id_array = array() ){
		$query = sprintf( "SELECT * FROM %s WHERE %s", $table, $this->fields_equal_values( $table, $row, $id_array, " AND " ) );
		$exists = $this->query_as_array( $query );
		return( isset( $exists ) && count( $exists ) > 0 );
	}
	function row_needs_update( $table, $row, $id_array = array() ){
		$query = sprintf( "SELECT * FROM %s WHERE %s", $table, $this->fields_equal_values( $table, $row, $id_array, " AND " ) );
		$rows = $this->query_as_array( $query );
		$needs_update = false;
		if( isset( $rows ) && count( $rows ) > 0 ){
			foreach( $rows as $db_row ){
				foreach( $db_row as $key => $val ){
					if( isset( $row[ $key ] ) && $row[ $key ] != $val ){
						$needs_update = true;
                    }
				}
			}
		}else{
			$needs_update = true;
		}
		return(  $needs_update );
	}

	function min_value( $table, $field, $where ="" ){
		$maxfield = sprintf( "min(%s)", $field );
		$query = sprintf( "SELECT %s FROM %s %s LIMIT 1", $maxfield, $table, $where ) ;
		$res = $this->query_first_row( $query );
		return( $res[ $maxfield ] );
	}
	function max_value( $table, $field, $where ="" ){
		$maxfield = sprintf( "max(%s)", $field );
		$query = sprintf( "SELECT %s FROM %s %s LIMIT 1", $maxfield, $table, $where ) ;
		$res = $this->query_first_row( $query );
		return( $res[ $maxfield ] );
	}
	function count_rows( $table, $where = "" ){
		$countfield = "count(*)";
		$query = sprintf( "SELECT %s FROM %s %s LIMIT 1", $countfield, $table, $where ) ;
		$res = $this->query_first_row( $query );
		return( $res[ $countfield ] );
	}
    /**
     *  Add an index (or the primary key, $name 'PRIMARY') to an existing table if it has no
     *  index of that name. create_or_alter() only knows single-column definitions, so
     *  composite keys go through here. Returns true when it added the index.
     */
    function ensure_index( $table, $name, $columns, $unique = false ){
        $query = sprintf( "SHOW INDEX FROM `%s` WHERE Key_name = '%s'", $table, $this->connection->real_escape_string( $name ) );
        $existing = $this->query_as_array( $query );
        if( count( $existing ) > 0 ){
            return false;
        }
        $cols = join( ',', array_map( function( $c ){ return "`$c`"; }, $columns ) );
        if( $name == 'PRIMARY' ){
            $query = sprintf( 'ALTER TABLE `%s` ADD PRIMARY KEY (%s)', $table, $cols );
        }else{
            $query = sprintf( 'ALTER TABLE `%s` ADD %s `%s` (%s)', $table, $unique ? 'UNIQUE INDEX' : 'INDEX', $name, $cols );
        }
        return $this->execute_query( $query );
    }

	function table_exists( $table ){
        $rv = false;
		$query = sprintf( "SHOW TABLE STATUS like '%s'", $table );
		$stmt = $this->connection->prepare( $query );
        if( $this->verbose ){
            $this->log( "EXECUTED", $query );
        }
        if( $stmt ){
            $stmt->execute();
            $stmt->store_result();
            $rv = $stmt->num_rows()==1;
            $stmt->close();
        }else{
            if( $this->verbose ){
                $this->log( "ERROR", $this->connection->error );
            }
        }
        return $rv;
	}
};
?>
