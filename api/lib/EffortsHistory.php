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
 * The best efforts of the last 12 months, for a user who asked for them in the app (designs/best-efforts.md, "For the app").
 *
 * Every new file has its best efforts from the import. The past ones of a user who was there before are calculated here, once
 * they ask. New users have a row that says `ready` from the start. No row: never asked.
 *
 * `efforts_history_allowed_users` says who may ask, and is an off switch: whoever isn't in it (any more) stays in the line, but
 * the job passes over them until they are, or until somebody starts them by hand.
 *
 * Like McpHistory: short tasks (connectstats/efforts_history.php --run), files from the newest to the oldest, and
 * `next_file_id` moves before each one is parsed, so one that kills its task isn't met again. Different from it:
 *
 * - One user at a time over the whole server, in the order they asked. A task isn't for a user: it takes the first in line.
 *   A lock in the database keeps a second task from working at the same time.
 * - It writes activity_efforts and activity_metrics, never fitsession nor activity_tracks.
 * - Nothing here prints but the task: the rest runs inside an app request.
 */
class EffortsHistory {

    // No row is `none`
    const PROCESSING = 'processing';
    const READY = 'ready';
    const FAILED = 'failed';

    const COLUMNS = [
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY',
        'history_state' => "VARCHAR(16) NOT NULL DEFAULT 'processing'",
        // Best efforts are complete from this date (midnight UTC), once ready
        'since_ts' => 'BIGINT(20) UNSIGNED NOT NULL',
        // ActivityEfforts::VERSION they are calculated with
        'efforts_version' => 'SMALLINT UNSIGNED NOT NULL',
        // Files below this one are left. NULL: all of them
        'next_file_id' => 'BIGINT(20) UNSIGNED',
        'files_done' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'files_total' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        // In a row: writes that failed, and files that the storage didn't give
        'attempts' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'unread' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        // After a failed write: not before this time
        'retry_at' => 'BIGINT(20) UNSIGNED',
        // Of this row: part of the app's cursor, as what was read before a cleanup says nothing about now
        'created_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        // The order in the line
        'requested_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'updated_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'finished_at' => 'BIGINT(20) UNSIGNED',
        // When the app last asked for the curves, to the day
        'used_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        // Started on the server (efforts_history.php --start): the job doesn't look at the setting (v22)
        'by_hand' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
    ];
    const KEYS = ['INDEX `state_requested` (`history_state`, `requested_at`)'];

    const MONTHS = 12;
    const DAY = 86400;

    /** Seconds one task works, and at most half of what the queue lets a task run. Short: Garmin's files wait behind it */
    const TASK_SECONDS = 20;
    const MAX_ATTEMPTS = 5;
    /** This many files in a row without content: the storage is down, not the files lost */
    const MAX_UNREAD = 5;
    /** Nobody in the line moved for this long: the task was lost. More than the longest wait for a retry */
    const STALE = 1800;

    /** Not used for this long: only the last 12 months are kept, and the user has to ask again */
    const UNUSED_DAYS = 365;
    /** An AI client disconnected for this long: tracks and older best efforts go */
    const DISCONNECTED_DAYS = 30;

    /** The setting: a list of cs_user_id, or 'all' (GarminProcess::users_in_setting()) */
    const SETTING = 'efforts_history_allowed_users';

    const TASK = 'php ../connectstats/efforts_history.php --run';

    private $process;
    private $sql;
    private $started = 0;

    /** @param GarminProcess $process */
    function __construct($process) {
        $this->process = $process;
        $this->sql = $process->sql;
    }

    /** Midnight UTC, 12 months ago */
    static function months_ago($now = NULL) {
        $now = $now ?? time();
        return gmmktime(0, 0, 0, intval(gmdate('n', $now)) - self::MONTHS, intval(gmdate('j', $now)), intval(gmdate('Y', $now)));
    }

    // =========================================================================
    // Asking
    // =========================================================================

    /** Whether the user may ask for their last 12 months */
    function is_offered($cs_user_id) {
        return $this->process->is_user_in_setting(self::SETTING, $cs_user_id);
    }

    /** SQL condition: whose turn can come. The others are paused */
    private function not_paused() {
        $allowed = $this->process->users_in_setting(self::SETTING);
        if ($allowed === true) {
            return '1';
        }
        return count($allowed) ? sprintf('(by_hand = 1 OR cs_user_id IN (%s))', implode(',', $allowed)) : 'by_hand = 1';
    }

