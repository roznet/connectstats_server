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
 * A user deletes their account from the app (designs/user-deletion.md, "From the app"). It can't be undone.
 *
 * request() stores what was asked and ends every login and MCP connection, in one transaction. The rest is done by
 * connectstats/delete_requested.php --run, from the worker's crontab: Garmin is told, and UserDeletion deletes our data.
 *
 * Our data goes whatever Garmin answers. Until Garmin has confirmed, the row stays with what is needed to tell them:
 * the `garmin_oauth2` row, or the OAuth 1.0 logins, moved here so that they stop being logins of the app.
 *
 * - DELETING: our data isn't all gone. The user can't sign in.
 * - GARMIN: only Garmin is left. Signing in is allowed, and takes the row away: a late retry must not disconnect it.
 * - No row: nothing was asked, or all is done.
 *
 * In both states what Garmin still sends about the user is dropped (without_deleted_users).
 */
class AccountDeletion {

    const DELETING = 'deleting';
    const GARMIN = 'garmin';

    const COLUMNS = [
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY',
        'userId' => 'VARCHAR(128)',
        'deletion_state' => "VARCHAR(16) NOT NULL DEFAULT 'deleting'",
        // [[userAccessToken, userAccessTokenSecret], ...], until Garmin has confirmed
        'oauth1_logins' => 'TEXT',
        'requested_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'next_try_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        // In this state
        'attempts' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'last_error' => 'VARCHAR(255)',
    ];
    const KEYS = ['UNIQUE KEY `userId` (`userId`)'];

    /** Who is offered it in the app: a list of cs_user_id, or 'all' */
    const SETTING = 'account_deletion_allowed_users';

    /** Before the first try: longer than a task of the queue runs, so that one that began before the request is over */
    const QUIET_SECONDS = 300;
    /** After a failure, doubled each time */
    const FIRST_RETRY_SECONDS = 300;
    const MAX_RETRY_SECONDS = 21600;
    /** From here on the status check fails: our data, and Garmin's confirmation */
    const LATE_SECONDS = [self::DELETING => 21600, self::GARMIN => 3 * 86400];
    /** A login waits this long for the job, which holds the lock while it talks to Garmin */
    const LOCK_SECONDS = 5;

    // Answers of login_allowed()
    const ALLOWED = 'allowed';
    const REFUSED = 'refused';
    const UNKNOWN = 'unknown';

    private $process;
    private $sql;

    function __construct($process) {
        $this->process = $process;
        $this->sql = $process->sql;
    }

    // =========================================================================
    // For the app
    // =========================================================================

    /** A copy of real data can hold live Garmin credentials: it must not disconnect real people */
    function is_possible_here() {
        return !$this->process->sandbox() || $this->sql->table_exists('dev');
    }

    /** Whether the app offers it to this user */
    function is_offered($cs_user_id, $userId) {
        return $userId !== GarminProcess::SMOKE_USER_ID && $this->process->is_user_in_setting(self::SETTING, $cs_user_id) && $this->is_possible_here();
    }

    /**
     * Store the request and sign the user out everywhere, or change nothing. From then on it happens.
     * @return array|false ['garmin' => 'automatic', or 'by_user' when we have no credentials to tell them]. false: database
     */
    function request($cs_user_id) {
        $cs_user_id = intval($cs_user_id);
        try {
            $user = $this->rows("SELECT userId FROM users WHERE cs_user_id = $cs_user_id")[0] ?? NULL;
            if (!$user) {
                return false;
            }
            $userId = (string)$user['userId'];
            if (!$this->lock($userId, $cs_user_id)) {
                return false;
            }
            try {
                return $this->store_request($cs_user_id, $userId);
            } finally {
                $this->unlock($userId, $cs_user_id);
            }
        } catch (RuntimeException $e) {
            error_log('account deletion: request not stored, ' . $e->getMessage());
            return false;
        }
    }

