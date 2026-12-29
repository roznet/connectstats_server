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
 * Garmin activity backfill (see designs/backfill.md).
 *
 * Garmin only pushes activities uploaded after a user connects. A backfill request asks
 * Garmin to push a past time window again: the reply is 202 and the activities and FIT files
 * then arrive later through the ordinary webhooks, which store them as usual.
 *
 * - Each request covers at most one window of `backfill_window_days` (30: Garmin refuses
 *   longer ranges), newest first.
 * - One row per window in `backfills`, created up front with status 'queued', so a window is
 *   never requested twice: UNIQUE (cs_user_id, kind, seq), INSERT IGNORE.
 * - Each window is sent by its own queue task (garmin/runbackfill.php), paced
 *   `backfill_pace_seconds` apart.
 * - Garmin's answers: 202 requested, 409 already requested (done, nothing to do),
 *   412 the user didn't grant historical data (no point trying the other windows),
 *   401 after one token refresh: the grant is gone. 429, 5xx and no answer: try again later.
 *
 * Historical data is a separate consent at Garmin. Without it nothing is sent: 'no_permission'
 * rows record that the history is still owed and for which dates. The app is told
 * (needs_permission), and a later login that grants it starts the backfill.
 *
 * Phase 1 is the automatic initial backfill of a new user ('initial', backfill_initial_days).
 *
 * Health data (designs/health-mcp.md, "Backfill"): one kind per health type (HEALTH_KINDS),
 * started when the user turns health on or by the login that grants it (maybe_start_health), or by
 * hand with connectstats/health.php. Each run adds older windows before the oldest
 * one already requested, back to Garmin's limit of a month (HEALTH_MAX_DAYS). Two differences
 * with activities: a health backfill doesn't silence activity notifications
 * (backfill_end_for_users), and its 412 only removes the historical data permission when
 * Garmin's message names it.
 */
class Backfill {

    const DEFAULT_URL = 'https://apis.garmin.com/wellness-api/rest/backfill/activities';

    /** Health backfill URL: the type's name is appended (config url_oauth2_backfill_health) */
    const DEFAULT_HEALTH_URL = 'https://apis.garmin.com/wellness-api/rest/backfill/';

    /**
     * Kind (VARCHAR(16)) => Garmin's backfill name, the push name for every type we store
     * (it differs for two we don't: pulseOx, respiration)
     */
    const HEALTH_KINDS = [
        'h_dailies' => 'dailies',
        'h_sleeps' => 'sleeps',
        'h_hrv' => 'hrv',
        'h_stress' => 'stressDetails',
        'h_metrics' => 'userMetrics',
        'h_skintemp' => 'skinTemp',
        'h_breathing' => 'breathingVariations',
        'h_bodycomp' => 'bodyComps',
        'h_bloodpress' => 'bloodPressures',
    ];

    /**
     * How far back a health window may start. Garmin answers 400, "before min start time", when
     * it starts more than 31 days ago, even if part of it is recent (seen on 2026-12-22). A day
     * less, as the windows are sent one by one and may be retried.
     */
    const HEALTH_MAX_DAYS = 30;

    const KIND_INITIAL = 'initial';

    // Statuses: queued -> requested | duplicate | no_permission | failed (retry keeps queued)
    const QUEUED = 'queued';
    const REQUESTED = 'requested';
    const DUPLICATE = 'duplicate';
    const NO_PERMISSION = 'no_permission';
    const FAILED = 'failed';

    const MAX_ATTEMPTS = 4;

    const PERMISSION = 'HISTORICAL_DATA_EXPORT';

    /** Value of the `backfill` field in the app's login and search answers */
    const APP_NEEDS_PERMISSION = 'needs_permission';

    private $process;
    private $sql;

    /** @param GarminProcess $process */
    function __construct($process) {
        $this->process = $process;
        $this->sql = $process->sql;
    }

    // =========================================================================
    // Config
    // =========================================================================

    // read from the process each time, so a config changed after construction applies
    function config_int($key, $default) {
        return isset($this->process->api_config[$key]) ? intval($this->process->api_config[$key]) : $default;
    }

    /** 0 turns the automatic backfill off */
    function initial_days() {
        return max(0, $this->config_int('backfill_initial_days', 90));
    }

    function window_seconds() {
        return max(1, $this->config_int('backfill_window_days', 30)) * 86400;
    }

    function pace_seconds() {
        return max(0, $this->config_int('backfill_pace_seconds', 120));
    }

