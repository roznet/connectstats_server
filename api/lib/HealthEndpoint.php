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
 * What the app's health endpoints share (connectstats/health_*.php), on top of AppEndpoint.
 * The rules are in HealthApp.
 */
class HealthEndpoint extends AppEndpoint {

    const STATUS = parent::STATUS + [
        'confirmation_needed' => 400,
        'health_off' => 403,
    ];

    public $health;

    /** Reading is open to every login of the user, as their activities are; a change needs a server_token */
    function __construct($method) {
        parent::__construct($method, $method !== 'GET');
        $this->health = $this->process->health_app();
    }

    /** What HealthApp read: an answer, NULL when health is off, false when the database failed */
    function answer_read($body) {
        if (!is_array($body)) {
            $this->refuse($body === NULL ? 'health_off' : 'database');
        }
        $this->answer($body);
    }
}