    /**
     * A user who just signed up: all their files are new ones, their first Garmin backfill included.
     * A failure only means that they have to ask. @return bool
     */
    function new_user($cs_user_id) {
        return $this->insert($cs_user_id, self::READY, time() - $this->process->backfill()->initial_days() * self::DAY) !== false;
    }

    /**
     * Put the user in the line, unless they are in it or have everything. A `ready` one is there again when the calculation
     * has a new version. Files that are up to date are skipped.
     *
     * Who may not ask doesn't get in the line, with one exception: a `ready` one with curves of an older version. These aren't
     * sent, so `ready` would be wrong. They wait there, paused.
     * @param bool $by_hand whatever the setting says
     * @return bool false if the database failed. If the queue does, the user is in the line and wake() finds them
     */
    function start($cs_user_id, $by_hand = false) {
        $id = intval($cs_user_id);
        $since = self::months_ago();
        $may = $by_hand || $this->is_offered($id);
        $n = $may ? $this->insert($id, self::PROCESSING, $since) : 0;
        if ($n === 0) {
            // What was complete further back stays so
            $n = $this->change(sprintf("UPDATE efforts_history SET history_state = '%s', since_ts = LEAST(since_ts, %d), efforts_version = %d, next_file_id = NULL, files_done = 0, files_total = 0, "
                                       . "attempts = 0, unread = 0, retry_at = NULL, requested_at = UNIX_TIMESTAMP(), updated_at = UNIX_TIMESTAMP(), finished_at = NULL, by_hand = 0 "
                                       . "WHERE cs_user_id = %d AND ((history_state = '%s' AND %d) OR (history_state = '%s' AND efforts_version < %d))",
                                       self::PROCESSING, $since, ActivityEfforts::VERSION, $id, self::FAILED, $may, self::READY, ActivityEfforts::VERSION));
        }
        if ($n !== false && $by_hand) {
            // Also when in the line already, maybe paused
            $n = $this->change(sprintf("UPDATE efforts_history SET by_hand = 1 WHERE cs_user_id = %d AND history_state = '%s'", $id, self::PROCESSING));
        }
        if ($n === false) {
            return false;
        }
        if ($n > 0) {
            // For the app until their turn comes
            $this->change(sprintf("UPDATE efforts_history SET files_total = (SELECT COUNT(DISTINCT file_id) %s) WHERE cs_user_id = %d AND next_file_id IS NULL",
                                  $this->files_of($id, $since), $id));
            if ($may) {
                $this->queue();
            }
        }
        return true;
    }

    /**
     * The app is asking for a user's curves: note the use, and start what they shouldn't have to ask for.
     * @return bool false if the database failed
     */
    function prepare($cs_user_id) {
        $id = intval($cs_user_id);
        $res = $this->sql->connection->query("SELECT history_state, efforts_version, used_at + " . self::DAY . " <= UNIX_TIMESTAMP() AS old_use FROM efforts_history WHERE cs_user_id = $id");
        $whole = $this->has_whole_history($id);
        if (!$res || $whole === NULL) {
            return false;
        }
        $row = $res->fetch_assoc();
        if (!$row) {
            // Connecting an AI client was asking, for more than this. The setting still counts for the job here
            $client = $whole ? true : $this->process->has_ai_client($id);
            if (!$client) {
                return $client !== NULL;
            }
            return $whole ? $this->insert($id, self::READY, self::months_ago()) !== false : $this->start($id);
        }
        if (intval($row['old_use']) && $this->change("UPDATE efforts_history SET used_at = UNIX_TIMESTAMP() WHERE cs_user_id = $id") === false) {
            return false;
        }
        if ($row['history_state'] == self::READY && intval($row['efforts_version']) < ActivityEfforts::VERSION) {
            return $this->start($id);
        }
        if ($row['history_state'] == self::PROCESSING) {
            $this->wake();
        }
        return true;
    }

    /** Whether McpHistory went through all the user's files with today's calculation. @return bool|null NULL: the database failed */
    function has_whole_history($cs_user_id) {
        $res = $this->sql->connection->query(sprintf("SELECT 1 FROM mcp_history WHERE cs_user_id = %d AND history_state = 'done' AND efforts_version >= %d",
                                                     $cs_user_id, ActivityEfforts::VERSION));
        return $res ? $res->num_rows > 0 : NULL;
    }