    private function store_request($cs_user_id, $userId) {
        $id = $this->sql->escape($userId);
        // Every users row of this Garmin user, as UserDeletion does
        $ids = $userId === '' ? [$cs_user_id] : array_map('intval', array_column($this->rows("SELECT cs_user_id FROM users WHERE userId = '$id'"), 'cs_user_id'));
        $in = implode(',', $ids);
        $logins = $this->rows("SELECT DISTINCT userAccessToken, userAccessTokenSecret FROM tokens WHERE cs_user_id IN ($in)"
                              . " AND userAccessToken <> '' AND userAccessTokenSecret <> ''");
        $logins = array_map('array_values', $logins);
        $oauth2 = $this->has_oauth2($userId);
        $now = time();
        $queries = [
            // Sent twice at the same moment: the second one waited for the lock, and changes nothing
            sprintf("INSERT INTO user_deletions (cs_user_id, userId, deletion_state, oauth1_logins, requested_at, next_try_at) VALUES (%d, %s, '%s', %s, %d, %d)"
                    . ' ON DUPLICATE KEY UPDATE requested_at = requested_at',
                    $cs_user_id, $userId === '' ? 'NULL' : "'$id'", self::DELETING,
                    count($logins) ? "'" . $this->sql->escape(json_encode($logins)) . "'" : 'NULL', $now, $now + self::QUIET_SECONDS),
            "UPDATE tokens SET userAccessTokenSecret = NULL, server_token_hash = NULL WHERE cs_user_id IN ($in)",
        ];
        if (!$this->process->mcp()->sign_out($queries, "SELECT cs_user_id FROM users WHERE cs_user_id IN ($in)", 'deleted')) {
            return false;
        }
        error_log("account deletion: requested by user $cs_user_id");
        return ['garmin' => $oauth2 || count($logins) ? 'automatic' : 'by_user'];
    }

    // =========================================================================
    // Signing in
    // =========================================================================

    /**
     * One at a time per Garmin user: a login being stored, a request, and the job talking to Garmin.
     * Without it a login could slip in between, and be disconnected by the job, or live on without its user.
     */
    function lock($userId, $cs_user_id = 0) {
        $row = $this->rows(sprintf("SELECT GET_LOCK('%s', %d) AS l", $this->lock_name($userId, $cs_user_id), self::LOCK_SECONDS))[0];
        return intval($row['l']) === 1;
    }

    function unlock($userId, $cs_user_id = 0) {
        $this->sql->connection->query(sprintf("SELECT RELEASE_LOCK('%s')", $this->lock_name($userId, $cs_user_id)));
    }

    private function lock_name($userId, $cs_user_id) {
        return 'cs_login_' . md5((string)$userId !== '' ? (string)$userId : "no userId $cs_user_id");
    }

    /**
     * Whether this Garmin user may sign in now. Call it, and store the login, with $store: under the lock.
     * Once only Garmin is left to tell, signing in calls that off: the user has just connected again.
     *
     * @param callable $store stores the login, its result is returned
     * @param callable $refused called when it's refused, still under the lock: keeps the new Garmin credentials, so that
     *                          the job also removes the consent the user has just given
     * @return array [ALLOWED, REFUSED or UNKNOWN (the database, or the lock: try again), what $store returned]
     */
    function sign_in($userId, callable $store, callable $refused) {
        try {
            if (!$this->lock($userId)) {
                return [self::UNKNOWN, NULL];
            }
            try {
                $id = $this->sql->escape($userId);
                $row = $this->rows("SELECT deletion_state FROM user_deletions WHERE userId = '$id'")[0] ?? NULL;
                if ($row && $row['deletion_state'] !== self::GARMIN) {
                    $refused();
                    return [self::REFUSED, NULL];
                }
                if ($row) {
                    $this->change("DELETE FROM user_deletions WHERE userId = '$id'");
                }
                return [self::ALLOWED, $store()];
            } finally {
                $this->unlock($userId);
            }
        } catch (RuntimeException $e) {
            error_log('account deletion: login not checked, ' . $e->getMessage());
            return [self::UNKNOWN, NULL];
        }
    }

    /** An OAuth 1.0 login that was refused: Garmin has to be told about it too */
    function add_oauth1_login($userId, $token, $secret) {
        $id = $this->sql->escape($userId);
        $row = $this->rows("SELECT oauth1_logins FROM user_deletions WHERE userId = '$id'")[0] ?? NULL;
        if ($row) {
            $logins = self::logins($row);
            $logins[] = [$token, $secret];
            $this->change(sprintf("UPDATE user_deletions SET oauth1_logins = '%s' WHERE userId = '%s'",
                                  $this->sql->escape(json_encode(array_values(array_unique($logins, SORT_REGULAR)))), $id));
        }
    }

    // =========================================================================
    // What Garmin still sends
    // =========================================================================

    function is_being_deleted($userId) {
        return (string)$userId !== '' && in_array((string)$userId, $this->deleted_users(), true);
    }

