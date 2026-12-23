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

include_once( dirname( __DIR__, 1 ) ) . '/api/sql_helper.php';
include_once( 'review.php' );

/** HTML-escape a value from a bug report, hidden characters made visible: anyone can send anything */
function h( $value ){
    return htmlspecialchars( ReportReview::visible_line( $value ), ENT_QUOTES );
}

class BugReport {

    function __construct(){
				include( 'config_bugreport.php' );

				$this->sql = new sql_helper( $bug_config );
				$this->bug_data_directory = $bug_config['bug_data_directory'];
    }
    
    function links(){
        print '<table class="linktable"><tr><td><a href="list?nonblank=1">nonblank</a></td><td><a href="list?needreply=1">need reply</a></td><td><a href="list?all=1">all</a></td><td><a href="list?errors=1">errors</a></td></tr></table>';
    }


    function email_url( $row ){
        $sub = sprintf( "Re: %s BugReport [%d]", $row['applicationName'], $row['id'] );
        $body = sprintf( "\nDescription: %s\nEmail: %s\nVersion: %s\nPlatform: %s\nDate: %s\nId: %d\n", $row['description'], $row['email'], $row['version'], implode( ' ', array( $row['systemName'], $row['systemVersion'], $row['platformString'] ) ), $row['updatetime'], $row['id'] );
        // Typed by anyone: `x@y.z?bcc=...` would add recipients to the reply. An invalid one is still in the body
        $to = filter_var( $row['email'], FILTER_VALIDATE_EMAIL ) ? str_replace( '%40', '@', rawurlencode( $row['email'] ) ) : '';
        return sprintf( 'mailto:%s?subject=%s&body=%s', $to, rawurlencode($sub), rawurlencode($body) );
    }
    function reply_link($row){
        $url = $this->email_url( $row );
        return sprintf( '<a href="?reply=%d">Reply</a>', $row['id'] );
    }

    function email_link($row){
        $url = $this->email_url( $row );
        return sprintf( '<a href="?reply=%d">%s</a>', $row['id'], h( $row['email'] ) );
    }

    /** The report's zip, or '' if its stored name would leave the bug data directory */
    function file_path_for_row( $row ){
        $name = (string)( $row['filename'] ?? '' );
        if( $name === '' || strpos( $name, '..' ) !== false || substr( $name, 0, 1 ) == '/' || ! preg_match( '#^[A-Za-z0-9_./-]+$#', $name ) ){
            return '';
        }
        return sprintf( '%s/%s', $this->bug_data_directory, $name );
    }

    function pretty_file_size( $size ){
        if ($size >= 1073741824)
        {
            $rv = number_format($size / 1073741824, 2) . ' GB';
        }
        elseif ($size >= 1048576)
        {
            $rv = number_format($size / 1048576, 2) . ' MB';
        }
        elseif ($size >= 1024)
        {
            $rv = number_format($size / 1024, 2) . ' KB';
        }
        else
        {
            $rv = $size . ' b';
        }

        return $rv;
    }

    function class_bugreport( $txt ){
        $rv = $txt;

        $line_class = array(
            '[GCAppDelegate application:didFinishLaunchingWithOptions:] ===========' => 'bugreport_start',
            '[GCWebConnect log:stage:]' => 'bugreport_web',
            'W WARN:' => 'bugreport_warn',
            'E ERR :' => 'bugreport_err'
        );

        foreach( $line_class as $def => $class ){
            if( strpos( $txt, $def ) !== false ){
                return $class;
            }
        }
        return 'bugreport_info';
    }

    function bugreport_line_parse( $txt ){
        $line = NULL;
        if( preg_match( '/([0-9]+-[0-9]+-[0-9]+ [:.0-9]+) ([:0-9a-f]+) [-EW] (INFO|ERR |WARN):([A-Za-z0-9.+]+):([0-9]+):([^;]+); (.*)/', $txt, $matches ) ){
            $line = array(
                'time' => $matches[1],
                'pid' => $matches[2],
                'level' => $matches[3],
                'filename' => $matches[4],
                'line' => $matches[5],
                'method' => $matches[6],
                'message' => $matches[7],
                'raw' => $txt
            );
        }else if( preg_match( '/([0-9]+-[0-9]+-[0-9]+ [:.0-9]+) ([:0-9a-f]+) [-EW] (INFO|ERR |WARN):([A-Za-z0-9.+]+):([0-9]+):([-+]\[[^\]]+\])(.*)/', $txt, $matches ) ){
            $line = array(
                'time' => $matches[1],
                'pid' => $matches[2],
                'level' => $matches[3],
                'filename' => $matches[4],
                'line' => $matches[5],
                'method' => $matches[6],
                'message' => $matches[7],
                'raw' => $txt
            );
        }
        
        return $line;
    }
    