    /** Queue a task if the line stands still. At most one per STALE, however many ask. Also what goes on with it when the setting is on again */
    function wake() {
        $line = sprintf("history_state = '%s' AND %s", self::PROCESSING, $this->not_paused());
        $res = $this->sql->connection->query(sprintf("SELECT MAX(updated_at) + %d <= UNIX_TIMESTAMP() AS stale FROM efforts_history WHERE %s", self::STALE, $line));
        if (!$res || !intval($res->fetch_assoc()['stale'] ?? 0)) {
            return false;
        }
        $n = $this->change(sprintf("UPDATE efforts_history SET updated_at = UNIX_TIMESTAMP() WHERE %s AND updated_at + %d <= UNIX_TIMESTAMP() ORDER BY requested_at, cs_user_id LIMIT 1",
                                   $line, self::STALE));
        return $n > 0 && $this->queue();
    }

    // =========================================================================
    // The task
    // =========================================================================

    /**
     * One task's work on the first in line, then the next task is queued while somebody is left.
     * @param int|null $seconds how long to work, for the tests
     * @return bool false if something failed (the task's exit code)
     */
    function run($seconds = NULL) {
        $db = $this->sql->connection;
        $lock = "CONCAT('efforts_history.', DATABASE())";
        $res = $db->query("SELECT GET_LOCK($lock, 0)");
        $locked = $res ? $res->fetch_row()[0] : NULL;
        if ($locked === NULL) {
            return false;
        }
        if (!intval($locked)) {
            // The one at work looks at the line again after it lets go of the lock
            print("Best efforts: another task is at work\n");
            return true;
        }
        $this->started = microtime(true);
        $deadline = $this->started + ($seconds ?? $this->task_seconds());
        $ok = true;
        try {
            while (($user = $this->first()) && !intval($user['waits'])) {
                $ok = $this->work($user, $deadline);
                if (!$ok || microtime(true) >= $deadline) {
                    break;
                }
            }
        } finally {
            $db->query("SELECT RELEASE_LOCK($lock)");
        }
        if ($user === false) {
            return false;
        }
        // Again, without the lock: somebody may have come whose own task found it taken. Who waits for a retry has its task
        $user = $this->first();
        if ($user && !intval($user['waits'])) {
            $ok = $this->queue() && $ok;
        }
        return $ok && $user !== false;
    }

    /** @return array|null|false the first in line who isn't paused, with `waits` when it isn't time for its retry. NULL: nobody. false: the database failed */
    private function first() {
        $res = $this->sql->connection->query(sprintf("SELECT *, COALESCE(retry_at > UNIX_TIMESTAMP(), 0) AS waits FROM efforts_history WHERE history_state = '%s' AND %s ORDER BY requested_at, cs_user_id LIMIT 1",
                                                     self::PROCESSING, $this->not_paused()));
        return $res ? $res->fetch_assoc() : false;
    }

