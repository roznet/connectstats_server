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
 * Pushes about the MCP sign-in (designs/mcp-auth.md, designs/notifications.md): "Claude wants to
 * connect" once a code has been typed, and one to all the user's devices for every new connection.
 *
 * Both happen in the MCP service, which can't push nor queue a task: its MySQL user would then be
 * able to run commands here. So creating a code queues a short task (notifications/mcp.php) that
 * looks at the pairing every few seconds, and queues itself again until there's nothing left to
 * tell: at most about 7 minutes. The app's screen doesn't depend on it, it asks the server.
 *
 * Security notices, not activity news: they also go to devices whose activity notifications are
 * off. Never a code in them, and nothing can be approved from one.
 */
class McpNotices {

    /** Seconds between two looks */
    const EVERY = 5;
    /** Seconds after the end of a pairing: the MCP service may still be writing the connection */
    const GRACE = 30;
    /** Tries of the "new connection" push, a minute apart, when APNs doesn't answer */
    const MAX_TRIES = 5;
    /** Days APNs keeps the "new connection" push for a phone that's off */
    const CONNECTED_DAYS = 7;

    private $process;

    /** @param GarminProcess $process */
    function __construct($process) {
        $this->process = $process;
    }

    /**
     * Queue the next look at a pairing.
     * @return bool false if the queue can't take it: there would be no notice
     */
    function watch($pairing_id, $asked = false, $tries = 0, $delay = self::EVERY) {
        try {
            return $this->process->exec(sprintf('php ../notifications/mcp.php %d %d %d', $pairing_id, $asked ? 1 : 0, $tries),
                                        '/dev/null', time() + $delay, $this->process->open_queue());
        } catch (RuntimeException $e) {
            error_log(sprintf('mcp: no notice for pairing %d: %s', $pairing_id, $e->getMessage()));
            return false;
        }
    }

    /**
     * One look. $asked: the first push was sent. $tries: failed tries of the second one.
     * @return bool false if something failed (the task's exit code)
     */
    function run($pairing_id, $asked, $tries) {
        $p = $this->process->mcp()->progress($pairing_id);
        if ($p === false) {
            if ($tries < self::MAX_TRIES) {
                $this->watch($pairing_id, $asked, $tries + 1, 60);
            }
            return false;
        }
        if (!$p) {
            return true;
        }
        $cs_user_id = intval($p['cs_user_id']);
        if ($p['connection_id']) {
            return $this->connected($pairing_id, $p, $cs_user_id, $tries);
        }
        if (!in_array($p['pairing_state'], ['waiting', 'typed', 'allowed']) || $p['seconds'] <= -self::GRACE) {
            return true;
        }
        if ($p['pairing_state'] == 'typed' && $p['seconds'] > 0 && !$asked) {
            // Once, and useless when late: the app's own screen shows the same
            $this->push($cs_user_id, self::asks($p), "mcp-pairing-$pairing_id", intval($p['expires_at']));
            $asked = true;
        }
        return $this->watch($pairing_id, $asked, $tries);
    }

    private function connected($pairing_id, array $p, $cs_user_id, $tries) {
        $ok = true;
        // First, and again at every try: it starts only once
        if (!$p['revoked_at']) {
            $ok = $this->process->mcp_history()->start($cs_user_id);
        }
        $failed = $this->push($cs_user_id, self::connection($p), "mcp-pairing-$pairing_id", time() + self::CONNECTED_DAYS * 86400);
        if ($failed > 0) {
            // A device that got it sees it replaced (same collapse id): better twice than never
            error_log(sprintf('mcp: notice of connection %d not delivered to %d device(s), try %d', $p['connection_id'], $failed, $tries + 1));
            $ok = $tries + 1 < self::MAX_TRIES && $this->watch($pairing_id, true, $tries + 1, 60) && $ok;
        }
        return $ok;
    }

    /** "Claude wants to connect": the client's name comes from the MCP service's list, never from the request */
    static function asks(array $p) {
        return self::message('asks', sprintf('%s wants to connect', $p['client_name']),
                             sprintf('Open ConnectStats on the device where you started, to allow or refuse %s, from %s.', $p['client_name'], $p['browser']));
    }

    static function connection(array $p) {
        return self::message('connected', sprintf('%s is connected', $p['client_name']),
                             sprintf('It can now read your ConnectStats data, from %s. If this wasn\'t you, open ConnectStats and disconnect it.', $p['browser']));
    }

    /** No activity_id and no content-available: app versions that don't know `mcp` just open */
    private static function message($event, $title, $body) {
        return ['aps' => ['alert' => ['title' => $title, 'body' => $body], 'sound' => 'default', 'thread-id' => 'mcp'], 'mcp' => $event];
    }

    /**
     * To every device of the user that may still have a valid token. Off in the app is enabled = 0
     * with push_type = 0. A token APNs refused for good is enabled = 0 with any other push_type, or
     * none (notification_push_to_device): not tried again.
     * @return int devices that should have got it and didn't, 1 if they couldn't be read
     */
    private function push($cs_user_id, array $message, $collapse_id, $expiration) {
        $process = $this->process;
        if (count($process->apns()->missing_config()) || ($process->sandbox() && empty($process->api_config['apn_allow_in_sandbox']))) {
            // The event only: the text names the client and the browser, and task logs are kept for days
            $process->log('INFO', 'push not set up here: %s', $message['mcp']);
            return 0;
        }
        $devices = $process->sql->connection->query(sprintf(
            "SELECT device_token, environment FROM notifications_devices WHERE cs_user_id = %d AND device_token <> '' AND (enabled = 1 OR push_type = 0)", $cs_user_id));
        if (!$devices) {
            return 1;
        }
        $failed = 0;
        foreach ($devices->fetch_all(MYSQLI_ASSOC) as $device) {
            if (!$process->notification_push_to_device($device['device_token'], $message, $cs_user_id, $device['environment'], $collapse_id, $expiration)
                && !$process->notification_token_is_dead) {
                $failed++;
            }
        }
        return $failed;
    }
}
