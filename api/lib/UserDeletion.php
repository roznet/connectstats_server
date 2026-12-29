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
 *  Deletes everything we hold about one user, and disconnects them from Garmin
 *  (api/connectstats/delete_user.php, designs/user-deletion.md). It can't be undone.
 *  AccountDeletion uses it for a user who asked in the app.
 *
 *  Any failed query throws: sql_helper's reads answer an empty list when they fail, and "no files"
 *  because of a database error would delete the rows and leave the files behind.
 *
 *  Every step can run again. The `users` row goes last, so that a run that stopped can be resumed.
 */
class UserDeletion {
    /** Rows deleted per query */
    const CHUNK = 1000;

    /** Tables with one user's rows, and the key their rows are deleted by. Never by user: most have no
     *  index on it, and a DELETE that scans locks the whole table, webhooks included. */
    const TABLES = [
        'activity_metrics' => 'file_id',
        'activity_efforts' => 'file_id',
        'activity_tracks' => 'file_id',
        'fitsession' => 'file_id',
        'weather' => 'file_id',
        'backfills' => 'backfill_id',
        'notifications' => 'notification_id',
        'notifications_devices' => 'device_token',
        'usage' => 'usage_id',
        'usage_summary' => 'usage_summary_id',
        'users_usage' => 'cs_user_id',
        'users_active' => 'cs_user_id',
        'mcp_history' => 'cs_user_id',
        'efforts_history' => 'cs_user_id',
        'health_settings' => 'cs_user_id',
        // What the steps above are found by
        'activities' => 'activity_id',
        'fitfiles' => 'file_id',
    ];

    private $process;
    private $sql;
    private $log;

    /** @var int[] every cs_user_id of this Garmin user (one, unless `users` has duplicates) */
    public $ids = [];
    /** @var string Garmin's userId, '' if we never had it */
    public $userId = '';
    /** @var array the users row asked for */
    public $user;

    /**
     * @param GarminProcess $process
     * @param callable $log called with one line of text
     * @throws RuntimeException if this isn't a user that can be deleted
     */
    function __construct($process, $cs_user_id, callable $log) {
        $this->process = $process;
        $this->sql = $process->sql;
        $this->log = $log;

        $rows = $this->rows(sprintf('SELECT cs_user_id, userId, created_ts FROM users WHERE cs_user_id = %d', intval($cs_user_id)));
        if (count($rows) != 1) {
            throw new RuntimeException('no such user');
        }
        $this->user = $rows[0];
        $this->ids = [intval($rows[0]['cs_user_id'])];
        $this->userId = (string)$rows[0]['userId'];
        if ($this->userId === GarminProcess::SMOKE_USER_ID) {
            throw new RuntimeException('this is the smoke test account');
        }
        if ($this->userId !== '') {
            if (!preg_match('/^[-A-Za-z0-9]+$/D', $this->userId)) {
                throw new RuntimeException('the Garmin userId of this user is not valid');
            }
            $this->ids = array_map('intval', $this->column("SELECT cs_user_id FROM users WHERE userId = '{$this->userId}'"));
        }
        // A login that points to two people: a human has to decide whose data it is
        $mixed = $this->column('SELECT token_id FROM tokens WHERE cs_user_id IN (' . $this->id_list() . ") AND userId <> '{$this->userId}'"
                               . ($this->userId !== '' ? " UNION SELECT token_id FROM tokens WHERE userId = '{$this->userId}' AND cs_user_id NOT IN (" . $this->id_list() . ')' : ''));
        if (count($mixed)) {
            throw new RuntimeException('logins (token_id ' . implode(', ', $mixed) . ') link this user to another one, look at them first');
        }
    }

    /**
     * What --execute must be given: only this user's, and only for an hour or two. It proves that the
     * report of the right user was just printed; it isn't a secret.
     */
    function confirmation($hours_ago = 0) {
        return substr(hash('sha256', implode('|', ['delete', implode(',', $this->ids), $this->userId, $this->user['created_ts'],
                                                   intdiv(time(), 3600) - $hours_ago])), 0, 10);
    }

    function is_confirmed($code) {
        return hash_equals($this->confirmation(), (string)$code) || hash_equals($this->confirmation(1), (string)$code);
    }

    // =========================================================================
    // Report
    // =========================================================================