    function bugreport_line_are_duplicates( $line, $prev_line ){
        if( $line == NULL || $prev_line == NULL ){
            return false;
        }

        return( $line['level'] == $prev_line['level'] && $line['method'] == $prev_line['method'] && $line['message'] == $prev_line['message'] );
    }
    
    function bugreport_line_format( $line, $is_compact ){
        if( $line ){
            if( $is_compact ){
                $prefix = sprintf( '%s', $line['time'] );
                $type   = $line['level'];
                $url = sprintf( 'https://github.com/roznet/connectstats/blob/main/ConnectStats/src/%s#L%s', $line['filename'], $line['line'] );
                $method = $line['method'];
                if( strpos( $method, '[' ) === false ){
                    // objective c method include class, otherwise add file in compact mode
                    $method = sprintf( '%s.%s', pathinfo($line['filename'], PATHINFO_FILENAME), $method );
                }
                $source = sprintf( '<a href="%s" class="method">%s</a>', $url, $method );
                $class = $this->class_bugreport( $line['raw'] );
                return sprintf( '<td class="line_prefix">%s</td><td class="%s">%s</td><td class="line_source">%s</td><td class="%s">%s</td>', $prefix, $class, $type, $source, $class, $line['message'] );
            }else{
                $prefix = sprintf( '%s %s', $line['time'], $line['pid'] );
                $type   = $line['level'];
                $url = sprintf( 'https://github.com/roznet/connectstats/blob/main/ConnectStats/src/%s#L%s', $line['filename'], $line['line'] );
                $source = sprintf( '<a href="%s" class="method">%s:%s</a>', $url, $line['filename'], $line['line'] );
                $class = $this->class_bugreport( $line['raw'] );
                return sprintf( '<td class="line_prefix">%s</td> <td class="%s">%s</td> <td class="line_source">%s</td><td class="%s"><div class="method">%s</div> %s</td>', $prefix, $class, $type, $source, $class, $line['method'], $line['message'] );
            }
        }
    }
    
    function url_github_code( $txt ){
        if( preg_match( '/(- INFO|E ERR |W WARN):([A-Za-z0-9.+]+):([0-9]+):/', $txt, $matches ) ){
            $filename = $matches[2];
            $number = $matches[3];
						
            $url = sprintf( 'https://github.com/roznet/connectstats/blob/main/ConnectStats/src/%s#L%s', $filename, $number );
            #$url = sprintf( "javascript:github('%s',%s')", $filename, $number );
            $txt = str_replace( sprintf( ':%s:%s:', $filename, $number ), sprintf( ':<a href="%s">%s:%s</a>:', $url, $filename, $number ), $txt );
        }
        return $txt;
    }
		
