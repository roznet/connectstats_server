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
 * The FIT history of a user who connected Claude (designs/health-mcp.md, "Stats over time").
 *
 * The MCP tools read `fitsession` in fitjson's format, `activity_metrics`, `activity_efforts` and `activity_tracks`. New files
 * are written so at import; the user's past ones are converted once, after their first connection. Until it's
 * done the tools say that the history is being prepared (`history_state`, read by the MCP service),
 * so partial data isn't taken for everything there is.
 *
 * Runs in the queue (connectstats/mcp_history.php), in short tasks that queue the next one: years
 * of files take longer than a task may run, and one long task would hold up Garmin's files.
 * Files go from the newest to the oldest, and `next_file_id` moves before each one is parsed: every
 * file is tried once, and one that kills its task isn't met again.
 */
class McpHistory {

    const COLUMNS = [
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY',
        // running, done or failed. No row: never started
        'history_state' => "VARCHAR(16) NOT NULL DEFAULT 'running'",
        // Files below this one are left. NULL: all of them
        'next_file_id' => 'BIGINT(20) UNSIGNED',
        'attempts' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'started_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'updated_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'finished_at' => 'BIGINT(20) UNSIGNED',
        // ActivityEfforts::VERSION that all of it was calculated with (v21), once done. NULL: not known, as before v21
        'efforts_version' => 'SMALLINT UNSIGNED',
    ];

    /** Seconds one task works, and at most half of what the queue lets a task run */
    const TASK_SECONDS = 60;
    /** Tasks in a row that may fail to write before giving up */
    const MAX_ATTEMPTS = 5;
    /** A running history that hasn't moved for this long has lost its task */
    const STALE = 86400;

    private $process;
    private $sql;
    private $started = 0;

    /** @param GarminProcess $process */
    function __construct($process) {
        $this->process = $process;
        $this->sql = $process->sql;
    }

    /**
     * Start it unless it's done or on its way. A failed or stale one goes on where it stopped.
     * @return bool false if the database or the queue failed: the daily cleanup tries again
     */
    function start($cs_user_id) {
        $id = intval($cs_user_id);
        $n = $this->change("INSERT IGNORE INTO mcp_history (cs_user_id, started_at, updated_at, efforts_version) VALUES ($id, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), " . ActivityEfforts::VERSION . ')');
        if ($n === 0) {
            $n = $this->change("UPDATE mcp_history SET history_state = 'running', attempts = 0, updated_at = UNIX_TIMESTAMP() WHERE cs_user_id = $id AND " . self::STUCK);
        }
        if ($n === false) {
            return false;
        }
        return $n === 0 || $this->queue($id);
    }

    /**
     * All of it again, for a user whose history has ended: files that are up to date are skipped. After a new
     * version of what is calculated (ActivityMetrics, ActivityEfforts, ActivityTracks), by mcp_history_again.php.
     * @return bool|null NULL if there is nothing to start: no history, or it's still running
     */
    function again($cs_user_id) {
        $id = intval($cs_user_id);
        $n = $this->change("UPDATE mcp_history SET history_state = 'running', next_file_id = NULL, attempts = 0, started_at = UNIX_TIMESTAMP(), updated_at = UNIX_TIMESTAMP(), finished_at = NULL, efforts_version = " . ActivityEfforts::VERSION . ' '
                           . "WHERE cs_user_id = $id AND history_state IN ('done', 'failed')");
        if ($n === 0) {
            return NULL;
        }
        // If the queue fails, the daily cleanup finds it without progress and starts it
        return $n !== false && $this->queue($id);
    }

    const STUCK = "(history_state = 'failed' OR (history_state = 'running' AND updated_at + " . self::STALE . ' <= UNIX_TIMESTAMP()))';

    /**
     * Users with a live connection whose history needs start() again.
     * @return int[]|false
     */
    function unfinished() {
        $res = $this->sql->connection->query(
            'SELECT DISTINCT c.cs_user_id FROM mcp_connections c LEFT JOIN mcp_history h ON h.cs_user_id = c.cs_user_id '
            . 'WHERE c.revoked_at IS NULL AND c.expires_at > UNIX_TIMESTAMP() AND (h.cs_user_id IS NULL OR ' . self::STUCK . ')');
        return $res ? array_map('intval', array_column($res->fetch_all(MYSQLI_ASSOC), 'cs_user_id')) : false;
    }