    /** @return bool false if something failed */
    private function work(array $user, $deadline) {
        $id = intval($user['cs_user_id']);
        // Every change is for this request only: the user can be deleted meanwhile, or cleaned up and asking again
        $mine = sprintf("WHERE cs_user_id = %d AND created_at = %d AND requested_at = %d AND history_state = '%s'", $id, $user['created_at'], $user['requested_at'], self::PROCESSING);
        if (intval($user['efforts_version']) != ActivityEfforts::VERSION) {
            // A deploy came in between: from the newest file again
            if ($this->change(sprintf('UPDATE efforts_history SET efforts_version = %d, next_file_id = NULL, files_done = 0 %s', ActivityEfforts::VERSION, $mine)) === false) {
                return false;
            }
            $user['next_file_id'] = NULL;
            $user['files_done'] = 0;
        }
        $res = $this->sql->connection->query('SELECT DISTINCT file_id ' . $this->files_of($id, intval($user['since_ts']))
                                             . ($user['next_file_id'] === NULL ? '' : sprintf(' AND file_id < %d', $user['next_file_id'])) . ' ORDER BY file_id DESC');
        if (!$res) {
            // Never "no file left"
            return false;
        }
        $files = array_map('intval', array_column($res->fetch_all(MYSQLI_NUM), 0));
        $done = intval($user['files_done']);
        $total = $done + count($files);
        $attempts = intval($user['attempts']);
        $unread = intval($user['unread']);
        $counts = [];
        foreach ($files as $file_id) {
            if (microtime(true) >= $deadline) {
                $this->report($id, $counts, sprintf('%d of %d done', $done, $total));
                return true;
            }
            $status = 'current';
            if (!$this->process->fit_file_is_current($file_id, false, ['activity_efforts'])) {
                $n = $this->change(sprintf('UPDATE efforts_history SET next_file_id = %d, files_done = %d, files_total = %d, unread = %d, retry_at = NULL, updated_at = UNIX_TIMESTAMP() %s',
                                           $file_id, $done + 1, $total, $unread, $mine));
                if (!$n) {
                    $this->report($id, $counts, $n === false ? 'the database failed' : 'the request is gone');
                    return $n !== false;
                }
                $result = $this->process->reprocess_fit_file($file_id, false, 0, 'app');
                $status = $result['status'];
                if ($status == 'errors') {
                    $this->report($id, $counts, "file $file_id not written");
                    $this->failed_once($mine, $file_id, $done, $attempts + 1);
                    return false;
                }
                $attempts = 0;
                // 'no FIT file' is a fact about the file, 'no data' can be the storage
                $unread = $status == 'no_data' ? $unread + ($result['message'] == 'no data' ? 1 : 0) : 0;
                if ($unread >= self::MAX_UNREAD) {
                    $this->report($id, $counts, 'the storage gives no files');
                    $this->change(sprintf("UPDATE efforts_history SET history_state = '%s', updated_at = UNIX_TIMESTAMP() %s", self::FAILED, $mine));
                    return false;
                }
            }
            $done += 1;
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        $n = $this->change(sprintf("UPDATE efforts_history SET history_state = '%s', files_done = %d, files_total = %d, attempts = 0, retry_at = NULL, finished_at = UNIX_TIMESTAMP(), updated_at = UNIX_TIMESTAMP() %s",
                                   self::READY, $total, $total, $mine));
        $this->report($id, $counts, sprintf('ready, %d s after it was asked', time() - intval($user['requested_at'])));
        return $n !== false;
    }

    /** Try the file again later. After too many times give up: the user can ask again, and the next one gets their turn */
    private function failed_once($mine, $file_id, $done, $attempts) {
        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->change(sprintf("UPDATE efforts_history SET history_state = '%s', attempts = %d, updated_at = UNIX_TIMESTAMP() %s", self::FAILED, $attempts, $mine));
            return;
        }
        $delay = 60 * (1 << $attempts);
        if ($this->change(sprintf('UPDATE efforts_history SET next_file_id = %d, files_done = %d, attempts = %d, retry_at = UNIX_TIMESTAMP() + %d, updated_at = UNIX_TIMESTAMP() %s',
                                  $file_id + 1, $done, $attempts, $delay, $mine))) {
            // A second later than the wait, for clocks that aren't quite the same
            $this->queue(time() + $delay + 1);
        }
    }

    /** The user's files from a date on, by their activities: fitfiles has no index by user. A day more, for local dates */
    private function files_of($id, $since) {
        return sprintf('FROM activities WHERE cs_user_id = %d AND file_id IS NOT NULL AND startTimeInSeconds >= %d', $id, $since - self::DAY);
    }

    private function task_seconds() {
        try {
            $queue = $this->process->open_queue();
        } catch (RuntimeException $e) {
            $queue = NULL;
        }
        return $queue ? max(1, min(self::TASK_SECONDS, $queue->task_timeout / 2)) : self::TASK_SECONDS;
    }

    private function queue($not_before_ts = NULL) {
        try {
            return $this->process->exec(self::TASK, '/dev/null', $not_before_ts, $this->process->open_queue());
        } catch (RuntimeException $e) {
            error_log('best efforts for the app: task not queued: ' . $e->getMessage());
            return false;
        }
    }

    private function report($id, array $counts, $end) {
        $parts = [];
        foreach ($counts as $status => $n) {
            $parts[] = "$status $n";
        }
        printf("Best efforts of user %d: %d files (%s), %.1f s into the task, %s\n", $id, array_sum($counts), count($parts) ? implode(', ', $parts) : 'none', microtime(true) - $this->started, $end);
    }

    // =========================================================================
    // Cleanup
    // =========================================================================