    /** For a human to recognise the user: dates and counts, nothing personal */
    function summary() {
        $in = $this->id_list();
        $one = function ($query) { return $this->rows($query)[0]; };
        $use = $one("SELECT MAX(last_ts) AS last, MAX(days) AS days FROM users_usage WHERE cs_user_id IN ($in)");
        $act = $one("SELECT COUNT(*) AS n, FROM_UNIXTIME(MIN(startTimeInSeconds)) AS first, FROM_UNIXTIME(MAX(startTimeInSeconds)) AS last FROM activities WHERE cs_user_id IN ($in)");
        return [
            'User' => implode(', ', $this->ids) . ', since ' . $this->user['created_ts'],
            'Last use of the app' => $use['last'] ? sprintf('%s (%d days in all)', $use['last'], $use['days']) : 'never',
            'Activities' => $act['n'] > 0 ? sprintf('%d, from %s to %s', $act['n'], $act['first'], $act['last']) : 'none',
            'Garmin' => ['oauth2' => 'connected (OAuth 2.0)', 'oauth1' => 'connected (OAuth 1.0)', 'none' => 'NO CREDENTIALS: we cannot disconnect them there'][$this->garmin_method()],
        ];
    }

    /**
     * Rows of the user per table, wherever a table has a user column: also one that this class
     * doesn't know, added later or left from a removed feature. Scans tables of millions of rows.
     * Not `user_deletions`: that is the request itself (AccountDeletion), removed last.
     * @param string[] $ignore tables that may still have some
     * @return array table => count, only those with rows
     */
    function count_rows(array $ignore = []) {
        $ignore[] = 'user_deletions';
        $counts = [];
        $columns = $this->rows("SELECT c.table_name AS t, GROUP_CONCAT(c.column_name) AS cols FROM information_schema.columns c "
                               . "JOIN information_schema.tables b ON b.table_schema = c.table_schema AND b.table_name = c.table_name AND b.table_type = 'BASE TABLE' "
                               . "WHERE c.table_schema = DATABASE() AND c.column_name IN ('cs_user_id', 'userId') GROUP BY c.table_name ORDER BY c.table_name");
        foreach ($columns as $c) {
            if (in_array($c['t'], $ignore, true)) {
                continue;
            }
            $where = $this->where(explode(',', $c['cols']));
            $counts[$c['t']] = $where ? $this->count("FROM `{$c['t']}` WHERE $where") : 0;
        }
        $counts['assets'] = count($this->assets('assets'));
        $counts['assets_s3'] = count($this->assets('assets_s3'));
        foreach ($this->raw_tables() as $table) {
            $counts[$table] = $this->count("FROM `$table` WHERE " . $this->mentions($table));
        }
        return array_filter($counts);
    }

    // =========================================================================
    // Deletion, in this order
    // =========================================================================

    /** @return string how we can reach Garmin for this user: oauth2, oauth1 or none */
    function garmin_method() {
        if ($this->userId !== '' && $this->count("FROM garmin_oauth2 WHERE userId = '{$this->userId}'")) {
            return 'oauth2';
        }
        return count($this->oauth1_logins()) ? 'oauth1' : 'none';
    }

    private function oauth1_logins() {
        return $this->rows('SELECT DISTINCT userAccessToken, userAccessTokenSecret FROM tokens WHERE ' . $this->where(['cs_user_id', 'userId'])
                           . " AND userAccessToken <> '' AND userAccessTokenSecret <> ''");
    }

    /**
     * Remove the user's consent at Garmin, which stops its pushes. First, while we have the credentials.
     * Garmin then sends a deregistration webhook, which finds nothing left to clear.
     * @throws RuntimeException if Garmin didn't confirm: nothing was deleted
     */
    function disconnect_garmin() {
        $method = $this->garmin_method();
        if ($method === 'none') {
            throw new RuntimeException('no Garmin credentials for this user, so we cannot disconnect them there');
        }
        self::tell_garmin($this->process, $this->userId, array_map('array_values', $this->oauth1_logins()), $this->log);
    }

