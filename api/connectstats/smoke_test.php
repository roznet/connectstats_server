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
 * Smoke test of a running server, with the synthetic account (smoke_account.php).
 *
 * Usage: php smoke_test.php [--base=URL] [--revision=SHA]   (from api/connectstats)
 *
 *   --base       server to test, default https://connectstats.app/prod; locally http://app/prod
 *   --revision   expected commit: fails if /api/status/health reports another one
 *
 * Read-only, never calls Garmin. Requests go through the base URL, so they cover DNS, TLS,
 * the proxy, Apache, PHP, the databases and OAuth 1.0 signature checking:
 *   health        /api/status/health is not "fail" (and the revision matches)
 *   validateuser  signed, returns the token_id and no secret
 *   search        signed, returns exactly the account's activities
 *   file          signed, returns the stored FIT bytes
 *   json          signed, weather for an activity answers JSON
 *   rejected      unsigned, and signed for another token_id: both 401
 * The token and secret are read from the database this script runs against, so run it on
 * the server it tests (in the app or worker container). Prints one line per check;
 * exit 0 if all pass, 1 otherwise.
 */

include_once('../shared.php');

$options = getopt('', ['base:', 'revision:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php smoke_test.php [--base=URL] [--revision=SHA]\n";
    exit(0);
}
$base = rtrim($options['base'] ?? 'https://connectstats.app/prod', '/');
$expected_revision = $options['revision'] ?? null;

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);
$failures = 0;

function check($name, $ok, $detail = '') {
    global $failures;
    if (!$ok) {
        $failures++;
    }
    printf("%-14s %s%s\n", $name, $ok ? 'ok' : 'FAIL', $detail !== '' ? "  $detail" : '');
}

/** @return array [http status, body] */
function http_get($url, $headers = []) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $body = curl_exec($ch);
    $status = $body === false ? 0 : curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$status, $body === false ? curl_error($ch) : $body];
}

function signed_get($process, $url, $token) {
    return http_get($url, [$process->auth->authorization_header($url, $token['userAccessToken'], $token['userAccessTokenSecret'])]);
}

// health
list($status, $body) = http_get("$base/api/status/health");
$health = json_decode((string)$body, true);
$detail = is_array($health) ? sprintf('%s revision=%s', $health['status'] ?? '?', substr($health['revision'] ?? '?', 0, 12)) : "http=$status";
check('health', $status == 200 && is_array($health) && ($health['status'] ?? '') !== 'fail', $detail);
if ($expected_revision !== null) {
    $running = $health['revision'] ?? '';
    check('revision', $running !== '' && strncmp($running, $expected_revision, max(7, strlen($expected_revision))) == 0,
          sprintf('running=%s expected=%s', substr($running, 0, 12), substr($expected_revision, 0, 12)));
}

// the account
$uid = GarminProcess::SMOKE_USER_ID;
$token = $process->sql->query_first_row("SELECT token_id, cs_user_id, userAccessToken, userAccessTokenSecret FROM tokens WHERE userId = '$uid' AND userAccessTokenSecret IS NOT NULL ORDER BY token_id LIMIT 1");
if (!$token) {
    check('account', false, "no live token for $uid: run smoke_account.php --execute");
    exit(1);
}
$token_id = intval($token['token_id']);
$cs_user_id = intval($token['cs_user_id']);
$activities = $process->sql->query_as_array("SELECT a.activity_id, a.summaryId, SHA2(s.data, 256) AS sha FROM activities a LEFT JOIN assets s ON s.file_id = a.file_id AND s.tablename = 'fitfiles' WHERE a.cs_user_id = $cs_user_id ORDER BY a.activity_id");
check('account', count($activities) > 0, sprintf('token_id=%d activities=%d', $token_id, count($activities)));

list($status, $body) = signed_get($process, "$base/api/connectstats/validateuser?token_id=$token_id", $token);
$json = json_decode((string)$body, true);
check('validateuser', $status == 200 && intval($json['token_id'] ?? 0) == $token_id && !isset($json['userAccessTokenSecret']), "http=$status");

list($status, $body) = signed_get($process, "$base/api/connectstats/search?token_id=$token_id&start=0&limit=50", $token);
$json = json_decode((string)$body, true);
$got = array_map(function ($a) { return $a['summaryId'] ?? ''; }, $json['activityList'] ?? []);
$want = array_column($activities, 'summaryId');
sort($got);
sort($want);
check('search', $status == 200 && $got == $want, sprintf('http=%d activities=%d expected=%d', $status, count($got), count($want)));

if ($activities) {
    $a = $activities[0];
    list($status, $body) = signed_get($process, "$base/api/connectstats/file?token_id=$token_id&activity_id={$a['activity_id']}", $token);
    check('file', $status == 200 && $a['sha'] && hash('sha256', $body) === $a['sha'], sprintf('http=%d bytes=%d', $status, strlen((string)$body)));

    list($status, $body) = signed_get($process, "$base/api/connectstats/json?token_id=$token_id&activity_id={$a['activity_id']}&table=weather", $token);
    check('json', $status == 200 && json_decode((string)$body, true) !== null, "http=$status");
}

list($status) = http_get("$base/api/connectstats/search?token_id=$token_id&start=0&limit=1");
check('unsigned', $status == 401, "http=$status (expected 401)");
$other = $token_id == 1 ? 2 : 1;
list($status) = signed_get($process, "$base/api/connectstats/search?token_id=$other&start=0&limit=1", $token);
check('other token', $status == 401, "http=$status (expected 401)");

echo $failures == 0 ? "smoke OK\n" : "smoke FAILED: $failures check(s)\n";
exit($failures == 0 ? 0 : 1);