    /**
     *  All the text of the report, as export?review=<code> gives it to an agent: nothing is left out
     *  without saying so. Highlighted: hidden characters, and log lines the app doesn't write like that.
     */
    function show_review( $row, $fn ){
        $review = ReportReview::build( $row, $fn );
        print '<h3>Full text</h3>';
        printf( '<p>This is exactly what an agent gets, and only with this code: <code>/bugreport %d %s</code><br/>If the report changes, so does the code.</p>', $row['id'], $review['code'] );
        $lines = explode( "\n", rtrim( $review['text'], "\n" ) );
        $html = array();
        $odd = array();
        $in_log = false;
        foreach( $lines as $i => $line ){
            $sent = strncmp( $line, '| ', 2 ) == 0;
            if( ! $sent ){
                $in_log = $line == 'content:' && preg_match( '/\.log$/i', $lines[$i-1] ?? '' );
            }
            $text = preg_replace( '/\[(?:U\+[0-9A-F]{4,6}|byte [0-9A-F]{2}|[0-9]+ blanks|[0-9]+ empty lines)\]/', '<mark>$0</mark>', htmlspecialchars( $line ) ) ?? htmlspecialchars( $line );
            if( $sent && $in_log && trim( $line ) != '|' && ! ReportReview::is_log_line( substr( $line, 2 ) ) ){
                $odd[] = $i + 1;
                $text = sprintf( '<span class="not_log" id="L%d">%s</span>', $i + 1, $text );
            }else if( ! $sent ){
                $text = sprintf( '<b>%s</b>', $text );
            }
            $html[] = $text;
        }
        if( count( $odd ) > 0 ){
            $review['warnings'][] = sprintf( '%d log lines are not in the format of the app (highlighted; they can be the rest of a long message)', count( $odd ) );
        }
        if( count( $review['warnings'] ) > 0 ){
            print '<ul class="warnings">';
            foreach( $review['warnings'] as $warning ){
                printf( '<li>%s</li>', htmlspecialchars( $warning ) );
            }
            print '</ul>';
        }
        if( count( $odd ) > 0 ){
            print '<p>Go to:';
            foreach( array_slice( $odd, 0, 40 ) as $n ){
                printf( ' <a href="#L%d">%d</a>', $n, $n );
            }
            print count( $odd ) > 40 ? ' ...</p>' : '</p>';
        }
        if( $fn && is_file( $fn ) ){
            $zip = new ZipArchive();
            if( $zip->open( $fn, ZipArchive::RDONLY ) === true ){
                print '<p>Files:';
                for( $i = 0; $i < min( $zip->numFiles, ReportReview::MAX_ENTRIES ); $i++ ){
                    $info = $zip->statIndex( $i );
                    printf( ' <a href="?id=%d&amp;file=%s">%s</a> [%s]', $row['id'], htmlspecialchars( rawurlencode( $info['name'] ), ENT_QUOTES ), h( $info['name'] ), $this->pretty_file_size( $info['size'] ) );
                }
                print $zip->numFiles > ReportReview::MAX_ENTRIES ? sprintf( ' and %d more</p>', $zip->numFiles - ReportReview::MAX_ENTRIES ) : '</p>';
                $zip->close();
            }
        }
        printf( '<pre class="review">%s</pre>', join( "\n", $html ) );
    }