    /**
     * Daily. What goes can all be calculated again from the files.
     *
     * 1. An AI client disconnected for DISCONNECTED_DAYS: the user no longer counts as having one, and the tracks go.
     * 2. Users who haven't used the app's graph for UNUSED_DAYS go back to `none`.
     * 3. Without an AI client, best efforts older than 12 months go, but not from a date the app was told they are complete from.
     *
     * @param bool $execute false: only count
     * @return array|false what => rows. false: the database failed, what is left is for the next day
     */
    function cleanup($execute) {
        $ended = time() - self::DISCONNECTED_DAYS * self::DAY;
        $gone = "FROM mcp_history WHERE updated_at < $ended AND NOT EXISTS "
              . "(SELECT 1 FROM mcp_connections c WHERE c.cs_user_id = mcp_history.cs_user_id AND LEAST(c.expires_at, COALESCE(c.revoked_at, c.expires_at)) >= $ended)";
        $unused = sprintf('FROM efforts_history WHERE used_at < %d AND NOT EXISTS (SELECT 1 FROM mcp_history h WHERE h.cs_user_id = efforts_history.cs_user_id)', time() - self::UNUSED_DAYS * self::DAY);
        $former = $this->ids("SELECT cs_user_id $gone");
        if ($former === false) {
            return false;
        }
        $counts = ['AI clients disconnected' => count($former)];
        // First, so that somebody who connects again starts from nothing. The tracks of a run that stopped here are found below
        if ($execute && $this->change("DELETE $gone") === false) {
            return false;
        }
        $clients = $this->ids('SELECT cs_user_id FROM mcp_history');
        $tracked = $this->ids('SELECT DISTINCT cs_user_id FROM activity_tracks');
        if ($clients === false || $tracked === false) {
            return false;
        }
        // A dry run hasn't deleted them
        $clients = array_diff($clients, $former);
        $counts['tracks'] = 0;
        foreach (array_diff($tracked, $clients) as $id) {
            $n = $this->remove("FROM activity_tracks WHERE cs_user_id = $id", $execute);
            if ($n === false) {
                return false;
            }
            $counts['tracks'] += $n;
        }

        $counts['back to none'] = $this->remove($unused, $execute);
        if ($counts['back to none'] === false) {
            return false;
        }
        $with_efforts = $this->ids('SELECT DISTINCT cs_user_id FROM activity_efforts');
        $res = $this->sql->connection->query(sprintf('SELECT cs_user_id, since_ts FROM efforts_history WHERE used_at >= %d', time() - self::UNUSED_DAYS * self::DAY));
        if ($with_efforts === false || !$res) {
            return false;
        }
        $since = array_column($res->fetch_all(MYSQLI_ASSOC), 'since_ts', 'cs_user_id');
        $counts['best efforts'] = 0;
        foreach (array_diff($with_efforts, $clients) as $id) {
            $before = min(self::months_ago(), intval($since[$id] ?? PHP_INT_MAX)) - self::DAY;
            $n = $this->remove(sprintf("FROM activity_efforts WHERE cs_user_id = %d AND metric IN ('%s') AND start_time < %d", $id, implode("', '", ActivityEfforts::METRICS), $before), $execute);
            if ($n === false) {
                return false;
            }
            $counts['best efforts'] += $n;
        }
        if ($execute) {
            $this->wake();
        }
        return $counts;
    }

    /** @return int|false rows deleted, or that would be */
    private function remove($from_where, $execute) {
        if ($execute) {
            return $this->change("DELETE $from_where");
        }
        $res = $this->sql->connection->query("SELECT COUNT(*) $from_where");
        return $res ? intval($res->fetch_row()[0]) : false;
    }

    /** @return int[]|false */
    private function ids($query) {
        $res = $this->sql->connection->query($query);
        return $res ? array_map('intval', array_column($res->fetch_all(MYSQLI_NUM), 0)) : false;
    }

    // =========================================================================
    // Database
    // =========================================================================

    /** Names no column newer than v21: a login doesn't upgrade the schema. @return int|false 1, or 0 when the user has a row */
    private function insert($cs_user_id, $state, $since) {
        return $this->change(sprintf("INSERT IGNORE INTO efforts_history (cs_user_id, history_state, since_ts, efforts_version, created_at, requested_at, updated_at, used_at) "
                                     . "VALUES (%d, '%s', %d, %d, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), UNIX_TIMESTAMP())",
                                     $cs_user_id, $state, $since, ActivityEfforts::VERSION));
    }

    /** @return int|false affected rows */
    private function change($query) {
        if ($this->sql->connection->query($query)) {
            return $this->sql->connection->affected_rows;
        }
        error_log(sprintf('best efforts for the app: database error %d', $this->sql->connection->errno));
        return false;
    }
}
