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
 * The user logs out of the app: ends all their MCP connections and codes in progress, those made
 * from their other devices too. Nothing else changes: this login, the user's other ones and Garmin
 * stay as they are (user_disconnect removes the registration at Garmin, for all their devices).
 *
 * POST token_id, seconds_ago (optional), Bearer server_token. Returns {status: 1, ended: n}, also when
 * there was nothing to end. 503: the access may still be open, ask again. When asking again later,
 * seconds_ago is the time since the logout: what was paired after it stays.
 */

include_once('../shared.php');

$request = new McpEndpoint('POST');
$ok = $request->mcp->revoke_users([$request->cs_user_id], 'logout', $request->id('seconds_ago', 0));
$request->answer_if($ok, ['status' => 1, 'ended' => $request->mcp->revoked]);