    /**
     * One task's work, then the next task is queued.
     * @param int|null $seconds how long to work, for the tests
     * @return bool false if something failed (the task's exit code)
     */
    function run($cs_user_id, $seconds = NULL) {
        $id = intval($cs_user_id);
        $res = $this->sql->connection->query("SELECT next_file_id, attempts FROM mcp_history WHERE cs_user_id = $id AND history_state = 'running'");
        if (!$res) {
            return false;
        }
        $history = $res->fetch_assoc();
        if (!$history) {
            return true;
        }
        $this->started = microtime(true);
        $deadline = $this->started + ($seconds ?? $this->task_seconds());
        // By cs_user_id, never fitfiles or fitsession by user: they have no such index
        $res = $this->sql->connection->query(sprintf('SELECT DISTINCT file_id FROM activities WHERE cs_user_id = %d AND file_id IS NOT NULL%s ORDER BY file_id DESC',
            $id, $history['next_file_id'] === NULL ? '' : sprintf(' AND file_id < %d', $history['next_file_id'])));
        if (!$res) {
            // Never "no file left"
            return false;
        }
        $counts = [];
        $last = NULL;
        foreach ($res->fetch_all(MYSQLI_NUM) as list($file_id)) {
            if (microtime(true) >= $deadline) {
                $this->report($id, $counts, 'more to do');
                return $this->move($id, $last) && $this->queue($id);
            }
            $last = intval($file_id);
            $status = 'current';
            if (!$this->process->fit_file_is_current($last, true, true)) {
                if (!$this->move($id, $last)) {
                    return false;
                }
                $status = $this->process->reprocess_fit_file($last, true)['status'];
            }
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if ($status != 'errors') {
                $history['attempts'] = 0;
            } else {
                $this->report($id, $counts, "file $last not written");
                return $this->failed_once($id, $last, intval($history['attempts']) + 1);
            }
        }
        $res = $this->sql->connection->query("SELECT UNIX_TIMESTAMP() - started_at FROM mcp_history WHERE cs_user_id = $id");
        $this->report($id, $counts, sprintf('done, %d s after its start', $res ? $res->fetch_row()[0] ?? 0 : 0));
        return $this->change("UPDATE mcp_history SET history_state = 'done', finished_at = UNIX_TIMESTAMP(), updated_at = UNIX_TIMESTAMP(), "
                             // A deploy in between: the first files may have the version before
                             . 'efforts_version = IF(efforts_version = ' . ActivityEfforts::VERSION . ", efforts_version, NULL) WHERE cs_user_id = $id") !== false;
    }

    /** Try the file again later, or give up on it: the daily cleanup then starts again with the next one */
    private function failed_once($id, $file_id, $attempts) {
        $give_up = $attempts >= self::MAX_ATTEMPTS;
        $state = $give_up ? 'failed' : 'running';
        $saved = $this->change(sprintf("UPDATE mcp_history SET history_state = '%s', attempts = %d, next_file_id = %d, updated_at = UNIX_TIMESTAMP() WHERE cs_user_id = %d",
                                       $state, $attempts, $give_up ? $file_id : $file_id + 1, $id)) !== false;
        if ($saved && $state == 'running') {
            $this->queue($id, time() + 60 * (1 << $attempts));
        }
        return false;
    }

    /** Everything from this file up has been tried */
    private function move($id, $file_id) {
        return $this->change(sprintf('UPDATE mcp_history SET attempts = 0, updated_at = UNIX_TIMESTAMP()%s WHERE cs_user_id = %d',
                                     $file_id === NULL ? '' : sprintf(', next_file_id = %d', $file_id), $id)) !== false;
    }

    private function task_seconds() {
        try {
            $queue = $this->process->open_queue();
        } catch (RuntimeException $e) {
            $queue = NULL;
        }
        return $queue ? max(1, min(self::TASK_SECONDS, $queue->task_timeout / 2)) : self::TASK_SECONDS;
    }

    private function queue($id, $not_before_ts = NULL) {
        try {
            return $this->process->exec(sprintf('php ../connectstats/mcp_history.php %d', $id), '/dev/null', $not_before_ts, $this->process->open_queue());
        } catch (RuntimeException $e) {
            error_log(sprintf('mcp: history of user %d not queued: %s', $id, $e->getMessage()));
            return false;
        }
    }

    private function report($id, array $counts, $end) {
        $parts = [];
        foreach ($counts as $status => $n) {
            $parts[] = "$status $n";
        }
        printf("FIT history of user %d: %d files (%s) in %.1f s, %s\n", $id, array_sum($counts), count($parts) ? implode(', ', $parts) : 'none', microtime(true) - $this->started, $end);
    }

    /** @return int|false affected rows */
    private function change($query) {
        if ($this->sql->connection->query($query)) {
            return $this->sql->connection->affected_rows;
        }
        error_log(sprintf('mcp: history, database error %d', $this->sql->connection->errno));
        return false;
    }
}