    /** A user counts as new for this many days after their `users` row was created */
    function new_user_days() {
        return max(1, $this->config_int('backfill_new_user_days', 7));
    }

    // Not 'url_backfill_activities': older configs still hold that OAuth 1.0 key, a sprintf
    // template on the OAuth 1.0 host that a Bearer request can't use.
    function url() {
        return $this->process->api_config['url_oauth2_backfill_activities'] ?? self::DEFAULT_URL;
    }

    static function is_health_kind($kind) {
        return is_string($kind) && isset(self::HEALTH_KINDS[$kind]);
    }

    /** Garmin's backfill URL for a kind of backfill */
    function url_for_kind($kind) {
        if (self::is_health_kind($kind)) {
            return ($this->process->api_config['url_oauth2_backfill_health'] ?? self::DEFAULT_HEALTH_URL) . self::HEALTH_KINDS[$kind];
        }
        return $this->url();
    }

    // =========================================================================
    // Schema
    // =========================================================================

    /**
     * Created with its keys, as ensure_schema's loop only creates plain columns.
     *
     * Databases from before 2020 may still hold a `backfills` table of the old OAuth 1.0
     * backfill code (removed in e26eef7: token_id, summaryStartTimeInSeconds...). Production
     * had one, empty: kept as is, every insert of the new code failed silently. An old-format
     * table is dropped when empty, renamed `<table>_legacy` otherwise, then created anew.
     * ($table is for the tests only)
     */
    static function create_table($sql, $table = 'backfills') {
        if ($sql->table_exists($table)) {
            if ($sql->query_first_row(sprintf("SHOW COLUMNS FROM `%s` LIKE 'kind'", $table))) {
                return;
            }
            $row = $sql->query_first_row(sprintf('SELECT COUNT(*) AS n FROM `%s`', $table));
            if ($row && intval($row['n']) == 0) {
                error_log(sprintf('backfill: dropping the empty old-format %s table', $table));
                $sql->execute_query(sprintf('DROP TABLE `%s`', $table));
            } else {
                error_log(sprintf('backfill: renaming the old-format %s table to %s_legacy', $table, $table));
                $sql->execute_query(sprintf('RENAME TABLE `%s` TO `%s_legacy`', $table, $table));
            }
        }
        $sql->execute_query(
            'CREATE TABLE IF NOT EXISTS `' . $table . '` ('
            . 'backfill_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
            . 'cs_user_id BIGINT(20) UNSIGNED NOT NULL, '
            . 'userId VARCHAR(128), '
            . "kind VARCHAR(16) NOT NULL, "
            . 'seq INT UNSIGNED NOT NULL, '
            . 'start_ts BIGINT(20) UNSIGNED NOT NULL, '
            . 'end_ts BIGINT(20) UNSIGNED NOT NULL, '
            . "status VARCHAR(16) NOT NULL DEFAULT 'queued', "
            . 'http_status INT, '
            . 'attempts INT UNSIGNED DEFAULT 0, '
            . 'message VARCHAR(256), '
            . 'requested_ts DATETIME, '
            . 'ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
            . 'created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP, '
            . 'UNIQUE KEY user_kind_seq (cs_user_id, kind, seq)'
            . ') ENGINE=INNODB DEFAULT CHARSET=utf8');
    }

    // =========================================================================
    // Trigger
    // =========================================================================

