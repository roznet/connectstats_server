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
 * Create (or check) the synthetic account used by smoke_test.php.
 *
 * Usage: php smoke_account.php [--execute]   (from api/connectstats)
 *
 * The account has no Garmin behind it: Garmin userId GarminProcess::SMOKE_USER_ID, an OAuth 1.0
 * token and secret generated here (only in the database, the smoke test reads them there), and
 * SMOKE_ACTIVITIES synthetic activities, each with a small FIT file stored in the database.
 * Idempotent: running it again only adds what's missing, and never changes the token.
 *
 * Scripts that disconnect users or delete their data skip this account
 * (GarminProcess::smoke_exclusion_sql()); Garmin never sends anything for it.
 */

include_once('../shared.php');

const SMOKE_ACTIVITIES = 3;

$execute = in_array('--execute', $argv ?? []);
$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);
$process->ensure_schema();
$sql = $process->sql;
$uid = GarminProcess::SMOKE_USER_ID;

function say($fmt, ...$args) {
    global $execute;
    printf("%s%s\n", $execute ? '' : '[DRY-RUN] ', vsprintf($fmt, $args));
}

/** Synthetic FIT payload, fixed per activity so the smoke test can compare bytes */
function smoke_fit_data($n) {
    return "\x0e\x10\x00\x00" . pack('V', 16) . ".FIT" . sprintf('cs-smoke-%02d....', $n);
}

$user = $sql->query_first_row("SELECT cs_user_id FROM users WHERE userId = '$uid'");
if (!$user) {
    say('create users row %s', $uid);
    if ($execute) {
        $sql->insert_or_update('users', ['userId' => $uid]);
        $user = ['cs_user_id' => $sql->insert_id()];
    }
}
$cs_user_id = intval($user['cs_user_id'] ?? 0);

$token = $cs_user_id ? $sql->query_first_row("SELECT token_id FROM tokens WHERE userId = '$uid' AND userAccessTokenSecret IS NOT NULL ORDER BY token_id LIMIT 1") : null;
if (!$token) {
    say('create token for cs_user_id %d', $cs_user_id);
    if ($execute) {
        $values = ['cs_user_id' => $cs_user_id, 'userId' => $uid,
                   'userAccessToken' => 'cs-smoke-' . bin2hex(random_bytes(14)),
                   'userAccessTokenSecret' => bin2hex(random_bytes(16))];
        $sql->insert_or_update('tokens', $values);
        $token = ['token_id' => $sql->insert_id()];
    }
}

for ($n = 1; $n <= SMOKE_ACTIVITIES && $cs_user_id; $n++) {
    $summary = sprintf('cs-smoke-%d', $n);
    if ($sql->query_first_row("SELECT activity_id FROM activities WHERE summaryId = '$summary' AND cs_user_id = $cs_user_id")) {
        continue;
    }
    say('create activity %s with a FIT file', $summary);
    if (!$execute) {
        continue;
    }
    $start = 1577880000 + $n * 86400; // January 2020: never mixed with recent data
    $sql->insert_or_update('fitfiles', ['cs_user_id' => $cs_user_id, 'userId' => $uid, 'summaryId' => "$summary-file",
                                        'fileType' => 'FIT', 'startTimeInSeconds' => $start]);
    $file_id = intval($sql->insert_id());
    $stmt = $sql->connection->prepare("INSERT INTO assets (file_id, tablename, filename, data) VALUES (?, 'fitfiles', ?, ?)");
    $data = smoke_fit_data($n);
    $name = "$file_id.fit";
    $stmt->bind_param('iss', $file_id, $name, $data);
    $stmt->execute();
    $asset_id = intval($stmt->insert_id);
    $stmt->close();
    $sql->execute_query("UPDATE fitfiles SET asset_id = $asset_id WHERE file_id = $file_id");
    $json = json_encode(['summaryId' => $summary, 'activityType' => 'RUNNING', 'durationInSeconds' => 1800 + $n,
                         'distanceInMeters' => 5000.0 + $n, 'deviceName' => 'cs-smoke', 'startTimeOffsetInSeconds' => 0]);
    $sql->insert_or_update('activities', ['cs_user_id' => $cs_user_id, 'userId' => $uid, 'summaryId' => $summary,
                                          'startTimeInSeconds' => $start, 'file_id' => $file_id, 'json' => $json]);
}

$count = $cs_user_id ? $sql->query_first_row("SELECT COUNT(*) AS n FROM activities WHERE cs_user_id = $cs_user_id") : ['n' => 0];
say('smoke account: userId=%s cs_user_id=%d token_id=%d activities=%d', $uid, $cs_user_id, intval($token['token_id'] ?? 0), intval($count['n']));
