<?php
/*
 *  MIT Licence
 *
 *  Copyright (c) 2026 Brice Rosenzweig.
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
 */

/*
 * Health of the server, for deploy checks and monitoring (see .claude/skills/deploy).
 *
 * GET /api/status/health  ->  {"status": "ok"|"warn"|"fail", "revision": "<git sha>", "checks": {...}}
 * HTTP 200 for ok and warn, 503 for fail. Public and cheap: counts and times only, no user data.
 *
 *   revision  commit the image was built from (REVISION file written at deploy, before the build)
 *   db        main database reachable, schema version
 *   queue     queue database reachable; workers with a heartbeat in the last 2 minutes vs
 *             queue_count; pending tasks and the oldest one; tasks finished in the last hour
 *             and how many failed
 *   webhooks  age of the last Garmin push stored (activities and files). Only a warning when
 *             old: pushes are quiet at night
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

include( stream_resolve_include_path( 'config.php' ) ?: dirname( __DIR__ ) . '/config.php' );
include_once( dirname( __DIR__ ) . '/sql_helper.php' );

$checks = array();
$status = 'ok';
function health_level( &$status, $level ){
    $order = array( 'ok' => 0, 'warn' => 1, 'fail' => 2 );
    if( $order[$level] > $order[$status] ){
        $status = $level;
    }
}

$revision_file = dirname( __DIR__, 2 ) . '/REVISION';
$revision = is_readable( $revision_file ) ? trim( file_get_contents( $revision_file ) ) : 'unknown';

// sql_helper answers 503 and stops if the database can't be reached
$sql = new sql_helper( $api_config );
$row = $sql->query_first_row( 'SELECT MAX(version) AS v FROM `schema`' );
$checks['db'] = array( 'status' => $row ? 'ok' : 'fail', 'schema_version' => $row ? intval( $row['v'] ) : NULL );
health_level( $status, $checks['db']['status'] );

$queue_count = intval( $api_config['queue_count'] ?? 5 );
$qsql = new sql_helper( $api_config, 'db_queue' );
$workers = $qsql->query_first_row( "SELECT COUNT(*) AS n FROM queues WHERE status = 'running' AND heartbeat_ts > NOW() - INTERVAL 2 MINUTE" );
$pending = $qsql->query_first_row( 'SELECT COUNT(*) AS n, TIMESTAMPDIFF(SECOND, MIN(GREATEST(created_ts, COALESCE(not_before_ts, created_ts))), NOW()) AS oldest_s FROM tasks WHERE finished_ts IS NULL AND ( not_before_ts IS NULL OR not_before_ts < NOW() )' );
$done = $qsql->query_first_row( 'SELECT COUNT(*) AS n, SUM(exec_status <> 0) AS failed FROM tasks WHERE finished_ts > NOW() - INTERVAL 1 HOUR' );
$q = array(
    'workers_alive' => intval( $workers['n'] ?? 0 ),
    'workers_expected' => $queue_count,
    'pending' => intval( $pending['n'] ?? 0 ),
    'oldest_pending_s' => isset( $pending['oldest_s'] ) ? intval( $pending['oldest_s'] ) : NULL,
    'finished_1h' => intval( $done['n'] ?? 0 ),
    'failed_1h' => intval( $done['failed'] ?? 0 ),
);
$q['status'] = 'ok';
if( $q['workers_alive'] == 0 || ( $q['oldest_pending_s'] ?? 0 ) > 1800 ){
    $q['status'] = 'fail';
}else if( $q['workers_alive'] < $queue_count || ( $q['oldest_pending_s'] ?? 0 ) > 300
          || ( $q['finished_1h'] > 0 && $q['failed_1h'] * 10 > $q['finished_1h'] ) ){
    $q['status'] = 'warn';
}
$checks['queue'] = $q;
health_level( $status, $q['status'] );

$w = array( 'status' => 'ok' );
foreach( array( 'activities' => 'cache_activities', 'files' => 'cache_fitfiles' ) as $key => $table ){
    $r = $sql->query_first_row( "SELECT TIMESTAMPDIFF(SECOND, started_ts, NOW()) AS age FROM `$table` ORDER BY cache_id DESC LIMIT 1" );
    $w["last_{$key}_s"] = isset( $r['age'] ) ? intval( $r['age'] ) : NULL;
    if( $w["last_{$key}_s"] === NULL || $w["last_{$key}_s"] > 3600 ){
        $w['status'] = 'warn';
    }
}
$checks['webhooks'] = $w;
health_level( $status, $w['status'] );

if( $status == 'fail' ){
    http_response_code( 503 );
}
print( json_encode( array( 'status' => $status, 'revision' => $revision, 'checks' => $checks ) ) );