    /**
     * A decoded notification ([type => [entry, ...]]) without the users who deleted their account, whom Garmin may not have
     * disconnected yet. If the database can't tell, all of it: Garmin's data must not be lost for everybody else.
     */
    function without_deleted_users($data) {
        $users = $this->deleted_users();
        if (!count($users) || !is_array($data)) {
            return $data;
        }
        foreach ($data as $type => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            $kept = array_values(array_filter($entries, function ($entry) use ($users) {
                return !is_array($entry) || !is_scalar($entry['userId'] ?? NULL) || !in_array((string)$entry['userId'], $users, true);
            }));
            if (count($kept)) {
                $data[$type] = $kept;
            } else if (count($entries)) {
                unset($data[$type]);
            }
        }
        return $data;
    }

    /** Read each time: a user may ask while a task runs */
    private function deleted_users() {
        try {
            return array_map('strval', array_column($this->rows('SELECT userId FROM user_deletions WHERE userId IS NOT NULL'), 'userId'));
        } catch (RuntimeException $e) {
            error_log('account deletion: users not read, ' . $e->getMessage());
            return [];
        }
    }

    // =========================================================================
    // The job (connectstats/delete_requested.php)
    // =========================================================================

    /** @return array[] the requests that aren't finished, oldest first */
    function requests() {
        return $this->rows('SELECT cs_user_id, deletion_state, requested_at, next_try_at, attempts, last_error FROM user_deletions ORDER BY requested_at, cs_user_id');
    }

    /** @return array[] those that take too long, for the status check. Also what tells that the job doesn't run */
    function late() {
        return array_values(array_filter($this->requests(), function ($row) {
            return time() - intval($row['requested_at']) > (self::LATE_SECONDS[$row['deletion_state']] ?? 0);
        }));
    }

    /**
     * Work on the requests that are due. One that fails is noted and tried again later, the others go on.
     * @param bool $now also those whose time hasn't come
     * @param int|null $only one user
     * @return int how many failed
     */
    function run(callable $log, $now = false, $only = NULL) {
        if (intval($this->rows("SELECT GET_LOCK('cs_account_deletion', 0) AS l")[0]['l']) !== 1) {
            $log('another run is at work');
            return 0;
        }
        $failed = 0;
        try {
            foreach ($this->requests() as $row) {
                $id = intval($row['cs_user_id']);
                if (($only !== NULL && $id !== $only) || (!$now && intval($row['next_try_at']) > time())) {
                    continue;
                }
                $log("User $id: {$row['deletion_state']}, try " . (intval($row['attempts']) + 1));
                // Before the work: a run that is killed counts as a try
                $wait = min(self::MAX_RETRY_SECONDS, self::FIRST_RETRY_SECONDS * 2 ** min(10, intval($row['attempts'])));
                $this->change(sprintf('UPDATE user_deletions SET attempts = attempts + 1, next_try_at = %d WHERE cs_user_id = %d', time() + $wait, $id));
                try {
                    $error = $this->run_one($id, $log);
                } catch (RuntimeException $e) {
                    $error = $e->getMessage();
                }
                if ($error !== NULL) {
                    $failed++;
                    $log("User $id: NOT complete, $error");
                    $this->change(sprintf("UPDATE user_deletions SET last_error = '%s' WHERE cs_user_id = %d",
                                          $this->sql->escape(mb_strcut(mb_scrub($error), 0, 250)), $id));
                }
            }
        } finally {
            $this->sql->connection->query("SELECT RELEASE_LOCK('cs_account_deletion')");
        }
        return $failed;
    }

    /** @return string|null what is left to do, NULL when all is done */
    private function run_one($cs_user_id, callable $log) {
        // First, as Garmin stops sending then. Whatever they answer, our data goes
        $garmin_error = $this->tell_garmin($cs_user_id, $log);

        $row = $this->row($cs_user_id);
        if ($row && $row['deletion_state'] === self::DELETING) {
            // No users row: an earlier run was stopped right after its last step
            if (count($this->rows("SELECT cs_user_id FROM users WHERE cs_user_id = $cs_user_id"))) {
                (new UserDeletion($this->process, $cs_user_id, $log))->delete_requested();
            }
            $this->change(sprintf("UPDATE user_deletions SET deletion_state = '%s', attempts = 0, last_error = NULL, next_try_at = %d WHERE cs_user_id = %d",
                                  self::GARMIN, time() + self::FIRST_RETRY_SECONDS, $cs_user_id));
            error_log("account deletion: data of user $cs_user_id deleted");
        }
        return $this->finish($cs_user_id, $log) ? NULL : ($garmin_error ?? 'Garmin has to be told again');
    }

