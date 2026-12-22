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
 * The user's live MCP connections, newest first.
 *
 * GET token_id, Bearer server_token. Returns {connections: [...]}. Works for a user taken off
 * `mcp_allowed_users` too: what is open can always be seen and ended.
 */

include_once('../shared.php');

$request = new McpEndpoint('GET');
$rows = $request->mcp->connections($request->cs_user_id);
if ($rows === false) {
    $request->refuse('database');
}
$request->answer(['connections' => array_map(function ($r) {
    return [
        'connection_id' => intval($r['connection_id']),
        'client' => $r['client_name'],
        'browser' => $r['browser'],
        'scopes' => explode(' ', $r['scopes']),
        'created_at' => intval($r['created_at']),
        'last_used_at' => $r['last_used_at'] === NULL ? NULL : intval($r['last_used_at']),
        'expires_at' => intval($r['expires_at']),
        'paused' => $r['paused'] ? 'app_not_used' : NULL,
    ];
}, $rows)]);
