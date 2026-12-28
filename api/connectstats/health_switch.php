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
 * The user turns Garmin health on or off in the app (designs/api-endpoints.md, "Garmin health").
 *
 * POST token_id, enabled (1 or 0). Off keeps the user's health data. With enabled=0, confirm=delete
 * also deletes it, which Garmin may not send again. Bearer server_token. Returns {health: "on" | "needs_permission" | "off"},
 * and health_history: "needs_permission" when it is on but the last month can't be asked for.
 */

include_once('../shared.php');

$request = new HealthEndpoint('POST');
$enabled = $request->field('enabled');
if ($enabled === '1') {
    $state = $request->health->turn_on($request->cs_user_id, $error);
    if ($state === false) {
        $request->refuse($error);
    }
    $request->answer($request->health->answer($request->cs_user_id, $state));
}
if ($enabled !== '0') {
    $request->refuse('bad_request');
}
$confirm = $request->field('confirm');
if ($confirm !== '' && $confirm !== 'delete') {
    // Meant to delete, but doesn't say so clearly: nothing changes
    $request->refuse('confirmation_needed');
}
$done = $confirm === 'delete' ? $request->health->delete($request->cs_user_id) : $request->health->turn_off($request->cs_user_id);
if (!$done) {
    $request->refuse('database');
}
$request->answer(['health' => HealthApp::OFF]);