    /**
     * Start the initial backfill of a new user, if they have none yet. Called at login
     * (OAuth 2.0) and at most once a day per user from record_usage, so cheap.
     *
     * Without the historical data permission nothing is sent, the range is kept as a
     * 'no_permission' row. Once a login grants it, that same range is requested, however long
     * ago the user joined: what came after it was pushed as it happened.
     *
     * Not for: users created more than backfill_new_user_days ago (existing users: run
     * connectstats/backfill.php by hand), users without OAuth 2.0 credentials (Garmin only
     * accepts the request with a Bearer token; tried again the next day), the smoke account.
     *
     * @param bool $at_login the user just logged in: if their permissions couldn't be read, a
     *                       backfill refused earlier is tried once, Garmin's answer will tell
     * @return int number of windows queued (0 if nothing was started)
     */
    function maybe_start_initial($cs_user_id, $at_login = false) {
        $cs_user_id = intval($cs_user_id);
        if ($cs_user_id <= 0 || $this->initial_days() == 0) {
            return 0;
        }
        $user = $this->sql->query_first_row(sprintf(
            'SELECT cs_user_id, userId, UNIX_TIMESTAMP(created_ts) AS created FROM users WHERE cs_user_id = %d', $cs_user_id));
        if (!$user || empty($user['userId']) || $user['userId'] === GarminProcess::SMOKE_USER_ID) {
            return 0;
        }
        if ($this->has_backfill($cs_user_id, self::KIND_INITIAL)) {
            return 0;
        }
        $refused = $this->refused_range($cs_user_id, self::KIND_INITIAL);
        if (!$refused && intval($user['created']) < time() - $this->new_user_days() * 86400) {
            return 0;
        }
        if (!$this->process->oauth2->has_credentials($user['userId'])) {
            $this->process->log('INFO', 'backfill: cs_user_id %d has no OAuth 2.0 credentials, not started', $cs_user_id);
            return 0;
        }
        $granted = $this->process->oauth2->has_permission($user['userId'], self::PERMISSION);
        if ($refused) {
            // Already refused once: only try again when it was, or may have been, granted since
            return $granted === true || ($granted === NULL && $at_login) ? $this->start($cs_user_id, $user['userId'], self::KIND_INITIAL, $refused[0], $refused[1]) : 0;
        }
        // One clock read: a second passing between two would make the range longer than
        // initial_days, and add a window of a few seconds
        $now = time();
        $from = $now - $this->initial_days() * 86400;
        if ($granted === false) {
            $this->store_refused($cs_user_id, $user['userId'], self::KIND_INITIAL, $from, $now);
            return 0;
        }
        // Granted, or unknown: Garmin's answer will tell (412)
        return $this->start($cs_user_id, $user['userId'], self::KIND_INITIAL, $from, $now);
    }

    /** A backfill was queued or sent. One refused for lack of permission doesn't count. */
    function has_backfill($cs_user_id, $kind) {
        $row = $this->sql->query_first_row(sprintf("SELECT backfill_id FROM backfills WHERE cs_user_id = %d AND kind = '%s' AND status != '%s' LIMIT 1",
                                                   intval($cs_user_id), $this->sql->escape($kind), self::NO_PERMISSION));
        return $row ? true : false;
    }

    /** Whether any health history was asked for, and neither refused nor failed */
    function has_health_history($cs_user_id) {
        $row = $this->sql->query_first_row(sprintf("SELECT backfill_id FROM backfills WHERE cs_user_id = %d AND kind IN ('%s') AND status NOT IN ('%s', '%s') LIMIT 1",
                                                   intval($cs_user_id), implode("','", array_keys(self::HEALTH_KINDS)), self::NO_PERMISSION, self::FAILED));
        return $row ? true : false;
    }

    /** @return array|null [from_ts, to_ts] still owed to the user for lack of permission */
    function refused_range($cs_user_id, $kind) {
        $row = $this->sql->query_first_row(sprintf("SELECT MIN(start_ts) AS from_ts, MAX(end_ts) AS to_ts FROM backfills WHERE cs_user_id = %d AND kind = '%s' AND status = '%s'",
                                                   intval($cs_user_id), $this->sql->escape($kind), self::NO_PERMISSION));
        return isset($row['from_ts']) ? [intval($row['from_ts']), intval($row['to_ts'])] : NULL;
    }

    /**
     * Whether an activity is in the user's initial backfill: then its FIT file is downloaded
     * at any age (the range gets older while it waits for the permission).
     */
    function in_initial_backfill($cs_user_id, $start_ts) {
        $row = $this->sql->query_first_row(sprintf("SELECT backfill_id FROM backfills WHERE cs_user_id = %d AND kind = '%s' AND start_ts <= %d AND end_ts >= %d AND status IN ('%s', '%s', '%s') LIMIT 1",
                                                   intval($cs_user_id), self::KIND_INITIAL, intval($start_ts), intval($start_ts),
                                                   self::QUEUED, self::REQUESTED, self::DUPLICATE));
        return $row ? true : false;
    }

    /** One row for the whole range, never sent: start() replaces it by the real windows */
    private function store_refused($cs_user_id, $userId, $kind, $from_ts, $to_ts) {
        $this->sql->execute_query(sprintf(
            "INSERT IGNORE INTO backfills (cs_user_id, userId, kind, seq, start_ts, end_ts, status, message) VALUES (%d, '%s', '%s', 0, %d, %d, '%s', 'not sent: permission not granted at login')",
            $cs_user_id, $this->sql->escape($userId), $this->sql->escape($kind), $from_ts, $to_ts, self::NO_PERMISSION));
    }

