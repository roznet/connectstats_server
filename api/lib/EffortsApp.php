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
 * Best efforts as the app gets them (connectstats/efforts, efforts_start; designs/api-endpoints.md, "Best efforts").
 * Calculating them is in ActivityEfforts, the job for the past ones in EffortsHistory.
 *
 * - The state and the curves of an answer come from one snapshot: `ready` is never said over curves that aren't all there.
 * - One version of the calculation per answer and per cursor: today's. Rows of an older one aren't sent, and the cursor
 *   starts again when the version changes. So the app can't mix two without noticing.
 */
class EffortsApp {

    use SnapshotReader;

    const LOG = 'best efforts for the app';

    /** Never asked */
    const NONE = 'none';
    /** Never asked, and may not (EffortsHistory::SETTING) */
    const NOT_OFFERED = 'not_offered';

    /** Files per page, default and maximum */
    const MAX_LIMIT = 200;

    /** As HealthApp::OVERLAP_S: a row is seen only once its write commits, after its `ts` */
    const OVERLAP_S = 600;

    /** First part of the cursor. Change it when the shape of a curve changes: the apps then read everything again */
    const CURSOR_VERSION = 1;

    /** Not climb_rate: the app doesn't show it */
    const METRICS = ['power', 'developer_power', 'hr', 'pace'];

    private $process;
    private $sql;
    private $history;

    /** @param GarminProcess $process */
    function __construct($process) {
        $this->process = $process;
        $this->sql = $process->sql;
        $this->history = $process->efforts_history();
    }

    /**
     * The user asked for the last 12 months. Nothing changes when they are on their way, or there, or aren't offered.
     * @param bool $by_hand started on the server, whatever the setting says
     * @return array|false status(). false: the database failed
     */
    function start($cs_user_id, $by_hand = false) {
        if (!$this->history->prepare($cs_user_id) || !$this->history->start($cs_user_id, $by_hand)) {
            return false;
        }
        return $this->snapshot(function () use ($cs_user_id) {
            return $this->status(intval($cs_user_id))[0];
        });
    }

    /**
     * One page of the user's curves, in the order they changed, with the state.
     *
     * The cursor is <cursor version>.<efforts version>.<request>.<ts>.<file_id>.<start>: the position in (ts, file_id), for which
     * calculation and since which request (EffortsHistory's created_at) it was given, and while paging the time to start the
     * next sync from. Any other one starts again from the first row, with `reset`.
     *
     * @return array|false false: the database failed
     */
    function curves($cs_user_id, $cursor, $limit = self::MAX_LIMIT, $now = NULL) {
        $id = intval($cs_user_id);
        $limit = $limit >= 1 && $limit <= self::MAX_LIMIT ? intval($limit) : self::MAX_LIMIT;
        if (!$this->history->prepare($id)) {
            return false;
        }
        return $this->snapshot(function () use ($id, $cursor, $limit, $now) {
            $now = $now ?? intval($this->rows('SELECT UNIX_TIMESTAMP() AS now')[0]['now']);
            list($status, $request) = $this->status($id);
            $prefix = sprintf('%d.%d.%d.', self::CURSOR_VERSION, ActivityEfforts::VERSION, $request);
            $reset = !preg_match('/^' . preg_quote($prefix) . '(\d{1,10})\.(\d{1,18})\.(\d{1,10})$/D', (string)$cursor, $m);
            // [ts, file_id]: read after it
            $position = $reset ? [0, 0] : [intval($m[1]), intval($m[2])];
            $start = !$reset && intval($m[3]) ? intval($m[3]) : $now - self::OVERLAP_S;

            // All the rows of a file are written at once, but a row that stays the same keeps its `ts`
            $files = $this->rows('SELECT file_id, UNIX_TIMESTAMP(MAX(ts)) AS changed FROM activity_efforts WHERE cs_user_id = ? AND ts >= FROM_UNIXTIME(?) '
                                 . 'GROUP BY file_id HAVING changed > ? OR file_id > ? ORDER BY changed, file_id LIMIT ?',
                                 'iiiii', $id, $position[0], $position[0], $position[1], $limit + 1);
            $more = count($files) > $limit;
            $files = array_slice($files, 0, $limit);
            if (count($files)) {
                $last = end($files);
                $position = [intval($last['changed']), intval($last['file_id'])];
            }
            if (!$more) {
                $position = min($position, [$start, 0]);
            }
            return $status + [
                'efforts_version' => ActivityEfforts::VERSION,
                'reset' => $reset,
                'curves' => $this->of_files($id, array_map('intval', array_column($files, 'file_id'))),
                'cursor' => $prefix . implode('.', $position) . '.' . ($more ? $start : 0),
                'more' => $more,
            ];
        });
    }