    function show_one_for_id($id){
        $id = intval( $id );
        $row = $this->sql->query_first_row( "SELECT * FROM gc_bugreports WHERE id = $id" );
        $other = $this->sql->query_first_row( sprintf( "SELECT COUNT(*) as n FROM gc_bugreports WHERE commonid=%d", $row['commonid'] ));
        print '<table>';
        print '<tr><td><h4>Application</h4></td><td>';
        print h( $row['applicationName'].' '.$row['version'] );
        print '</td></tr><tr><td><h4>Description</h4></td><td class="typed">';
        print htmlspecialchars( ReportReview::visible( $row['description'] ) );
        print '</td></tr><tr><td><h4>Email</h4></td><td>';
        print $this->email_link($row);
        if( isset( $row['replied'] ) ){
            printf( ' replied %s', h( $row['replied'] ) );
        }
        $fn = $this->file_path_for_row( $row );
        print '</td></tr><tr><td><h4>System</h4></td><td>';
        print h( implode( ' ', array( $row['systemName'], $row['systemVersion'], $row['platformString'] ) ) );
        print '</td></tr><tr><td><h4>linked errors</h4></td><td>';
        printf ('<a href="list?commonid=%d">%d reports</a>', $row['commonid'], $other['n'] );
        printf( '</td></tr><tr><td><h4>File</h4></td><td><a href="export?id=%d&zip">%s</a>%s',$id,h($fn), PHP_EOL);
        print '</td></tr></table>';
        if( ! isset( $_GET['file'] ) ){
            $this->show_review( $row, $fn );
            return;
        }
        printf( '<p><a href="list?id=%d">Back to the full text</a>. This view is for reading a log or a database, not for reviewing a report.</p>', $id );
        $content = '';
        if( $fn && file_exists( $fn ) ){
            $z = new ZipArchive($fn);
            if ($z->open($fn)) {
                if($z->numFiles > 1 ){
                    printf( '<table class="list_files">'.PHP_EOL );
                    for($i=0;$i<$z->numFiles;$i++){
                        $info=$z->statIndex($i); 
                        $fn = $info['name'];
                        $size = $info['size'];
												
                        printf('<tr><td><a href="?id=%d&amp;file=%s">%s</a></td><td>[%s]</td></tr>'.PHP_EOL,$id,h(rawurlencode($fn)),h($fn),$this->pretty_file_size($size));
                    }
                    printf( '</table>'.PHP_EOL );
                }

								
                $file = 'bugreport.log';
                if(isset($_GET['file']) && is_string($_GET['file'])){
                    $file = $_GET['file'];
                }
                // Printed and used in links below; the raw name is only passed to the zip
                $file_html = h( $file );
                $file_url = h( rawurlencode( $file ) );
								
                $ext = pathinfo($file, PATHINFO_EXTENSION);
                $is_db = ($ext == 'db' );
                $is_bugreport = ($file == 'bugreport.log');
                $is_raw = isset( $_GET['raw'] );
                $is_compact = !isset( $_GET['full'] );
                if( $is_bugreport ){
                    printf( '<table class="linktable">'.PHP_EOL.'<tr><td><h3>%s</h3></td>'.PHP_EOL, $file_html );
                    if( $is_raw ){
                        printf( '<td><a href="?id=%d&amp;file=%s">color</a></td>',$id, $file_url );
                    }else{
                        printf( '<td><a href="?id=%d&amp;file=%s&amp;raw=1">raw</a></td>',$id, $file_url );
                        if( $is_compact ){
                            printf( '<td><a href="?id=%d&amp;file=%s&amp;full=1">full</a></td>',$id, $file_url );
                        }else{
                            printf( '<td><a href="?id=%d&amp;file=%s">compact</a></td>',$id, $file_url );
                        }
                    }
                    printf( '</tr></table>'.PHP_EOL);
                }else{
                    printf( '<h3>%s</h3>'.PHP_EOL,$file_html);
                }
								
                if($is_db){
                    // The extracted copy is named after the entry: only a plain file name
                    if( ! preg_match( '/^[A-Za-z0-9_.-]+$/', basename( $file ) ) ){
                        exit("invalid file name\n");
                    }
                    $outname = sprintf( '%s/sqlite/%d_%s', $this->bug_data_directory, $id, basename( $file ) );
                    if( ! file_exists( $outname ) || isset($_GET['force_extract'])){
                        $fo = fopen( $outname, 'w');
                        $fp = $z->getStream($file);

                        if(!$fp) exit("failed\n");
                        while (!feof($fp)) {
                            fwrite( $fo, fread($fp, 2) );
                        }
												
                        fclose($fp);
                    }
                }else{
                    $fp = $z->getStream($file);

                    if(!$fp) exit("failed\n");
                    while (!feof($fp)) {
                        $txt = fread($fp, 2);
                        $content .= $txt;
                    }
										
                    fclose($fp);

                }
                // Nothing hidden in the views below either
                $content = ReportReview::visible( $content );
                if($is_db){
                    $extract_url = sprintf( '?id=%d&amp;file=%s&amp;force_extract=1', $id, $file_url );
                    print( '<pre>' );
										$backurl =  $_SERVER['REQUEST_URI'];
                                        if( substr( $this->bug_data_directory, 0, 1 ) == '/' ){
                                            $phpliteurl = sprintf( '%s/sqlite/%d_%s', $this->bug_data_directory, $id, $file, $file );
                                        }else{
                                            $phpliteurl = sprintf( '../%s/sqlite/%d_%s', $this->bug_data_directory, $id, $file, $file );
                                        }
                                        print( h( $phpliteurl ).PHP_EOL );
                    printf( '%s [<a href="%s">re-extract</a> %s]'.PHP_EOL, $file_html, $extract_url, h( $outname ) );
                    print( '</pre>' );
                }else if( $is_bugreport ){
                    $lines = explode( "\n", $content );
                    if( $is_raw ){
                        print( '<ul class="bugreport_line">'.PHP_EOL );
                    }else{
                        print( '<table class="bugreport_line">'.PHP_EOL );
                    }
                    $prev_line = NULL;
                    $prev_line_count = 0;
                    foreach( $lines as $line ){
                        $raw = htmlspecialchars($line);
                        if( $is_raw ){
                            printf( '<li>%s</li>'. PHP_EOL,  $raw );
                        }else{
                            $line =  $this->bugreport_line_parse( $raw );
                            if( $this->bugreport_line_are_duplicates( $line, $prev_line ) ){
                                $prev_line_count += 1;
                            }else{
                                if( $prev_line_count > 1 && $prev_line){
                                    $prev_line['method'] .= sprintf( ' <b>[REPEATED %d]</b>', $prev_line_count );
                                    // Not in $raw: it is still needed below, for a line that isn't in the format
                                    printf('<tr class="bugreport_line">%s</tr>' . PHP_EOL, $this->bugreport_line_format($prev_line, $is_compact));
                                }
                                if ($line) {
                                    $raw = $this->bugreport_line_format($line, $is_compact);
                                    printf('<tr class="bugreport_line">%s</tr>' . PHP_EOL,  $raw);
                                }else if( trim( $raw ) !== '' ){
                                    printf('<tr class="bugreport_line"><td colspan="5" class="not_log">%s</td></tr>' . PHP_EOL,  $raw);
                                }
                                $prev_line_count = 0;
                            }
                            $prev_line = $line;
                        }
                    }
                }else{
                    print( '<pre>' );
                    print( htmlspecialchars($content) );
                    print( '</pre>' );
                }
            }else{
                printf("Failed to open report file %s",h($row['filename']));
            }
        }else{
            printf("Missing report file %s",h($row['filename']));
        }
    }