    /**
     * Disconnect a user at Garmin with their OAuth 2.0 credentials, which stand for the whole Garmin user, or else with
     * each of their OAuth 1.0 logins.
     * @param array $oauth1_logins [[userAccessToken, userAccessTokenSecret], ...]
     * @throws RuntimeException if Garmin didn't confirm
     */
    static function tell_garmin($process, $userId, array $oauth1_logins, callable $log) {
        $check = function ($http, $body) use ($log) {
            if ($http < 200 || $http >= 300) {
                throw new RuntimeException(sprintf('Garmin did not confirm the disconnection (http %d %s)', $http, substr((string)$body, 0, 200)));
            }
            $log("Garmin: disconnected (http $http)");
        };
        if ($process->oauth2->has_credentials($userId)) {
            list($http, $body) = $process->oauth2->delete_registration($userId);
            $check($http, $body);
            return;
        }
        $url = $process->api_config['url_user_registration'] ?? NULL;
        if (!$url) {
            throw new RuntimeException('url_user_registration is missing from the config');
        }
        foreach ($oauth1_logins as list($token, $secret)) {
            $header = $process->auth->authorization_header($url, $token, $secret, NULL, NULL, 'DELETE');
            list($http, $body) = $process->oauth2->http('DELETE', $url, [$header]);
            if ($http == 401 && stripos((string)$body, 'OAuthToken is invalid') !== false) {
                $log('Garmin: a login was already disconnected');
                continue;
            }
            $check($http, $body);
        }
    }

    /**
     * Everything we hold.
     * @throws RuntimeException at the first failure: run it again
     */
    function delete_all() {
        // The app and the MCP clients out first, so that nothing new comes in
        $by_user = $this->where(['cs_user_id', 'userId']);
        $queries = ["UPDATE tokens SET userAccessTokenSecret = NULL, server_token_hash = NULL WHERE $by_user"];
        if ($this->userId !== '') {
            $queries[] = "DELETE FROM garmin_oauth2 WHERE userId = '{$this->userId}'";
        }
        if (!$this->process->mcp()->sign_out($queries, 'SELECT cs_user_id FROM users WHERE cs_user_id IN (' . $this->id_list() . ')', 'deleted')) {
            throw new RuntimeException('could not end the logins');
        }
        $this->say('Logins and MCP connections ended');
        $this->delete_data();
        $this->delete_user();
    }

    /**
     * The same for a user who asked in the app: AccountDeletion has ended the logins, and keeps what is needed to tell
     * Garmin. The check of every table comes before the user's row goes, so that a later run can finish what is left.
     * @throws RuntimeException at the first failure, or when rows are left: run it again
     */
    function delete_requested() {
        $this->delete_data();
        $left = $this->count_rows(['tokens', 'users', 'garmin_oauth2']);
        if (count($left)) {
            throw new RuntimeException('rows are left in ' . implode(', ', array_keys($left)));
        }
        $this->delete_user();
    }

    private function delete_data() {
        $this->clean_raw_tables();

        // Before the files' rows, which are how they are found
        $this->delete_assets('assets');
        $this->delete_assets('assets_s3');

        $files = $this->column('SELECT file_id FROM fitfiles WHERE ' . $this->where(['cs_user_id', 'userId']));
        $activities = $this->column('SELECT activity_id FROM activities WHERE ' . $this->where(['cs_user_id', 'userId']));
        foreach (['activity_metrics', 'activity_efforts', 'activity_tracks', 'fitsession', 'weather', 'cache_fitfiles_map'] as $table) {
            $this->delete_by_key($table, 'file_id', $files);
        }
        foreach (['notifications_activities', 'cache_activities_map'] as $table) {
            $this->delete_by_key($table, 'activity_id', $activities);
        }

        // Takes the lock of the health flag, against a push being stored
        if ($this->process->health()->delete_users($this->ids) === false) {
            throw new RuntimeException('could not delete the health data');
        }
        $this->delete_mcp();
        foreach (self::TABLES as $table => $key) {
            if ($this->sql->table_exists($table)) {
                $where = $this->where($this->user_columns($table));
                $this->delete_by_key($table, $key, $this->column("SELECT DISTINCT `$key` FROM `$table` WHERE $where"));
            }
        }
    }