    /** @return array [the state for the app, the time of the request for the cursor] */
    private function status($id) {
        $row = $this->rows('SELECT history_state, since_ts, files_done, files_total, created_at FROM efforts_history WHERE cs_user_id = ?', 'i', $id)[0] ?? NULL;
        $state = $row['history_state'] ?? ($this->history->is_offered($id) ? self::NONE : self::NOT_OFFERED);
        $since = $row && $state == EffortsHistory::READY ? intval($row['since_ts']) : NULL;
        $whole = $this->history->has_whole_history($id);
        if ($whole === NULL) {
            throw new RuntimeException('mcp_history ' . $this->sql->connection->errno);
        }
        if ($whole) {
            // The job for the AI client did more than the last 12 months
            $first = $this->rows("SELECT MIN(start_time) AS first FROM activity_efforts WHERE cs_user_id = ? AND metric = 'hr'", 'i', $id)[0]['first'];
            $since = min($first === NULL ? PHP_INT_MAX : intval($first), intval($row['since_ts'] ?? EffortsHistory::months_ago()));
            $state = EffortsHistory::READY;
        }
        $processing = $state == EffortsHistory::PROCESSING;
        return [[
            'state' => $state,
            'files_done' => $processing ? intval($row['files_done']) : NULL,
            'files_total' => $processing ? intval($row['files_total']) : NULL,
            'data_since' => $since === NULL ? NULL : gmdate('Y-m-d', $since),
        ], intval($row['created_at'] ?? 0)];
    }

    /**
     * The curves of these files, in this order. A file without an activity is left out: it comes when it's linked
     * (GarminProcess::efforts_were_linked()).
     */
    private function of_files($id, array $file_ids) {
        if (!count($file_ids)) {
            return [];
        }
        $in = implode(',', $file_ids);
        // By the primary keys: activities has no index on file_id
        $activities = array_column($this->rows("SELECT f.file_id, COALESCE(a.parent_activity_id, a.activity_id) AS activity_id FROM fitfiles f JOIN activities a ON a.activity_id = f.activity_id "
                                               . "WHERE f.file_id IN ($in) AND a.cs_user_id = ?", 'i', $id), 'activity_id', 'file_id');
        if (count($activities) < count($file_ids)) {
            // Linked on one side only (maintenance_link_activity_files)
            $activities += array_column($this->rows("SELECT file_id, MIN(COALESCE(parent_activity_id, activity_id)) AS activity_id FROM activities WHERE cs_user_id = ? AND file_id IN ($in) GROUP BY file_id",
                                                    'i', $id), 'activity_id', 'file_id');
        }
        $sessions = [];
        foreach ($this->rows("SELECT file_id, session_index, metric, start_time, points, joined FROM activity_efforts WHERE file_id IN ($in) AND cs_user_id = ? AND efforts_version = ? "
                             . 'ORDER BY file_id, session_index', 'ii', $id, ActivityEfforts::VERSION) as $row) {
            $session = &$sessions[$row['file_id']][$row['session_index']];
            $session = $session ?? ['session' => intval($row['session_index']), 'start_ts' => $row['start_time'] === NULL ? NULL : intval($row['start_time'])] + array_fill_keys(self::METRICS, NULL);
            if (in_array($row['metric'], self::METRICS, true)) {
                $points = json_decode($row['points'] ?? 'null', true);
                $session[$row['metric']] = is_array($points) ? ['points' => $points, 'joined' => json_decode($row['joined'] ?? '[]', true) ?? []] : NULL;
            }
            unset($session);
        }
        $rv = [];
        foreach ($file_ids as $file_id) {
            if (isset($sessions[$file_id], $activities[$file_id])) {
                $rv[] = ['file_id' => $file_id, 'activity_id' => intval($activities[$file_id]), 'efforts_version' => ActivityEfforts::VERSION, 'sessions' => array_values($sessions[$file_id])];
            }
        }
        return $rv;
    }
}
