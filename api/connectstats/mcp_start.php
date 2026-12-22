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
 * Connect Claude: create a pairing code (designs/mcp-auth.md, "Pairing").
 *
 * POST token_id, scopes (separated by spaces, among those in validateuser's `mcp`), Bearer server_token.
 * Returns {pairing_id, code, expires_in, address}. The code is in this answer and nowhere else.
 */

include_once('../shared.php');

$request = new McpEndpoint('POST');
$scopes = array_values(array_filter(explode(' ', $request->field('scopes')), 'strlen'));
$pairing = $request->process->mcp_start($request->cs_user_id, $scopes, $request->token_id);
$request->answer_if($pairing, ($pairing ?: []) + ['address' => $request->mcp->url()]);