    /** The FIT files, then their rows. A file that can't be deleted keeps its row, and stops everything */
    private function delete_assets($table) {
        $bucket = $this->process->api_config['save_to_s3_bucket'] ?? NULL;
        $n = 0;
        foreach (array_chunk($this->assets($table), self::CHUNK) as $rows) {
            $paths = [];
            foreach ($rows as $row) {
                if (substr((string)$row['path'], 0, 3) == 's3:') {
                    $paths[] = substr($row['path'], 3);
                }
            }
            if (count($paths)) {
                $failed = $bucket ? $this->process->delete_many_from_s3_bucket($bucket, $paths) : false;
                if ($failed === false || count($failed)) {
                    throw new RuntimeException(sprintf('%s stored files could not be deleted', $failed ? count($failed) : count($paths)));
                }
                $n += count($paths);
            }
            $this->delete_by_key($table, 'asset_id', array_column($rows, 'asset_id'), false);
        }
        if ($n) {
            $this->say("Stored files: $n deleted");
        }
    }

    private function assets($table) {
        return $this->rows("SELECT a.asset_id, a.path FROM `$table` a JOIN fitfiles f ON a.file_id = f.file_id WHERE " . $this->where(['cs_user_id', 'userId'], 'f.'));
    }

    private function delete_mcp() {
        $in = $this->id_list();
        $connections = $this->column("SELECT connection_id FROM mcp_connections WHERE cs_user_id IN ($in)");
        $logins = $this->column("SELECT login_id FROM mcp_pairings WHERE cs_user_id IN ($in) AND login_id IS NOT NULL");
        // Tokens first: a connection must not go without its tokens
        $this->delete_by_key('mcp_tokens', 'connection_id', $connections);
        $this->delete_by_key('mcp_connections', 'connection_id', $connections);
        $this->delete_by_key('mcp_logins', 'login_id', $logins);
        $this->delete_by_key('mcp_pairings', 'pairing_id', $this->column("SELECT pairing_id FROM mcp_pairings WHERE cs_user_id IN ($in)"));
    }

    /** The logins and the user, unless they logged in again meanwhile */
    private function delete_user() {
        $conn = $this->sql->connection;
        $by_user = $this->where(['cs_user_id', 'userId']);
        if (!$conn->begin_transaction()) {
            throw new RuntimeException('database: ' . $conn->error);
        }
        try {
            if (count($this->rows("SELECT token_id FROM tokens WHERE $by_user AND (userAccessTokenSecret IS NOT NULL OR server_token_hash IS NOT NULL) FOR UPDATE"))) {
                throw new RuntimeException('the user logged in again during the deletion. Their earlier data is gone, the new login stays: ask them before running this again');
            }
            $this->change("DELETE FROM tokens WHERE $by_user");
            $this->change('DELETE FROM users WHERE cs_user_id IN (' . $this->id_list() . ')');
            if (!$conn->commit()) {
                throw new RuntimeException('database: ' . $conn->error);
            }
        } catch (RuntimeException $e) {
            $conn->rollback();
            throw $e;
        }
        $this->say('Logins and user: deleted');
    }

    // =========================================================================
    // Garmin's raw notifications and the error tables
    // =========================================================================

    private function raw_tables() {
        $tables = ['cache_activities', 'cache_fitfiles'];
        foreach ($this->rows("SHOW TABLES LIKE 'error\\_%'") as $row) {
            $tables[] = array_values($row)[0];
        }
        return $tables;
    }

    /** Garmin's identifiers of the user, as they appear in a raw notification */
    private function identifiers() {
        $tokens = $this->column('SELECT DISTINCT userAccessToken FROM tokens WHERE ' . $this->where(['cs_user_id', 'userId']) . " AND userAccessToken <> ''");
        return ['userId' => $this->userId === '' ? [] : [$this->userId], 'userAccessToken' => $tokens];
    }

    private function mentions($table) {
        $is_cache = strpos($table, 'cache_') === 0;
        $like = [];
        foreach ($this->identifiers() as $field => $values) {
            foreach ($values as $value) {
                // Our own json_encode wrote the caches; the error tables have any text
                $text = $this->sql->escape(addcslashes($is_cache ? sprintf('"%s":"%s"', $field, $value) : $value, '\\%_'));
                $like[] = "json LIKE '%$text%'";
                if (!$is_cache) {
                    $like[] = "message LIKE '%$text%'";
                }
            }
        }
        return count($like) ? '(' . implode(' OR ', $like) . ')' : '1 = 0';
    }