    /**
     * The user would get their history by logging in again and allowing historical data:
     * reported to the app, which explains it. False for users no backfill was tried for.
     */
    function needs_permission($cs_user_id) {
        return $this->initial_days() > 0
            && !$this->has_backfill($cs_user_id, self::KIND_INITIAL)
            && $this->refused_range($cs_user_id, self::KIND_INITIAL) !== NULL;
    }

    /**
     * Split [from, to] into windows, newest first, store them and queue one task each,
     * paced. A window already stored for this user and kind is skipped (INSERT IGNORE on
     * the unique key), so two concurrent starts queue each window once. Windows refused
     * earlier for lack of permission are replaced.
     *
     * @param int $first_seq  seq of the first window (health backfills extending an earlier one)
     * @param int $first_slot pacing slots already taken by the caller, so several kinds queued
     *                        together are paced as one sequence
     * @return int number of windows queued
     * @throws RuntimeException if the queue can't be reached: nothing is changed then, so it
     *                          can be tried again (a window without a task would never be sent)
     */
    function start($cs_user_id, $userId, $kind, $from_ts, $to_ts, $first_seq = 0, $first_slot = 0) {
        $queue = $this->process->open_queue();
        $this->sql->execute_query(sprintf("DELETE FROM backfills WHERE cs_user_id = %d AND kind = '%s' AND status = '%s'",
                                          intval($cs_user_id), $this->sql->escape($kind), self::NO_PERMISSION));
        $windows = self::windows($from_ts, $to_ts, $this->window_seconds());
        $queued = 0;
        $now = time();
        foreach ($windows as $i => list($start, $end)) {
            $seq = intval($first_seq) + $i;
            $stmt = $this->sql->connection->prepare(
                'INSERT IGNORE INTO backfills (cs_user_id, userId, kind, seq, start_ts, end_ts, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
            if (!$stmt) {
                $this->process->log('ERROR', 'backfill: prepare failed %s', $this->sql->connection->error);
                return $queued;
            }
            $status = self::QUEUED;
            $stmt->bind_param('issiiis', $cs_user_id, $userId, $kind, $seq, $start, $end, $status);
            $inserted = $stmt->execute() && $stmt->affected_rows == 1;
            $backfill_id = intval($stmt->insert_id);
            $stmt->close();
            if (!$inserted) {
                continue;
            }
            $slot = intval($first_slot) + $queued;
            $not_before = $slot == 0 ? NULL : $now + $slot * $this->pace_seconds();
            $this->queue_task($backfill_id, $not_before, $queue);
            $queued++;
        }
        $this->process->log('INFO', 'backfill: %s for cs_user_id %d, %d windows queued from %s', $kind, $cs_user_id, $queued, date('Y-m-d', $from_ts));
        return $queued;
    }

    /**
     * Health backfill of one user: for each type, $days more before the oldest window already
     * requested (before now the first time), never further back than HEALTH_MAX_DAYS. Windows
     * that failed or were refused don't count as requested: they are removed, and the dates
     * still within reach are asked again. All types are paced as one sequence.
     *
     * @param array $kinds health kinds (default all)
     * @return array kind => [from_ts, to_ts, windows queued], from = to when nothing is left to ask
     * @throws RuntimeException if the queue can't be reached: checked before anything changes
     */
    function start_health($cs_user_id, $userId, $days, array $kinds = []) {
        $cs_user_id = intval($cs_user_id);
        $days = max(1, intval($days));
        $kinds = count($kinds) ? array_values(array_filter($kinds, [self::class, 'is_health_kind'])) : array_keys(self::HEALTH_KINDS);
        $this->process->open_queue(); // only a check, it throws: start() opens its own
        $now = time();
        $limit = $now - self::HEALTH_MAX_DAYS * 86400;
        $slot = 0;
        $rv = [];
        foreach ($kinds as $kind) {
            $where = sprintf("cs_user_id = %d AND kind = '%s'", $cs_user_id, $this->sql->escape($kind));
            $last = $this->sql->query_first_row("SELECT MAX(end_ts) AS end_ts FROM backfills WHERE $where");
            $this->sql->execute_query(sprintf("DELETE FROM backfills WHERE %s AND status IN ('%s', '%s')", $where, self::NO_PERMISSION, self::FAILED));
            $asked = $this->sql->query_as_array("SELECT start_ts, end_ts, seq FROM backfills WHERE $where ORDER BY start_ts DESC") ?: [];

            $to = count($asked) ? intval($last['end_ts']) : $now;
            $oldest = count($asked) ? min(array_map('intval', array_column($asked, 'start_ts'))) : $now;
            $seq = count($asked) ? max(array_map('intval', array_column($asked, 'seq'))) + 1 : 0;
            $n = 0;
            $ranges = self::missing_ranges(max($limit, $oldest - $days * 86400), $to, $asked);
            foreach ($ranges as list($start, $end)) {
                $queued = $this->start($cs_user_id, $userId, $kind, $start, $end, $seq, $slot);
                $seq += $queued;
                $slot += $queued;
                $n += $queued;
            }
            $rv[$kind] = count($ranges) ? [end($ranges)[0], $ranges[0][1], $n] : [$limit, $limit, 0];
        }
        return $rv;
    }

    /**
     * The health history of a user whose flag is on, once Garmin may send it: the month Garmin
     * gives, for the types not asked yet. Called when they turn health on and at each login, which
     * is what grants the permissions: a login that can't grant it leaves nothing behind, and the
     * next one asks. Permissions that couldn't be read: asked, Garmin's answer will tell (412).
     * @return int number of windows queued
     * @throws RuntimeException if the queue can't be reached
     */
    function maybe_start_health($cs_user_id) {
        $health = $this->process->health();
        $settings = $health->settings($cs_user_id);
        if (!$settings || !intval($settings['enabled'])) {
            return 0;
        }
        $userId = $settings['userId'];
        if (!$this->process->oauth2->has_credentials($userId)
            || $this->process->oauth2->has_permission($userId, $health->permission_name()) === false
            || $this->process->oauth2->has_permission($userId, self::PERMISSION) === false) {
            return 0;
        }
        return array_sum(array_column($this->start_health($cs_user_id, $userId, self::HEALTH_MAX_DAYS), 2));
    }

    /**
     * The parts of [from, to] that no window covers, newest first.
     * @param array $windows rows with start_ts and end_ts, newest first
     * @return array of [start_ts, end_ts]
     */
    static function missing_ranges($from_ts, $to_ts, array $windows) {
        $rv = [];
        $end = intval($to_ts);
        foreach ($windows as $w) {
            $start = max($from_ts, intval($w['end_ts']));
            if ($start < $end) {
                $rv[] = [$start, $end];
            }
            $end = min($end, intval($w['start_ts']));
        }
        if ($from_ts < $end) {
            $rv[] = [$from_ts, $end];
        }
        return $rv;
    }

    /**
     * Windows of at most $window seconds covering [from, to], newest first.
     * @return array of [start_ts, end_ts]
     */
    static function windows($from_ts, $to_ts, $window) {
        $rv = [];
        $end = intval($to_ts);
        $from_ts = intval($from_ts);
        while ($end > $from_ts) {
            $start = max($from_ts, $end - $window);
            $rv[] = [$start, $end];
            $end = $start;
        }
        return $rv;
    }

    function queue_task($backfill_id, $not_before_ts = NULL, $queue = NULL) {
        // relative to the caller's directory, api/connectstats or api/garmin
        $this->process->exec(sprintf('php ../garmin/runbackfill.php %d', intval($backfill_id)), '/dev/null', $not_before_ts, $queue);
    }

    // =========================================================================
    // Request
    // =========================================================================

    function row($backfill_id) {
        return $this->sql->query_first_row(sprintf('SELECT * FROM backfills WHERE backfill_id = %d', intval($backfill_id)));
    }

    /**
     * Send one window's request to Garmin, if it's still queued.
     * @return string|null the status after the call, NULL if there's no such row
     */
    function run($backfill_id) {
        $row = $this->row($backfill_id);
        if (!$row) {
            return NULL;
        }
        if ($row['status'] !== self::QUEUED) {
            return $row['status'];
        }
        if ($this->process->account_deletion()->is_being_deleted($row['userId'])) {
            // They deleted their account: Garmin's credentials are only kept to disconnect them
            $this->update($row['backfill_id'], self::FAILED, 0, intval($row['attempts']), 'account being deleted');
            return self::FAILED;
        }
        $attempts = intval($row['attempts']) + 1;
        $url = sprintf('%s%ssummaryStartTimeInSeconds=%d&summaryEndTimeInSeconds=%d',
                       $this->url_for_kind($row['kind']), strpos($this->url_for_kind($row['kind']), '?') === false ? '?' : '&', intval($row['start_ts']), intval($row['end_ts']));
        $before = $this->process->oauth2->credentials($row['userId']);
        list($http, $body) = $this->process->oauth2->bearer_request('GET', $url, $row['userId']);
        $message = substr(trim((string)$body), 0, 250);
        // Read again: the call can take a minute
        $credentials = $http == 412 ? $this->process->oauth2->credentials($row['userId']) : NULL;

        if ($http == 202 || $http == 200) {
            $status = self::REQUESTED;
        } else if ($http == 409) {
            $status = self::DUPLICATE;
        } else if ($http == 412 && GarminOAuth2::logged_in_between($before, $credentials)) {
            // They may have granted it since, and that login started nothing as these windows
            // were queued: ask again. Each time takes a new login, so this ends.
            $status = self::QUEUED;
        } else if ($http == 412) {
            $status = self::NO_PERMISSION;
        } else if ($http == 0 && !$this->process->oauth2->has_credentials($row['userId'])) {
            // no credentials (any more): nothing to retry with
            $status = self::FAILED;
        } else if (($http == 0 || $http == 429 || $http >= 500) && $attempts < self::MAX_ATTEMPTS) {
            $status = self::QUEUED;
        } else {
            $status = self::FAILED;
        }

        $this->update($row['backfill_id'], $status, $http, $attempts, $message);
        $this->process->log('INFO', 'backfill %d (%s %s to %s): http %d, %s', $row['backfill_id'], $row['kind'],
                            date('Y-m-d', intval($row['start_ts'])), date('Y-m-d', intval($row['end_ts'])), $http, $status);

        if ($status === self::QUEUED) {
            // try again later, waiting longer each time
            $this->queue_task($row['backfill_id'], time() + max(60, $this->pace_seconds()) * (1 << $attempts));
        } else if ($status === self::NO_PERMISSION) {
            // Garmin will refuse the other windows the same way: stop them
            $this->sql->execute_query(sprintf("UPDATE backfills SET status = '%s', message = 'skipped after 412' WHERE cs_user_id = %d AND kind = '%s' AND status = '%s'",
                                              self::NO_PERMISSION, intval($row['cs_user_id']), $this->sql->escape($row['kind']), self::QUEUED));
            // What we stored at login is wrong or unknown (turned off in Garmin Connect since):
            // correct it, so the next try waits for a login that grants it. A health type's 412
            // is usually that type not being shared: only when Garmin names historical data.
            if (!self::is_health_kind($row['kind']) || strpos((string)$body, self::PERMISSION) !== false) {
                $this->process->oauth2->remove_permission($credentials, self::PERMISSION);
            }
        }
        if ($status === self::FAILED || $status === self::NO_PERMISSION) {
            $status_collector = new StatusCollector();
            $status_collector->clear('backfills');
            $status_collector->error(sprintf('backfill %d %s http=%d %s', $row['backfill_id'], $status, $http, $message));
            $status_collector->record($this->sql, ['backfill_id' => intval($row['backfill_id']), 'cs_user_id' => intval($row['cs_user_id'])]);
        }
        return $status;
    }

    private function update($backfill_id, $status, $http, $attempts, $message) {
        $stmt = $this->sql->connection->prepare(
            'UPDATE backfills SET status = ?, http_status = ?, attempts = ?, message = ?, requested_ts = NOW() WHERE backfill_id = ?');
        if ($stmt) {
            $id = intval($backfill_id);
            $stmt->bind_param('siisi', $status, $http, $attempts, $message, $id);
            $stmt->execute();
            $stmt->close();
        }
    }

    // =========================================================================
    // Notifications
    // =========================================================================

    /**
     * For each user, the end of their latest backfill window: activities that started before
     * it may be history coming back through the backfill, and must not push. The initial
     * window ends when the user first used the app, so this only holds back activities done
     * before they started using it (the 48 h age guard covers the older ones).
     *
     * @return array cs_user_id => end_ts
     */
    function backfill_end_for_users(array $cs_user_ids) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cs_user_ids))));
        if (count($ids) == 0) {
            return [];
        }
        // Activity kinds only: a health backfill brings no activity back
        $rows = $this->sql->query_as_array(sprintf("SELECT cs_user_id, MAX(end_ts) AS end_ts FROM backfills WHERE cs_user_id IN (%s) AND kind NOT IN ('%s') GROUP BY cs_user_id",
                                                   implode(',', $ids), implode("','", array_keys(self::HEALTH_KINDS))));
        $rv = [];
        foreach ($rows ?: [] as $row) {
            $rv[intval($row['cs_user_id'])] = intval($row['end_ts']);
        }
        return $rv;
    }
}