    function summary_with_errors(){
        $query = $this->summary_query();
        $all = $this->sql->query_as_array($query);
        $i=0;
				
        foreach( $all as $one){
            $row = $one;
            $content = '';
            $errors = '';
            $fn = $this->file_path_for_row($row);
            if( $fn && file_exists( $fn ) ){
                $z = new ZipArchive();
                if ($z->open($fn)) {
                    $file = 'bugreport.log';
                    if(isset($getargs['file'])){
                        $file = $getargs['file'];
                    }
										
                    $fp = $z->getStream($file);
                    if(!$fp) exit("failed\n");
										
                    while (!feof($fp)) {
                        $content .= fread($fp, 2);
                    }
										
                    fclose($fp);
                    $lines = explode( "\n", ReportReview::visible( $content ) );
                    $last_line = NULL;
                    $last_line_message = NULL;
                    $last_line_repeat_count = 0;
                    foreach( $lines as $line ){
                        if( strpos( $line, 'E ERR')!==FALSE) {
                            $line_message = substr( $line, strpos( $line, 'E ERR' ) );
                            if( $last_line_message == $line_message ){
                                $last_line_repeat_count += 1;
                                $last_line = $line; // keep the time stamp going
                            }else{
                                if( $last_line_repeat_count > 1 ){
                                    $errors .= sprintf( '%s [REPEATED %d]'.PHP_EOL, htmlspecialchars($last_line), $last_line_repeat_count );
                                }
                                $errors .= htmlspecialchars( $line ).PHP_EOL;

                                $last_line = $line;
                                $last_line_message = $line_message;
                                $last_line_repeat_count = 0;
                            }
                        }
                    }
                }
            }
            if($errors){
                $class="";
                if($i %2==0){
                    $class="class=odd";
                }
                $i++;
                $fn = $this->file_path_for_row($row);
                
                printf( '<table class=sqltable width="90%%"><tr %s><td width="3%%">', $class);
                printf( '<a href="list?id=%d">%d</a>', $one['id'], $one['id']);
                print(  '</td><td>' );
                printf( '<a href="list?commonid=%d&errors=1">%d</a>',  $one['commonid'], $one['commonid']);
                print(  '</td><td>');
                print(  h( implode( ' ', array( $row['systemName'], $row['systemVersion'], $row['platformString'], $row['version'] ) ) ) );
                print(  '</td><td>' );
                printf( '%s', h( $row['updatetime'] ) );
                print(  '</td><td>');
                print(  h( $row['email'] ) );
                if( $row['replied'] ){
                    printf( ' [Replied %s]', h( $row['replied'] ) );
                }
                print(  '</td><td>');
                print(  htmlspecialchars( ReportReview::visible( $row['description'] ) ) );
                print(  '</td></tr></table>'.PHP_EOL);
                print(  '<pre>'.$errors.'</pre>');
            }
        }
    }

    function summary_query(){
        if( isset( $this->args['commonid'] ) ){
            $query = sprintf('SELECT * FROM gc_bugreports WHERE commonid=%d ORDER BY updatetime DESC', $this->args['commonid'] );
        }else if(isset($this->args['all'])){
            $query = sprintf( 'SELECT * FROM gc_bugreports ORDER BY updatetime DESC LIMIT %d', $this->limit );;
        }else if(isset($this->args['needreply'])){
            $query = sprintf( "SELECT * FROM gc_bugreports WHERE description != '' AND email != '' AND ISNULL(replied) ORDER BY updatetime DESC LIMIT %d", $this->limit );
        }else{
            $query = sprintf( "SELECT * FROM gc_bugreports WHERE description != '' OR email != '' ORDER BY updatetime DESC LIMIT %d", $this->limit );
        }
        return $query;
    }
    