    private function clean_raw_tables() {
        $identifiers = $this->identifiers();
        foreach ($this->raw_tables() as $table) {
            $where = $this->mentions($table);
            if (strpos($table, 'cache_') !== 0) {
                // No key, and only kept to investigate errors
                $n = $this->change("DELETE FROM `$table` WHERE $where");
                if ($n) {
                    $this->say("$table: $n deleted");
                }
                continue;
            }
            $changed = 0;
            foreach ($this->column("SELECT cache_id FROM `$table` WHERE $where") as $cache_id) {
                // One notification can hold several users' data: the others keep theirs, it may not be processed yet
                $row = $this->rows(sprintf("SELECT json FROM `$table` WHERE cache_id = %d", $cache_id))[0] ?? NULL;
                $json = $row ? self::without_user($row['json'], $identifiers) : NULL;
                if ($json === NULL) {
                    $this->change(sprintf("DELETE FROM `$table` WHERE cache_id = %d", $cache_id));
                } else {
                    // ts as it was: the maintenance deletes by age
                    $this->change(sprintf("UPDATE `$table` SET json = '%s', ts = ts WHERE cache_id = %d", $this->sql->escape($json), $cache_id));
                }
                $changed++;
            }
            if ($changed) {
                $this->say("$table: removed from $changed notifications");
            }
        }
    }

    /**
     * A notification ({"activities": [{"userId": ...}, ...]}) without one user's entries.
     * @return string|null NULL when nothing else is in it
     */
    static function without_user($json, array $identifiers) {
        // Objects: arrays would turn an empty {} into []
        $data = json_decode((string)$json);
        if (!is_object($data)) {
            return NULL;
        }
        $left = 0;
        foreach (get_object_vars($data) as $type => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            $data->$type = array_values(array_filter($entries, function ($entry) use ($identifiers) {
                foreach ($identifiers as $field => $values) {
                    if (isset($entry->$field) && in_array((string)$entry->$field, $values, true)) {
                        return false;
                    }
                }
                return true;
            }));
            $left += count($data->$type);
        }
        return $left ? json_encode($data, JSON_PRESERVE_ZERO_FRACTION) : NULL;
    }

    // =========================================================================
    // Database: everything throws
    // =========================================================================

    private function id_list() {
        return implode(',', $this->ids);
    }

    /** @param string[] $columns those of cs_user_id and userId that the table has. '' if neither helps */
    private function where(array $columns, $prefix = '') {
        $or = [];
        if (in_array('cs_user_id', $columns)) {
            $or[] = "{$prefix}cs_user_id IN (" . $this->id_list() . ')';
        }
        if (in_array('userId', $columns) && $this->userId !== '') {
            $or[] = "{$prefix}userId = '{$this->userId}'";
        }
        return count($or) ? '(' . implode(' OR ', $or) . ')' : '';
    }

    private function user_columns($table) {
        return $this->column("SELECT column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '$table' AND column_name IN ('cs_user_id', 'userId')");
    }

    private function delete_by_key($table, $key, array $values, $say = true) {
        $n = 0;
        foreach (array_chunk($values, self::CHUNK) as $chunk) {
            $list = implode(',', array_map(function ($v) { return "'" . $this->sql->escape((string)$v) . "'"; }, $chunk));
            $n += $this->change("DELETE FROM `$table` WHERE `$key` IN ($list)");
        }
        if ($n && $say) {
            $this->say("$table: $n deleted");
        }
    }

    private function rows($query) {
        $res = $this->sql->connection->query($query);
        if (!$res) {
            throw new RuntimeException('database: ' . $this->sql->connection->error);
        }
        return $res->fetch_all(MYSQLI_ASSOC);
    }

    /** The first column */
    private function column($query) {
        return array_map(function ($row) { return array_values($row)[0]; }, $this->rows($query));
    }

    private function count($from) {
        return intval($this->column("SELECT COUNT(*) $from")[0]);
    }

    private function change($query) {
        if (!$this->sql->connection->query($query)) {
            throw new RuntimeException('database: ' . $this->sql->connection->error);
        }
        return $this->sql->connection->affected_rows;
    }

    private function say($line) {
        ($this->log)($line);
    }
}
