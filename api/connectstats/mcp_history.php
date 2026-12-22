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
 * Prepare the FIT history of a user who connected Claude, one task's worth (lib/McpHistory.php).
 *
 * usage: php mcp_history.php <cs_user_id>
 *
 * Queued by the first connection, then by itself until the history is done. By hand it does nothing
 * unless the user's row in mcp_history is `running`: to convert a user without a connection, use
 * reprocess_activity_metrics.php --user=N --fitsession --execute.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die;
}

include_once('../shared.php');

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL, 1);
$process->ensure_schema();
exit($process->mcp_history()->run(intval($argv[1])) ? 0 : 1);
