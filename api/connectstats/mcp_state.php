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
 * Connect Claude: where a pairing stands, and what is connecting once its code was typed.
 *
 * GET token_id, pairing_id (optional: by default the one in progress), Bearer server_token.
 * Returns {state, ...}, {state: "none"} without a pairing in progress. Only for the app login that
 * started it: for any other, 404 or "none".
 */

include_once('../shared.php');

$request = new McpEndpoint('GET');
$pairing_id = $request->id('pairing_id', 0) ?: $request->mcp->current($request->cs_user_id, $request->token_id);
if ($pairing_id === NULL) {
    $request->answer(['state' => 'none']);
}
$state = $pairing_id === false ? false : $request->mcp->state($pairing_id, $request->cs_user_id, $request->token_id);
if (!$state) {
    $request->refuse($state === NULL ? 'not_found' : 'database');
}
$request->answer(['pairing_id' => $pairing_id] + $state);
