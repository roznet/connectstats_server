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
 * 
 */

include_once( dirname( __DIR__, 1 ) ) . '/api/sql_helper.php';


$debug = isset( $_GET['debug'] );

if( isset( $_GET['id'] ) ){
    include('config_bugreport.php');

    
    $id = intval( $_GET['id'] );
    if( $id > 0 ){
        $sql = new sql_helper($bug_config);
        $bug_data_directory = $bug_config['bug_data_directory'];

        $row = $sql->query_first_row( "SELECT * FROM gc_bugreports WHERE id = $id" );
        if( $row ){
            $stored = (string)( $row['filename'] ?? '' );
            // The stored name must stay inside the bug data directory
            $safe = $stored !== '' && strpos( $stored, '..' ) === false && substr( $stored, 0, 1 ) != '/' && preg_match( '#^[A-Za-z0-9_./-]+$#', $stored );
            if( isset( $_GET['review'] ) ){
                // The text the admin read on list.php, and only that one
                include_once( 'review.php' );
                $review = ReportReview::build( $row, $safe ? sprintf( '%s/%s', $bug_data_directory, $stored ) : '' );
                header('Content-Type: text/plain;charset=utf-8');
                if( is_string( $_GET['review'] ) && hash_equals( $review['code'], $_GET['review'] ) ){
                    print( $review['text'] );
                }else{
                    http_response_code( 409 );
                    print( "Not the reviewed text: read the report again, its page has the new code\n" );
                }
            }else if( isset( $_GET['zip'] ) && ! $safe ){
                header('HTTP/1.1 404 Resource not found');
            }else if( isset( $_GET['zip'] ) ){
                $filename = basename( $stored );
                $path = sprintf( '%s/%s', $bug_data_directory, $stored );
                header('Content-Type: application/octet-stream');
                header(sprintf('Content-Disposition: attachment; filename=%s', $filename ));
                header("Content-Description: File Transfer");
                header("Content-type: application/octet-stream");
                header("Content-Disposition: attachment; filename=\"".$filename."\"");
                readfile( $path );
            }else{
                header('Content-Type: application/json;charset=utf-8');
                header('X-Content-Type-Options: nosniff');
                print( json_encode( $row ) );
            }
        }else{
            header('HTTP/1.1 404 Resource not found');
        }
    }else{
        header('HTTP/1.1 400 bad request');
    }
}else{
    header('HTTP/1.1 400 bad request');
}

?>
