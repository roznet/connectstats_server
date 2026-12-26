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
 * Garmin health data: the per-user flag, storing pushes, deleting (designs/health-mcp.md,
 * "Health ingestion"). What a record means is in lib/HealthSummary.php.
 *
 * - Garmin pushes to api/garmin/health. Records of users without the flag (`health_settings`)
 *   are dropped before anything is stored. The others go to `health_summaries` (Garmin's
 *   record, latest version only) and `health_daily` (the day's numbers), in one transaction.
 * - 200 once stored, 503 when the database failed (Garmin retries hourly for 7 days; storing
 *   is idempotent), 400 for a body that isn't a JSON object.
 * - Turning the flag off keeps the user's health rows, out of everybody's reach: Garmin wouldn't send
 *   them again. Deleting them is a choice of its own (delete_users). Storing, turning off and deleting
 *   all take the settings row's lock, so a push in flight can't store after either.
 * - That lock also makes the pushes of one user wait for each other: a day's row can depend on
 *   records of two types (HealthSummary::derived()), which a watch sync sends at the same moment.
 *   Side by side, each push would miss the other's record.
 * - Never copy health values into error_* tables or logs: type, date and message only.
 */
class Health {

    const SETTINGS_COLUMNS = [
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY',
        // Garmin userId: pushes find the user by it
        'userId' => 'VARCHAR(128) NOT NULL',
        'enabled' => 'TINYINT NOT NULL DEFAULT 0',
        // who turned it on: 'admin' (health.php) or 'app'; with enabled_ts, the record of consent
        'source' => 'VARCHAR(16)',
        'enabled_ts' => 'DATETIME',
        'disabled_ts' => 'DATETIME',
        // first seen without Garmin credentials by the daily cleanup, NULL while connected
        'disconnected_ts' => 'DATETIME',
        'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ];

    const SETTINGS_KEYS = [
        'UNIQUE KEY `userId` (`userId`)',
    ];

    /** Days without Garmin credentials before the daily cleanup deletes the data */
    const DISCONNECTED_DAYS = 30;

    /** Default of the config key `health_permission`: our mock's name, unconfirmed with Garmin */
    const DEFAULT_PERMISSION = 'HEALTH_EXPORT';

    private $process;
    private $sql;

    /** @param GarminProcess $process */
    function __construct($process) {
        $this->process = $process;
        $this->sql = $process->sql;
    }

    function permission_name() {
        return $this->process->api_config['health_permission'] ?? self::DEFAULT_PERMISSION;
    }

    // =========================================================================
    // Flag
    // =========================================================================

    function settings($cs_user_id) {
        return $this->sql->query_first_row(sprintf('SELECT * FROM health_settings WHERE cs_user_id = %d', intval($cs_user_id)));
    }

    /**
     * Turn the flag on. Data that Garmin sends from then on is stored. When it was off, Claude's
     * connections lose the health they were allowed before: the user has to allow it again.
     * @return bool false if the user has no Garmin userId or the write failed
     */
    function enable($cs_user_id, $source = 'admin') {
        $user = $this->sql->query_first_row(sprintf('SELECT cs_user_id, userId FROM users WHERE cs_user_id = %d', intval($cs_user_id)));
        if (!$user || empty($user['userId'])) {
            return false;
        }
        $settings = $this->settings($cs_user_id);
        $conn = $this->sql->connection;
        if (!$conn->begin_transaction()) {
            return false;
        }
        $ok = ($settings && intval($settings['enabled'])) || $this->process->mcp()->forget_health(intval($user['cs_user_id']));
        $stmt = $ok ? $conn->prepare(
            'INSERT INTO health_settings (cs_user_id, userId, enabled, source, enabled_ts, disabled_ts, disconnected_ts) VALUES (?, ?, 1, ?, NOW(), NULL, NULL) '
            . 'ON DUPLICATE KEY UPDATE userId = VALUES(userId), enabled = 1, source = VALUES(source), enabled_ts = NOW(), disabled_ts = NULL, disconnected_ts = NULL') : false;
        if ($stmt) {
            $id = intval($user['cs_user_id']);
            $stmt->bind_param('iss', $id, $user['userId'], $source);
            $ok = $stmt->execute();
            $stmt->close();
        }
        if (!$stmt || !$ok || !$conn->commit()) {
            $conn->rollback();
            return false;
        }
        return true;
    }

    /**
     * Turn the flag off and keep what is stored. Nothing reads it while the flag is off.
     * @return bool false if the database failed
     */
    function disable($cs_user_id) {
        return $this->turn_off_users([$cs_user_id], false) !== false;
    }

    /**
     * Turn the flag off and delete the users' health rows and health backfills, and nobody else's.
     * @return array|false ['summaries' => n, 'daily' => n] deleted, false if the database failed
     */
    function delete_users(array $cs_user_ids) {
        return $this->turn_off_users($cs_user_ids, true);
    }

    private function turn_off_users(array $cs_user_ids, $delete) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cs_user_ids))));
        $deleted = ['summaries' => 0, 'daily' => 0];
        if (count($ids) == 0) {
            return $deleted;
        }
        $in = implode(',', $ids);
        $conn = $this->sql->connection;
        if (!$conn->begin_transaction()) {
            return false;
        }
        // The settings rows' lock: a push in flight holds it until it commits
        $ok = $this->sql->execute_query("SELECT cs_user_id FROM health_settings WHERE cs_user_id IN ($in) FOR UPDATE") !== false;
        if ($ok && $delete) {
            $ok = $this->sql->execute_query("DELETE FROM health_summaries WHERE cs_user_id IN ($in)");
            $deleted['summaries'] = $ok ? $conn->affected_rows : 0;
        }
        if ($ok && $delete) {
            $ok = $this->sql->execute_query("DELETE FROM health_daily WHERE cs_user_id IN ($in)");
            $deleted['daily'] = $ok ? $conn->affected_rows : 0;
        }
        if ($ok) {
            // Windows not sent yet stop (their task finds no row), and a backfill after the
            // flag is turned on again starts from that day: it covers the days it was off
            $ok = $this->sql->execute_query(sprintf("DELETE FROM backfills WHERE cs_user_id IN (%s) AND kind IN ('%s')",
                                                    $in, implode("','", array_keys(Backfill::HEALTH_KINDS))));
        }
        if ($ok) {
            $ok = $this->sql->execute_query("UPDATE health_settings SET enabled = 0, disabled_ts = NOW() WHERE cs_user_id IN ($in) AND enabled = 1");
        }
        if (!$ok || !$conn->commit()) {
            $conn->rollback();
            return false;
        }
        return $deleted;
    }

    // =========================================================================
    // Push
    // =========================================================================

    /** Tries of one push when it collides with another one (store_push) */
    const MAX_TRIES = 5;

    /** MySQL's deadlock error. Not 1205 (lock wait timeout): each wait can take 50 s, Garmin waits 30 */
    const DEADLOCK = 1213;

    /** Error number of the statement that made a push fail, see failed() */
    private $errno = 0;

    /** Keep the error of a failed statement: rollback() and close() reset the connection's */
    private function failed() {
        $this->errno = $this->sql->connection->errno;
        return false;
    }

    /**
     * Store one Garmin push. A watch sync sends several types at the same moment, and two
     * pushes of a user can deadlock: tried again at once, as Garmin's own retry comes an hour
     * later, when an old sleep could replace a newer one.
     *
     * @return int the HTTP status to answer, see store_push_once
     */
    function store_push($raw) {
        for ($try = 1; ; $try++) {
            $this->errno = 0;
            $code = $this->store_push_once($raw);
            if ($code != 503) {
                return $code;
            }
            if ($this->errno != self::DEADLOCK || $try >= self::MAX_TRIES) {
                // The error number only: a MySQL message can quote a value
                error_log(sprintf('health: push not stored, database error %d, %d tries', $this->errno, $try));
                return $code;
            }
            usleep(random_int(5000, 20000) * $try);
        }
    }

    /**
     * Store one Garmin push: {"<type>": [{userId, ...}, ...], ...}, several types and users.
     *
     * @return int the HTTP status to answer: 200 stored (or nothing to store), 400 not a JSON
     *             object, 503 the database failed (nothing of the push is stored then)
     */
    private function store_push_once($raw) {
        // Objects, not arrays: {} and {"0": 55} must stay objects in the stored record
        $payload = is_string($raw) ? json_decode($raw) : NULL;
        if (!is_object($payload)) {
            return 400;
        }
        $conn = $this->sql->connection;
        $skipped = [];
        $users = [];      // userId => cs_user_id, or 0 when the flag is off
        $touched = [];    // "cs_user_id|date" => [cs_user_id, date, [type => true]]
        $stored = 0;
        $received = intval(round(microtime(true) * 1000));

        if (!$conn->begin_transaction()) {
            $this->failed();
            return 503;
        }
        $ok = true;
        foreach ($payload as $type => $records) {
            if (!HealthSummary::is_stored_type($type) || !is_array($records)) {
                continue;
            }
            foreach ($records as $record) {
                if (!is_object($record)) {
                    $skipped[] = [$type, NULL, 'record is not an object'];
                    continue;
                }
                $userId = isset($record->userId) && is_string($record->userId) ? $record->userId : '';
                if (!array_key_exists($userId, $users)) {
                    $users[$userId] = $this->enabled_user($userId);
                }
                if ($users[$userId] === false) {
                    $ok = false;
                    break 2;
                }
                $cs_user_id = $users[$userId];
                if (!$cs_user_id) {
                    continue;
                }
                unset($record->userId, $record->userAccessToken);
                $json = json_encode($record, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $values = $json === false ? NULL : json_decode($json, true);
                $key = is_array($values) ? HealthSummary::key($type, $values) : NULL;
                if ($key === NULL) {
                    $date = is_array($values) ? HealthSummary::date($values['calendarDate'] ?? NULL) : NULL;
                    $skipped[] = [$type, $date, 'no date or time to key the record'];
                    continue;
                }
                $result = $this->store_record($cs_user_id, $type, $key, $values['summaryId'] ?? NULL, $json, $received);
                if ($result === false) {
                    $ok = false;
                    break 2;
                }
                foreach ($result as $date) {
                    $k = $cs_user_id . '|' . $date;
                    $touched[$k] = $touched[$k] ?? [$cs_user_id, $date, []];
                    $touched[$k][2][$type] = true;
                }
                $stored += count($result) ? 1 : 0;
            }
        }
        if ($ok) {
            foreach ($touched as list($cs_user_id, $date, $types)) {
                if (!$this->recompute($cs_user_id, $date, array_keys($types))) {
                    $ok = false;
                    break;
                }
            }
        }
        if ($ok && !$conn->commit()) {
            $ok = $this->failed();
        }
        if (!$ok) {
            $conn->rollback();
            return 503;
        }
        if (count($skipped)) {
            $this->record_skipped($skipped);
        }
        return 200;
    }

    /**
     * cs_user_id of the user if their flag is on, 0 if not (or unknown user), false if the
     * database failed. Takes the settings row's lock, held until the push commits.
     * Pushes of one user queue behind it: one that waits past innodb_lock_wait_timeout gets a 503,
     * and Garmin sends it again.
     */
    private function enabled_user($userId) {
        if (!is_string($userId) || $userId === '' || strlen($userId) > 128) {
            return 0;
        }
        $stmt = $this->sql->connection->prepare('SELECT cs_user_id FROM health_settings WHERE userId = ? AND enabled = 1 FOR UPDATE');
        if (!$stmt) {
            return $this->failed();
        }
        $stmt->bind_param('s', $userId);
        if (!$stmt->execute()) {
            $this->failed();
            $stmt->close();
            return false;
        }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? intval($row['cs_user_id']) : 0;
    }

    /**
     * Store a record over the one with the same key, unless it's an older shorter version of
     * a growing type.
     * @return array|false the calendar dates to recompute (none when ignored), false on failure
     */
    private function store_record($cs_user_id, $type, array $key, $summary_id, $json, $received) {
        list($start_ts, $date, $duration) = $key;
        $stmt = $this->sql->connection->prepare('SELECT duration_s, calendar_date FROM health_summaries WHERE cs_user_id = ? AND type = ? AND start_ts = ? FOR UPDATE');
        if (!$stmt) {
            return $this->failed();
        }
        $stmt->bind_param('isi', $cs_user_id, $type, $start_ts);
        if (!$stmt->execute()) {
            $this->failed();
            $stmt->close();
            return false;
        }
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($existing && !HealthSummary::replaces($type, $duration, isset($existing['duration_s']) ? intval($existing['duration_s']) : NULL)) {
            return [];
        }
        $data = gzencode($json);
        $summary_id = is_scalar($summary_id) ? substr((string)$summary_id, 0, 128) : NULL;
        $stmt = $this->sql->connection->prepare(
            'INSERT INTO health_summaries (cs_user_id, type, start_ts, calendar_date, duration_s, summary_id, data, received_ts) VALUES (?, ?, ?, ?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE calendar_date = VALUES(calendar_date), duration_s = VALUES(duration_s), summary_id = VALUES(summary_id), '
            . 'data = VALUES(data), received_ts = VALUES(received_ts)');
        if (!$stmt) {
            return $this->failed();
        }
        $stmt->bind_param('isisissi', $cs_user_id, $type, $start_ts, $date, $duration, $summary_id, $data, $received);
        $ok = $stmt->execute() || $this->failed();
        $stmt->close();
        if (!$ok) {
            return false;
        }
        // A new version can carry another date: the old one's day loses the record
        return $existing && $existing['calendar_date'] !== $date ? [$date, $existing['calendar_date']] : [$date];
    }

    /**
     * Recompute the `health_daily` columns of these types for one user and day, from the
     * stored records only, so a rebuild gives the same row. `ts` changes only when a value does.
     * A day left without any record loses its row.
     */
    function recompute($cs_user_id, $date, array $types) {
        $cs_user_id = intval($cs_user_id);
        $stmt = $this->sql->connection->prepare('SELECT type, start_ts, received_ts, data FROM health_summaries WHERE cs_user_id = ? AND calendar_date = ?');
        if (!$stmt) {
            return $this->failed();
        }
        $stmt->bind_param('is', $cs_user_id, $date);
        if (!$stmt->execute()) {
            $this->failed();
            $stmt->close();
            return false;
        }
        $res = $stmt->get_result();
        $by_type = [];
        while ($row = $res->fetch_assoc()) {
            $by_type[$row['type']][] = $row;
        }
        $stmt->close();
        if (count($by_type) == 0) {
            return $this->sql->execute_query(sprintf("DELETE FROM health_daily WHERE cs_user_id = %d AND calendar_date = '%s'", $cs_user_id, $this->sql->escape($date))) ? true : $this->failed();
        }

        // The record the day shows, of one type
        $shown = function ($type) use ($by_type) {
            $rows = $by_type[$type] ?? [];
            $i = HealthSummary::pick($type, $rows);
            return $i === NULL ? NULL : self::decode($rows[$i]['data']);
        };
        $columns = [];
        foreach ($types as $type) {
            if (HealthSummary::is_stored_type($type)) {
                $columns = array_merge($columns, HealthSummary::daily($type, $shown($type)));
            }
        }
        if (array_intersect(HealthSummary::DERIVED_FROM, $types)) {
            $columns = array_merge($columns, HealthSummary::derived($shown('sleeps'), $shown('stressDetails')));
        }
        if (count($columns) == 0) {
            return true;
        }
        $names = array_keys($columns);
        $query = sprintf('INSERT INTO health_daily (cs_user_id, calendar_date, %s) VALUES (?, ?, %s) ON DUPLICATE KEY UPDATE %s',
                         implode(', ', $names), implode(', ', array_fill(0, count($names), '?')),
                         implode(', ', array_map(function ($c) { return "$c = VALUES($c)"; }, $names)));
        $stmt = $this->sql->connection->prepare($query);
        if (!$stmt) {
            return $this->failed();
        }
        $params = array_merge([$cs_user_id, $date], array_map(function ($v) { return $v === NULL ? NULL : (string)$v; }, array_values($columns)));
        $stmt->bind_param('is' . str_repeat('s', count($names)), ...$params);
        $ok = $stmt->execute() || $this->failed();
        $stmt->close();
        return $ok;
    }

    /** Garmin's record as stored, decoded to arrays (for the daily columns) */
    static function decode($data) {
        $json = is_string($data) ? @gzdecode($data) : false;
        $rv = $json === false ? NULL : json_decode($json, true);
        return is_array($rv) ? $rv : NULL;
    }

    /** Garmin's record as stored, the JSON text, objects kept as objects */
    function summary_json($cs_user_id, $type, $start_ts) {
        $stmt = $this->sql->connection->prepare('SELECT data FROM health_summaries WHERE cs_user_id = ? AND type = ? AND start_ts = ?');
        if (!$stmt) {
            return NULL;
        }
        $cs_user_id = intval($cs_user_id);
        $start_ts = intval($start_ts);
        $stmt->bind_param('isi', $cs_user_id, $type, $start_ts);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $json = $row ? @gzdecode($row['data']) : false;
        return $json === false ? NULL : $json;
    }

    /** Records we couldn't key, in error_health: type, date and why, never a value */
    private function record_skipped(array $skipped) {
        $status = new StatusCollector();
        $status->clear('health');
        $what = [];
        foreach ($skipped as list($type, $date, $message)) {
            $status->error(sprintf('%s %s: %s', $type, $date ?? '-', $message));
            $what[] = ['type' => $type, 'calendarDate' => $date];
        }
        $status->record($this->sql, ['skipped' => $what]);
    }

    // =========================================================================
    // Rebuild
    // =========================================================================

    /**
     * Recompute every `health_daily` row of a user from `health_summaries`, after a column
     * was added or a definition changed. Rows of days without a record are deleted.
     * @return int|false days recomputed
     */
    function rebuild($cs_user_id) {
        $cs_user_id = intval($cs_user_id);
        $dates = $this->sql->query_as_array(sprintf(
            'SELECT DISTINCT calendar_date AS d FROM health_summaries WHERE cs_user_id = %d UNION SELECT calendar_date AS d FROM health_daily WHERE cs_user_id = %d',
            $cs_user_id, $cs_user_id));
        if (!is_array($dates)) {
            return false;
        }
        $types = array_keys(HealthSummary::TYPES);
        $n = 0;
        foreach ($dates as $row) {
            if (!$this->recompute($cs_user_id, $row['d'], $types)) {
                return false;
            }
            $n++;
        }
        return $n;
    }

    // =========================================================================
    // Cleanup
    // =========================================================================

    /**
     * Daily cleanup (designs/health-mcp.md, "Logout and deregistration don't delete at once"):
     * - users with the flag on, or off with data kept, and no Garmin OAuth 2.0 credentials are
     *   marked disconnected, and unmarked once they're back;
     * - after DISCONNECTED_DAYS disconnected their data is deleted and the flag turned off;
     * - health rows of users without settings (none should exist) are deleted. Not those of users
     *   whose flag is off: they kept them.
     *
     * @return array what was (or, without $execute, would be) done: lists of cs_user_id
     */
    function cleanup($execute, $days = self::DISCONNECTED_DAYS) {
        $days = max(1, intval($days));
        $ids = function ($query) {
            return array_map('intval', $this->sql->query_field_as_array($query, 'cs_user_id') ?: []);
        };
        $has_data = '(h.enabled = 1 OR EXISTS (SELECT 1 FROM health_summaries s WHERE s.cs_user_id = h.cs_user_id) '
                  . 'OR EXISTS (SELECT 1 FROM health_daily d WHERE d.cs_user_id = h.cs_user_id))';
        $report = [
            'disconnected' => $ids('SELECT h.cs_user_id FROM health_settings h LEFT JOIN garmin_oauth2 g ON g.userId = h.userId '
                                   . "WHERE $has_data AND h.disconnected_ts IS NULL AND g.userId IS NULL"),
            'reconnected' => $ids('SELECT h.cs_user_id FROM health_settings h JOIN garmin_oauth2 g ON g.userId = h.userId '
                                  . 'WHERE h.disconnected_ts IS NOT NULL'),
            'expired' => $ids(sprintf('SELECT h.cs_user_id FROM health_settings h LEFT JOIN garmin_oauth2 g ON g.userId = h.userId '
                                      . 'WHERE ' . $has_data . ' AND g.userId IS NULL AND h.disconnected_ts < DATE_SUB(NOW(), INTERVAL %d DAY)', $days)),
            'orphans' => $ids('SELECT DISTINCT d.cs_user_id FROM (SELECT DISTINCT cs_user_id FROM health_summaries UNION SELECT DISTINCT cs_user_id FROM health_daily) d '
                              . 'LEFT JOIN health_settings h ON h.cs_user_id = d.cs_user_id WHERE h.cs_user_id IS NULL'),
            'deleted' => ['summaries' => 0, 'daily' => 0],
            'ok' => true,
        ];
        if (!$execute) {
            return $report;
        }
        if (count($report['disconnected'])) {
            $report['ok'] = $this->sql->execute_query(sprintf('UPDATE health_settings SET disconnected_ts = NOW() WHERE cs_user_id IN (%s) AND disconnected_ts IS NULL',
                                                              implode(',', $report['disconnected']))) && $report['ok'];
        }
        if (count($report['reconnected'])) {
            $report['ok'] = $this->sql->execute_query(sprintf('UPDATE health_settings SET disconnected_ts = NULL WHERE cs_user_id IN (%s)',
                                                              implode(',', $report['reconnected']))) && $report['ok'];
        }
        $delete = array_merge($report['expired'], $report['orphans']);
        if (count($delete)) {
            $deleted = $this->delete_users($delete);
            if ($deleted === false) {
                $report['ok'] = false;
            } else {
                $report['deleted'] = $deleted;
            }
        }
        return $report;
    }

    // =========================================================================
    // State
    // =========================================================================

    /** Rows, bytes and dates per type, for health.php */
    function stored_by_type($cs_user_id) {
        return $this->sql->query_as_array(sprintf(
            'SELECT type, COUNT(*) AS n, SUM(LENGTH(data)) AS bytes, MIN(calendar_date) AS first, MAX(calendar_date) AS last '
            . 'FROM health_summaries WHERE cs_user_id = %d GROUP BY type ORDER BY type', intval($cs_user_id))) ?: [];
    }

    function daily_range($cs_user_id) {
        return $this->sql->query_first_row(sprintf(
            'SELECT COUNT(*) AS n, MIN(calendar_date) AS first, MAX(calendar_date) AS last, MAX(ts) AS changed FROM health_daily WHERE cs_user_id = %d',
            intval($cs_user_id)));
    }
}
