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
 * The user deletes their account and everything we hold about them (designs/user-deletion.md, "From the app"). It can't be undone.
 *
 * POST token_id, confirm=delete. For the caller's own user only, with either kind of login. Returns {state: "deleting",
 * garmin: "automatic" | "by_user"}: it will happen, and every login of the user has ended, this one included. On 503
 * nothing has changed. The work is done by delete_requested.php.
 */

include_once('../shared.php');

class DeleteAccountEndpoint extends AppEndpoint {
    const STATUS = parent::STATUS + ['confirmation_needed' => 400];
}

// OAuth 1.0 logins too: deleting is their right as well. Their signature doesn't cover the form, but it does cover this
// address, which the app signs only to delete, and token_id has to be the login that signed
$request = new DeleteAccountEndpoint('POST', false);
if ($request->field('confirm') !== 'delete') {
    $request->refuse('confirmation_needed');
}
$user = $request->process->user_info_for_token_id($request->token_id);
$deletion = $request->process->account_deletion();
if (!$deletion->is_offered($request->cs_user_id, $user['userId'] ?? '')) {
    $request->refuse('not_allowed');
}
$stored = $deletion->request($request->cs_user_id);
if ($stored === false) {
    $request->refuse('database');
}
$request->answer(['state' => AccountDeletion::DELETING] + $stored);