    function summary_table(){
        $query = $this->summary_query();
        
        $order = array( 'id', 'commonid', 'updatetime', 'replied', 'version', 'email', 'description', 'systemVersion', 'platformString' );
        $email_fn = function($row){
            return $this->email_link( $row );
        };
        $links = array( 'email'=>$email_fn, 'id'=>'list?id=%d', 'commonid'=>'list?commonid=%d' );
        foreach( array( 'version', 'description', 'systemVersion', 'platformString' ) as $field ){
            $links[$field] = function( $row ) use ( $field ){ return h( $row[$field] ); };
        }
        print $this->sql->query_as_html_table( $query, $links, $order, true );
    }

    function redirect_reply(int $id){
        if( $id > 0 ){
            $row = $this->sql->query_first_row( "SELECT * FROM gc_bugreports WHERE id = $id" );
            if( $row ){

                $link = $this->email_url($row);
                if( $link ){
                    $this->sql->execute_query( sprintf( 'UPDATE gc_bugreports SET replied = NOW() WHERE id = %d', $id ) );
                }
                header( sprintf( 'location: %s', $link ) );
                die;
            }
        }
    }
		
    function run( $getargs ){
        $this->args = $getargs;
				
        $this->links();

        if( isset( $getargs['limit'] ) ){
            $this->limit = intval( $getargs['limit'] );
        }else{
            $this->limit = 64;
        }
				
        if(isset($getargs['id'])){
            $id = $getargs['id'];
            $this->show_one_for_id($id);
        }else if(isset($getargs['errors'])){
            $this->summary_with_errors();
        }else{
            $this->summary_table();
        }
    }
}

$bugreport = new BugReport();

if( isset( $_GET['reply'] ) ){
    $bugreport->redirect_reply(intval($_GET['reply']));
}
?>

<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
		<head>
				<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
				<title>Bug Reports</title>
				<style>
				 body {
						 font-family: Verdana, Arial, Helvetica, sans-serif;
						 font-size: small;
				 }
				 h4 {
						 margin-top:0;margin-bottom:0
				 }
				 p {
						 margin-left:20px;
				 }
				 table.bugreport_line  { list-style-type:none; padding: 0; font-family: monospace; overflow-y: hidden; white-space: nowrap;  }
				 ul.bugreport_line { list-style-type:none; padding: 0; font-family: monospace; overflow-y: hidden; white-space: nowrap;  }
				 td.bugreport_info { color: black; font-family: monospace; }
				 td.bugreport_warn { color: green;  font-family: monospace; }
				 td.bugreport_start { color: black; font-family: monospace; font-weight: bold; }
				 td.bugreport_err  { color: red;  font-family: monospace; font-weight: bold; }
				 td.bugreport_web  { color: blue;  font-family: monospace; }
				 .not_log, mark { background-color: #ffe08a; color: black; }
				 td.not_log { font-family: monospace; white-space: pre-wrap; }
				 td.typed { white-space: pre-wrap; }
				 ul.warnings { color: #b00000; font-weight: bold; }
				 pre.review { white-space: pre-wrap; overflow-wrap: anywhere; font-size: small; }
				 td.line_prefix { color: darkgray;  font-family: monospace; }
				 td.line_source { color: darkgray;  font-family: monospace; }
				 td.list_files { font-family: monospace; }
				 .method { display: inline; color: slategray; }
				 .method  a:any-link { color: slategray; }
				 .linktable a:any-link { color: blue; }
				 /****************************************************************
					*	sql tables
					****************************************************************/
				 table.sqltable th, table.sqltable td, table.sqltable{
						 border-collapse: collapse;
						 border-color:gray;
						 border-style:solid;
						 border-width: 1px 1px 1px 1px;
						 padding-bottom:1px;
						 font-size:x-small;
				 }
				 table.sqltable{
						 margin-bottom: 0.5em;
				 }
				 table.sqltable th {
						 background-color:#336666;
						 color:#66FFFF;
				 }
				 table.sqltable tr {
 						 background-color:#33FFCC;
				 }
				 table.sqltable tr.odd {
						 background-color:#33CCCC; 
				 }
				</style>
		</head>

		<body>
				<?php

				$bugreport->run($_GET);

				?>
		</body>
</html>
