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
 * What the app's endpoints with a JSON answer and named errors share (connectstats/mcp_*.php,
 * health_*.php and efforts*.php, designs/api-endpoints.md): who is asking, and how a refusal is answered.
 *
 * - An OAuth 1.0 login gets 403 `login_needed` where a server_token (Bearer) is required, whatever
 *   its signature: it's told to log in again and nothing else. Never 401 for it, as the app signs
 *   out on a 401.
 * - 503 when the database failed: nothing is known, ask again.
 * - The answer is JSON and nothing else, never cached.
 */
class AppEndpoint {

    const STATUS = [
        'bad_request' => 400,
        'not_allowed' => 403,
        'login_needed' => 403,
        'database' => 503,
    ];

    public $process;
    public $token_id;
    public $cs_user_id;
    /** The request's own fields: the form for POST, the query for GET */
    private $fields;

    /**
     * Ends the request unless it's the right method, from a signed-in app
     * @param bool $bearer_only whether an OAuth 1.0 login is told to log in again. Its signature
     *                          doesn't cover the fields of a POST: let it in for reading only
     */
    function __construct($method, $bearer_only = true) {
        $this->process = new GarminProcess();
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        if ($_SERVER['REQUEST_METHOD'] !== $method) {
            header("Allow: $method");
            $this->answer(['error' => 'method_not_allowed'], 405);
        }
        $this->fields = $method === 'POST' ? $_POST : $_GET;
        $this->token_id = $this->id('token_id');
        if ($bearer_only && self::is_oauth1()) {
            $this->refuse('login_needed');
        }
        // authenticate_header() takes anything else for an OAuth 1.0 signature
        if ($bearer_only && !self::is_bearer()) {
            header('HTTP/1.1 401 Unauthorized error');
            exit;
        }
        // Before the check, which can't tell a wrong token from a database that doesn't answer
        $res = $this->process->sql->connection->query(sprintf('SELECT cs_user_id FROM tokens WHERE token_id = %d', $this->token_id));
        if (!$res) {
            $this->refuse('database');
        }
        $this->process->authenticate_header($this->token_id);
        $this->cs_user_id = intval($res->fetch_assoc()['cs_user_id'] ?? 0);
        if ($this->cs_user_id <= 0) {
            $this->refuse('not_allowed');
        }
        $this->process->ensure_schema();
    }

    /** Signed the OAuth 1.0 way, which a login with a server_token can still do */
    static function is_oauth1() {
        return strncasecmp(apache_request_headers()['Authorization'] ?? '', 'OAuth ', 6) === 0;
    }

    static function is_bearer() {
        return strncasecmp(apache_request_headers()['Authorization'] ?? '', 'Bearer ', 7) === 0;
    }

    /** A field of the request, '' when missing or not a text */
    function field($name) {
        $value = $this->fields[$name] ?? '';
        return is_string($value) ? $value : '';
    }

    /** A whole number from the request. Required, unless there's a default for a missing one */
    function id($name, $default = NULL) {
        $value = $this->field($name);
        if ($value === '' && !isset($this->fields[$name]) && $default !== NULL) {
            return $default;
        }
        if (!preg_match('/^\d{1,18}$/D', $value) || ($default === NULL && intval($value) == 0)) {
            $this->refuse('bad_request');
        }
        return intval($value);
    }

    function answer(array $body, $status = 200) {
        http_response_code($status);
        print(json_encode($body, JSON_UNESCAPED_SLASHES));
        exit;
    }

    function refuse($error) {
        $status = static::STATUS[$error] ?? 503;
        if ($status == 503) {
            header('Retry-After: 60');
        }
        $this->answer(['error' => $error], $status);
    }
}
