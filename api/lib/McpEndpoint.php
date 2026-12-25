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

/**
 * What the app's MCP endpoints share (connectstats/mcp_*.php, designs/api-endpoints.md), on top of
 * AppEndpoint: only a login with a server_token (Bearer) gets in. The rules are in McpPairing.
 * The answer is never cached: Start's holds the code.
 */
class McpEndpoint extends AppEndpoint {

    const STATUS = parent::STATUS + [
        'bad_scopes' => 400,
        'not_found' => 404,
        'too_late' => 409,
    ];

    public $mcp;

    /** Ends the request unless it's the right method, from a signed-in app */
    function __construct($method) {
        parent::__construct($method);
        $this->mcp = $this->process->mcp();
    }

    /** The answer when $ok, else why McpPairing refused */
    function answer_if($ok, array $body) {
        if (!$ok) {
            $this->refuse($this->mcp->last_error ?? 'database');
        }
        $this->answer($body);
    }
}