    /** Remove the request when there is nobody left to tell. Under the lock: a refused login may just have left credentials */
    private function finish($cs_user_id, callable $log) {
        $row = $this->row($cs_user_id);
        return !$row || $this->locked($row, function () use ($cs_user_id, $log) {
            $row = $this->row($cs_user_id);
            if ($row && ($this->has_oauth2($row['userId']) || count(self::logins($row)))) {
                return false;
            }
            // A refresh that failed while we tried was recorded with the user
            if ($row && (string)$row['userId'] !== '' && $this->sql->table_exists('error_garmin_oauth2')) {
                $this->change("DELETE FROM error_garmin_oauth2 WHERE json LIKE '%" . $this->sql->escape(addcslashes($row['userId'], '\\%_')) . "%'");
            }
            $this->change("DELETE FROM user_deletions WHERE cs_user_id = $cs_user_id");
            $log("User $cs_user_id: done");
            return true;
        });
    }

    /** @return string|null why Garmin has to be asked again */
    private function tell_garmin($cs_user_id, callable $log) {
        $row = $this->row($cs_user_id);
        return !$row ? NULL : $this->locked($row, function () use ($cs_user_id, $log) {
            // Read again: a login may have called it off while we waited
            $row = $this->row($cs_user_id);
            if (!$row) {
                return NULL;
            }
            $logins = self::logins($row);
            if (!$this->has_oauth2($row['userId']) && !count($logins)) {
                return NULL;
            }
            try {
                UserDeletion::tell_garmin($this->process, (string)$row['userId'], $logins, $log);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }
            $this->forget_credentials($row);
            return NULL;
        });
    }

    /**
     * For the operator: stop asking Garmin about a user whose data is gone. The consent may still exist there.
     * @return bool false: no such request, or our data isn't deleted yet
     */
    function give_up_garmin($cs_user_id) {
        $row = $this->row(intval($cs_user_id));
        return $row && $this->locked($row, function () use ($row) {
            $row = $this->row(intval($row['cs_user_id']));
            if (!$row || $row['deletion_state'] !== self::GARMIN) {
                return false;
            }
            $this->forget_credentials($row);
            $this->change('DELETE FROM user_deletions WHERE cs_user_id = ' . intval($row['cs_user_id']));
            return true;
        });
    }

    private function forget_credentials(array $row) {
        if ((string)$row['userId'] !== '') {
            $this->change("DELETE FROM garmin_oauth2 WHERE userId = '" . $this->sql->escape($row['userId']) . "'");
        }
        $this->change('UPDATE user_deletions SET oauth1_logins = NULL WHERE cs_user_id = ' . intval($row['cs_user_id']));
    }

    private function locked(array $row, callable $work) {
        $userId = (string)$row['userId'];
        $cs_user_id = intval($row['cs_user_id']);
        if (!$this->lock($userId, $cs_user_id)) {
            throw new RuntimeException('a login of this user is being stored');
        }
        try {
            return $work();
        } finally {
            $this->unlock($userId, $cs_user_id);
        }
    }

    // =========================================================================
    // Database: everything throws
    // =========================================================================

    /** The request of a user, NULL if there is none */
    function row($cs_user_id) {
        return $this->rows('SELECT * FROM user_deletions WHERE cs_user_id = ' . intval($cs_user_id))[0] ?? NULL;
    }

    private static function logins(array $row) {
        $logins = json_decode((string)$row['oauth1_logins'], true);
        return is_array($logins) ? $logins : [];
    }

    private function has_oauth2($userId) {
        return (string)$userId !== '' && count($this->rows("SELECT userId FROM garmin_oauth2 WHERE userId = '" . $this->sql->escape((string)$userId) . "'")) > 0;
    }

    private function rows($query) {
        $res = $this->sql->connection->query($query);
        if (!$res) {
            throw new RuntimeException('database: ' . $this->sql->connection->error);
        }
        return $res->fetch_all(MYSQLI_ASSOC);
    }

    private function change($query) {
        if (!$this->sql->connection->query($query)) {
            throw new RuntimeException('database: ' . $this->sql->connection->error);
        }
    }
}
