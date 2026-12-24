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
 * Connect Claude to a user's data from the command line, and end connections (designs/mcp-auth.md).
 * For our own account until the app has its screen, then the emergency tool.
 *
 * Usage (from api/connectstats, in the app or worker container):
 *   php mcp_pair.php <cs_user_id>              create a code, wait until it's typed in the browser,
 *                                              show what is connecting, ask yes or no
 *   php mcp_pair.php --list [<cs_user_id>]     live connections, of everyone or one user
 *   php mcp_pair.php --revoke=<connection_id>  end one connection
 *   php mcp_pair.php --revoke-user=<cs_user_id>
 *   php mcp_pair.php --revoke-all              end everything, for everyone
 *   php mcp_pair.php --cleanup [--dry-run]     daily cleanup of old rows (worker's crontab), and
 *                                              FIT histories left unfinished are queued again
 *
 * Unlike other scripts there is no --execute: ending access must work the first time.
 * Pairing needs the user in 'mcp_allowed_users' (config.php) and in the service's CS_MCP_ALLOWED_USERS.
 * Exit code: 0 done, 1 refused or failed, 2 usage.
 */

if (PHP_SAPI !== 'cli') {
    // This folder is served: nothing here may run over the web
    http_response_code(403);
    die;
}

include_once('../shared.php');

$usage = "Usage: php mcp_pair.php <cs_user_id> | --list [<cs_user_id>] | --revoke=<connection_id> | --revoke-user=<cs_user_id> | --revoke-all | --cleanup [--dry-run]\n";
$actions = [];
$args = [];
$dry_run = false;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (preg_match('/^--(list|revoke-all|cleanup)$/D', $arg, $m)) {
        $actions[$m[1]] = true;
    } else if (preg_match('/^--(revoke|revoke-user)=([1-9]\d*)$/D', $arg, $m)) {
        $actions[$m[1]] = intval($m[2]);
    } else if ($arg === '--dry-run') {
        $dry_run = true;
    } else if (preg_match('/^[1-9]\d*$/D', $arg)) {
        $args[] = intval($arg);
    } else {
        // A mistyped option must not turn into another action
        fwrite(STDERR, $usage);
        exit(2);
    }
}
$action = array_key_first($actions) ?? 'pair';
if (count($actions) > 1 || count($args) > 1 || ($action === 'pair' && count($args) != 1)
    || (count($args) == 1 && !in_array($action, ['pair', 'list'])) || ($dry_run && $action !== 'cleanup')) {
    fwrite(STDERR, $usage);
    exit(2);
}

$process = new GarminProcess();
$process->ensure_commandline($argv ?? NULL);
$process->ensure_schema();
$mcp = $process->mcp();

function failed($what) {
    global $mcp;
    fwrite(STDERR, sprintf("%s: %s\n", $what, $mcp->last_error ?? 'failed'));
    exit(1);
}
// Written by the MCP service from its own lists; still, no control character reaches the terminal
$safe = function ($text) { return preg_replace('/[^\x20-\x7E]/', '?', (string)$text); };
$when = function ($ts) { return $ts ? gmdate('Y-m-d H:i', intval($ts)) . 'Z' : 'never'; };

switch ($action) {
case 'list':
    $rows = $mcp->connections($args[0] ?? NULL);
    if ($rows === false) {
        failed('Reading the connections failed');
    }
    foreach ($rows as $r) {
        printf("#%d user %d  %s, from %s  %s  created %s, last used %s, ends %s%s\n", $r['connection_id'], $r['cs_user_id'], $safe($r['client_name']),
               $safe($r['browser']), $safe($r['scopes']), $when($r['created_at']), $when($r['last_used_at']), $when($r['expires_at']),
               $r['paused'] ? ', paused: app not used' : '');
    }
    printf("%d live connection(s)\n", count($rows));
    exit(0);

case 'revoke':
    if (!$mcp->revoke($actions['revoke'], NULL, 'admin')) {
        failed('NOT ended');
    }
    printf("Connection %d ended\n", $actions['revoke']);
    exit(0);

case 'revoke-user':
case 'revoke-all':
    $ok = $action === 'revoke-all' ? $mcp->revoke_all('admin') : $mcp->revoke_users([$actions['revoke-user']], 'admin');
    if (!$ok) {
        failed('NOT ended, the connections may still be open');
    }
    printf("%d connection(s) ended, codes in progress cancelled\n", $mcp->revoked);
    exit(0);

case 'cleanup':
    $counts = $mcp->cleanup(!$dry_run);
    if ($counts === false) {
        failed('Cleanup failed');
    }
    foreach ($counts as $table => $n) {
        printf("%s%s: %d old rows\n", $dry_run ? '[dry run] ' : 'deleted ', $table, $n);
    }
    // Histories whose task was lost: the tools would say "being prepared" for ever
    $users = $process->mcp_history()->unfinished();
    if ($users === false) {
        failed('Reading mcp_history failed');
    }
    foreach ($users as $id) {
        printf("%sFIT history of user %d: %s\n", $dry_run ? '[dry run] ' : '', $id,
               $dry_run ? 'to queue again' : ($process->mcp_history()->start($id) ? 'queued again' : 'NOT queued'));
    }
    exit(0);
}

// --- pair

$cs_user_id = $args[0];
// Everything this user can share: health only with their flag on
$scopes = $mcp->available_scopes($cs_user_id);
$pairing = $scopes === false ? false : $process->mcp_start($cs_user_id, $scopes);
if ($pairing === false) {
    failed("No code for user $cs_user_id");
}
$id = $pairing['pairing_id'];
printf("Code for user %d: %s\n", $cs_user_id, $pairing['code']);
printf("Type it within %d minutes on the page your AI client opened. Never give it to anyone.\n", $pairing['expires_in'] / 60);

$wait_for = function (array $states) use ($mcp, $id, $cs_user_id) {
    while (true) {
        $state = $mcp->state($id, $cs_user_id);
        if (!$state) {
            $mcp->refuse($id, $cs_user_id);
            failed('Reading the pairing failed');
        }
        if (!in_array($state['state'], $states)) {
            return $state;
        }
        sleep(1);
    }
};
$state = $wait_for(['waiting']);
if ($state['state'] !== 'typed') {
    fwrite(STDERR, "Not connected: the code is {$state['state']}\n");
    exit(1);
}
printf("\n%s wants to connect, from %s, and returns to %s.\nIt will read: %s (activities include where they took place)\n",
       $safe($state['client']), $safe($state['browser']), $safe($state['returns_to']), implode(', ', $state['scopes']));
printf("Only allow it if you started this in %s yourself, just now. If its page then shows a code, never send that code to anyone.\n", $safe($state['client']));
printf("Allow, within %d seconds? Type yes to allow: ", $state['expires_in']);
$answer = fgets(STDIN);
if ($answer === false || strtolower(trim($answer)) !== 'yes') {
    $mcp->refuse($id, $cs_user_id);
    echo "\nRefused\n";
    exit(1);
}
if (!$mcp->allow($id, $cs_user_id)) {
    failed("\nNot connected");
}
$state = $wait_for(['allowed']);
if ($state['state'] !== 'used') {
    fwrite(STDERR, "\nNot connected: the browser didn't come back in time ({$state['state']})\n");
    exit(1);
}
echo "\nConnected. See it with --list, end it with --revoke=<connection_id>\n";
$others = count($mcp->connections($cs_user_id) ?: []) - 1;
if ($others > 0) {
    // Pairing again doesn't end the earlier one: it may be another computer
    echo "This user has $others other live connection(s): end those no longer used\n";
}
exit(0);
