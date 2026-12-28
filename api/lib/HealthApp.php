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
 * Health data as the app gets it (connectstats/health_days, health_day, health_switch; designs/api-endpoints.md,
 * "Garmin health"). Storing it is in Health, what a record means in HealthSummary.
 *
 * - Days are read in one snapshot with the user's flag, so a request that crosses "turn off"
 *   says off, and never "on, with nothing stored".
 * - `night` and `day_complete` are defined in covered() and night(). The MCP service has the same
 *   definition (mcp_server/connectstats_mcp/health.py): both run setup/health_cases/*.json.
 * - No averages: the app computes them (designs/health-mcp.md, "App").
 * - An error is logged by its number only: a MySQL message can quote a value.
 */
class HealthApp {

    // Values of the `health` field in the app's answers. Without the field, health isn't offered
    const OFF = 'off';
    const ON = 'on';
    const NEEDS_PERMISSION = 'needs_permission';

    /** Value of `health_allowed_users` that offers health to every user */
    const EVERYBODY = 'all';

    /** Rows of health_days per page, default and maximum */
    const MAX_LIMIT = 200;

    /**
     * A row's `ts` is the time of its statement, but it's seen only once its push commits. The next
     * sync starts this long before the current one did. More than a push can take: PHP and MySQL
     * wait 50 s at most for a lock.
     */
    const OVERLAP_S = 600;

    /**
     * Dates whose state every sync sends again: it can change while the row doesn't. More than a
     * health backfill reaches back (Backfill::HEALTH_MAX_DAYS), as its days arrive in any order.
     */
    const RECENT_DAYS = 35;

    /** First part of the cursor. Change it when DAY_FIELDS changes: the apps then read every row again */
    const CURSOR_VERSION = 1;

    /** health_daily column => [name in the answer, type]. The metrics of the MCP tool, durations in seconds */
    const DAY_FIELDS = [
        'sleep_start_ts' => ['sleep_start_ts', 'int'],
        'sleep_end_ts' => ['sleep_end_ts', 'int'],
        'sleep_offset_s' => ['sleep_utc_offset_s', 'int'],
        'sleep_s' => ['sleep_s', 'int'],
        'deep_s' => ['deep_s', 'int'],
        'light_s' => ['light_s', 'int'],
        'rem_s' => ['rem_s', 'int'],
        'awake_s' => ['awake_s', 'int'],
        'nap_s' => ['nap_s', 'int'],
        'sleep_score' => ['sleep_score', 'int'],
        // Garmin's descriptor as received: spec rule
        'sleep_qualifier' => ['sleep_quality', 'string'],
        'hrv_avg' => ['hrv_ms', 'int'],
        'sleep_respiration' => ['respiration_brpm', 'float'],
        'skin_temp_dev_c' => ['skin_temp_deviation_c', 'float'],
        'sleep_spo2' => ['spo2_avg_pct', 'float'],
        'sleep_spo2_min' => ['spo2_min_pct', 'int'],
        'resting_hr' => ['resting_hr_bpm', 'int'],
        'steps' => ['steps', 'int'],
        'avg_stress' => ['stress_avg', 'int'],
        'bb_high' => ['body_battery_high', 'int'],
        'bb_low' => ['body_battery_low', 'int'],
        'bb_wake' => ['body_battery_at_wake', 'int'],
    ];

    /** Keys of Garmin's sleepLevelsMap */
    const STAGES = ['deep', 'light', 'rem', 'awake', 'unmeasurable'];

    private $process;
    private $sql;

    /** @param GarminProcess $process */
    function __construct($process) {
        $this->process = $process;
        $this->sql = $process->sql;
    }

    // =========================================================================
    // The switch
    // =========================================================================

    /** `health_allowed_users`: a list of cs_user_id, or 'all'. Missing, empty or anything else: nobody. */
    function is_offered($cs_user_id) {
        $allowed = $this->process->api_config['health_allowed_users'] ?? [];
        if ($allowed === self::EVERYBODY) {
            return intval($cs_user_id) > 0;
        }
        return is_array($allowed) && intval($cs_user_id) > 0
            && in_array(intval($cs_user_id), array_map('intval', $allowed), true);
    }

    /**
     * OFF, ON or NEEDS_PERMISSION. A user whose flag is on, or who has data kept, has a state even
     * when health isn't offered to them (any more), so that they can turn it off and delete it.
     * @return string|null|false NULL: not offered. false: the database failed
     */
    function state($cs_user_id) {
        return $this->guarded(function () use ($cs_user_id) {
            $user = $this->rows('SELECT u.userId, h.enabled, UNIX_TIMESTAMP(h.enabled_ts) AS consent, EXISTS (SELECT 1 FROM health_summaries s WHERE s.cs_user_id = u.cs_user_id) AS kept FROM users u LEFT JOIN health_settings h ON h.cs_user_id = u.cs_user_id WHERE u.cs_user_id = ?',
                                'i', intval($cs_user_id))[0] ?? NULL;
            if (!$user || !intval($user['enabled'])) {
                return $user && (intval($user['kept']) || $this->is_offered($cs_user_id)) ? self::OFF : NULL;
            }
            // No credentials: Garmin sends nothing until a new login, which asks for the permission
            $garmin = $this->rows('SELECT permissions FROM garmin_oauth2 WHERE userId = ?', 's', $user['userId'])[0] ?? NULL;
            $permissions = json_decode($garmin['permissions'] ?? 'null', true);
            if ($garmin && !is_array($permissions)) {
                // Never read (a login exchanged from OAuth 1.0, or Garmin didn't answer): most likely
                // not granted, as that takes a new login. Data that came since the consent proves it is
                $granted = count($this->rows('SELECT 1 FROM health_summaries WHERE cs_user_id = ? AND received_ts >= ? LIMIT 1',
                                             'ii', intval($cs_user_id), intval($user['consent']) * 1000)) > 0;
            } else {
                $granted = $garmin && in_array($this->process->health()->permission_name(), $permissions, true);
            }
            return $granted ? self::ON : self::NEEDS_PERMISSION;
        });
    }

    /**
     * The fields the app gets for a state: `health`, and `health_history` when health is on but the
     * user didn't allow historical data, so that the last month was never asked for. A new login gives it.
     * Not said any more a month after they turned it on: what it would bring has arrived since.
     */
    function answer($cs_user_id, $state) {
        $missing = $state === self::ON && $this->guarded(function () use ($cs_user_id) {
            $row = $this->rows('SELECT o.permissions FROM health_settings h JOIN garmin_oauth2 o ON o.userId = h.userId '
                               . 'WHERE h.cs_user_id = ? AND h.enabled_ts > NOW() - INTERVAL ? DAY',
                               'ii', intval($cs_user_id), Backfill::HEALTH_MAX_DAYS)[0] ?? NULL;
            $permissions = json_decode($row['permissions'] ?? 'null', true);
            return is_array($permissions) && !in_array(Backfill::PERMISSION, $permissions, true)
                && !$this->process->backfill()->has_health_history($cs_user_id);
        });
        return ['health' => $state] + ($missing ? ['health_history' => self::NEEDS_PERMISSION] : []);
    }

    /**
     * The user turned health on in the app: their consent, recorded with its time. Kept as it is
     * when health is already on. Garmin is asked what they allow, unless all is known to be: the last
     * login may never have told. Then its history is asked for if it can be (else at the next login).
     * @return string|false the new state, or false with $error
     */
    function turn_on($cs_user_id, &$error) {
        $state = $this->state($cs_user_id);
        // Off, with data kept: they can delete it, not turn it on
        if ($state === NULL || ($state === self::OFF && !$this->is_offered($cs_user_id))) {
            $error = 'not_allowed';
            return false;
        }
        if ($state === false || ($state === self::OFF && !$this->process->health()->enable($cs_user_id, 'app'))) {
            $error = 'database';
            return false;
        }
        $userId = $this->process->health()->settings($cs_user_id)['userId'] ?? '';
        $oauth2 = $this->process->oauth2;
        if ($oauth2->has_permission($userId, $this->process->health()->permission_name()) !== true
            || $oauth2->has_permission($userId, Backfill::PERMISSION) !== true) {
            $oauth2->read_permissions($userId);
        }
        $this->process->maybe_start_health_backfill($cs_user_id);
        $state = $this->state($cs_user_id);
        // It is on, whatever a failure or somebody turning it off meanwhile says now
        return $state ?: self::ON;
    }

    /** Off. The data stays, and shows again when it's turned on. @return bool */
    function turn_off($cs_user_id) {
        return $this->process->health()->disable($cs_user_id);
    }

    /** Off, and all the user's health data deleted. @return bool */
    function delete($cs_user_id) {
        return $this->process->health()->delete_users([$cs_user_id]) !== false;
    }

    // =========================================================================
    // What a day's state means
    // =========================================================================

    /**
     * Whether the watch sent each day in full: until the next day starts, or for 24 hours when there
     * is no next day yet. Days aren't all 24 h: clock changes, flights.
     * @param array $dailies rows with calendar_date, start_ts, duration_s, the day after included
     * @return array date => bool, only for dates with a record
     */
    static function covered(array $dailies) {
        $begin = [];
        $until = [];
        foreach ($dailies as $r) {
            $d = $r['calendar_date'];
            $s = intval($r['start_ts']);
            $begin[$d] = min($s, $begin[$d] ?? $s);
            $until[$d] = max($s + intval($r['duration_s']), $until[$d] ?? 0);
        }
        $rv = [];
        foreach ($begin as $d => $s) {
            $rv[$d] = $until[$d] >= ($begin[self::add_days($d, 1)] ?? $s + 86400);
        }
        return $rv;
    }

    /**
     * recorded; not_synced: the watch may still send it; no_data: there is none.
     * @param string|null $seen the last date the watch sent something about: a day or a sleep
     */
    static function night($date, $has_sleep, $complete, $seen) {
        if ($has_sleep) {
            return 'recorded';
        }
        return $seen === NULL || $date > $seen || ($date === $seen && !$complete) ? 'not_synced' : 'no_data';
    }

    static function add_days($date, $n) {
        return gmdate('Y-m-d', gmmktime(0, 0, 0, intval(substr($date, 5, 2)), intval(substr($date, 8, 2)) + $n, intval(substr($date, 0, 4))));
    }

    // =========================================================================
    // Days changed since the last sync
    // =========================================================================

    /**
     * One page of the user's days, in the order they changed.
     *
     * The cursor is <version>.<consent>.<ts>.<date>.<start>: the position in (ts, calendar_date), after
     * which consent it was given (enabled_ts), and while paging the time to start the next sync from.
     * One of another version or consent, or unreadable, starts again from the first row with `reset`.
     *
     * @return array|null|false NULL: the flag is off. false: the database failed
     */
    function days($cs_user_id, $cursor, $limit = self::MAX_LIMIT, $now = NULL) {
        $cs_user_id = intval($cs_user_id);
        $limit = $limit >= 1 && $limit <= self::MAX_LIMIT ? intval($limit) : self::MAX_LIMIT;
        return $this->if_on($cs_user_id, function ($consent) use ($cs_user_id, $cursor, $limit, $now) {
            $now = $now ?? intval($this->rows('SELECT UNIX_TIMESTAMP() AS now')[0]['now']);
            $prefix = self::CURSOR_VERSION . '.' . $consent . '.';
            $reset = !preg_match('/^' . preg_quote($prefix) . '(\d{1,10})\.(\d{4})(\d\d)(\d\d)\.(\d{1,10})$/D', (string)$cursor, $m);
            // [ts, date]: read after it
            $position = $reset ? [0, '0000-00-00'] : [intval($m[1]), "$m[2]-$m[3]-$m[4]"];
            $start = !$reset && intval($m[5]) ? intval($m[5]) : $now - self::OVERLAP_S;

            // Dates are compared as texts: 0000-00-00 isn't a valid DATE
            $rows = $this->rows('SELECT calendar_date, UNIX_TIMESTAMP(ts) AS changed, ' . implode(', ', array_keys(self::DAY_FIELDS))
                                . ' FROM health_daily WHERE cs_user_id = ? AND ts >= FROM_UNIXTIME(?) AND (ts > FROM_UNIXTIME(?) OR CAST(calendar_date AS CHAR) > ?)'
                                . ' ORDER BY ts, calendar_date LIMIT ?',
                                'iiisi', $cs_user_id, $position[0], $position[0], $position[1], $limit + 1);
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            if (count($rows)) {
                $last = end($rows);
                $position = [intval($last['changed']), $last['calendar_date']];
            }
            if (!$more) {
                $position = min($position, [$start, '0000-00-00']);
            }

            $facts = $this->facts($cs_user_id, $now);
            $recent = [];
            if ($facts['first'] !== NULL) {
                $from = max($facts['first'], self::add_days($facts['last'], 1 - self::RECENT_DAYS));
                $slept = array_column($this->rows('SELECT calendar_date FROM health_daily WHERE cs_user_id = ? AND calendar_date >= ? AND sleep_s IS NOT NULL',
                                                  'is', $cs_user_id, $from), 'calendar_date', 'calendar_date');
                $covered = $this->covered_between($cs_user_id, $from, $facts['last']);
                for ($d = $from; $d <= $facts['last']; $d = self::add_days($d, 1)) {
                    $recent[] = ['date' => $d] + self::day_state($d, isset($slept[$d]), $covered, $facts['seen']);
                }
            }
            $dates = array_column($rows, 'calendar_date');
            $covered = count($dates) ? $this->covered_between($cs_user_id, min($dates), max($dates)) : [];
            return [
                'reset' => $reset,
                'days' => array_map(function ($row) use ($covered, $facts) {
                    return self::day_row($row['calendar_date'], $row, $covered, $facts['seen']);
                }, $rows),
                'recent' => $recent,
                'data_since' => $facts['first'],
                'watch_synced_until_ts' => $facts['until'],
                'cursor' => sprintf('%s%d.%s.%d', $prefix, $position[0], str_replace('-', '', $position[1]), $more ? $start : 0),
                'more' => $more,
            ];
        });
    }

    // =========================================================================
    // One day
    // =========================================================================

    /**
     * A day with what the Day screen draws: sleep stages, Body Battery from the start of the night,
     * overnight HRV. A date without anything has the same shape, with nulls and empty lists.
     *
     * @param string $date valid Y-m-d
     * @return array|null|false NULL: the flag is off. false: the database failed
     */
    function day($cs_user_id, $date) {
        $cs_user_id = intval($cs_user_id);
        return $this->if_on($cs_user_id, function () use ($cs_user_id, $date) {
            $row = $this->rows('SELECT calendar_date, ' . implode(', ', array_keys(self::DAY_FIELDS)) . ' FROM health_daily WHERE cs_user_id = ? AND calendar_date = ?',
                               'is', $cs_user_id, $date)[0] ?? [];
            $before = self::add_days($date, -1);
            $by_date = [];
            foreach ($this->rows("SELECT calendar_date, type, start_ts, received_ts, data FROM health_summaries WHERE cs_user_id = ? AND calendar_date IN (?, ?) "
                                 . "AND type IN ('dailies', 'sleeps', 'hrv', 'stressDetails')", 'iss', $cs_user_id, $before, $date) as $r) {
                $by_date[$r['calendar_date']][$r['type']][] = $r;
            }
            // The record the day's columns come from (Health::recompute())
            $record = function ($d, $type) use ($by_date) {
                $rows = $by_date[$d][$type] ?? [];
                $i = HealthSummary::pick($type, $rows);
                return HealthSummary::normalized($i === NULL ? [] : (Health::decode($rows[$i]['data']) ?? []));
            };
            $facts = $this->facts($cs_user_id, 0);
            $dailies = $record($date, 'dailies');
            $dailies_row = HealthSummary::daily('dailies', $dailies);
            $day_start = self::whole($dailies['startTimeInSeconds'] ?? NULL);
            $sleep = $record($date, 'sleeps');
            return [
                'day' => self::day_row($date, $row, $this->covered_between($cs_user_id, $date, $date), $facts['seen']),
                'day_start_ts' => $day_start,
                'day_utc_offset_s' => self::whole($dailies['startTimeOffsetInSeconds'] ?? NULL),
                'day_data_until_ts' => $day_start === NULL ? NULL : $day_start + intval($dailies_row['day_duration_s']),
                'sleep_stages' => self::stages($sleep['sleepLevelsMap'] ?? NULL),
                'body_battery' => self::body_battery($record($date, 'stressDetails'), $record($before, 'stressDetails'),
                                                     self::whole($sleep['startTimeInSeconds'] ?? NULL)),
                'hrv_ms' => self::samples($record($date, 'hrv'), 'hrvValues', HealthSummary::RANGES['hrv_avg']),
            ];
        });
    }

    /** Garmin's sleepLevelsMap as one list in time order */
    static function stages($levels) {
        $rv = [];
        foreach (self::STAGES as $stage) {
            $intervals = is_array($levels) && is_array($levels[$stage] ?? NULL) ? $levels[$stage] : [];
            foreach ($intervals as $interval) {
                $start = is_array($interval) ? self::whole($interval['startTimeInSeconds'] ?? NULL) : NULL;
                $end = is_array($interval) ? self::whole($interval['endTimeInSeconds'] ?? NULL) : NULL;
                if ($start !== NULL && $end !== NULL && $end > $start) {
                    $rv[] = ['stage' => $stage, 'start_ts' => $start, 'end_ts' => $end];
                }
            }
        }
        usort($rv, function ($a, $b) { return [$a['start_ts'], $a['end_ts']] <=> [$b['start_ts'], $b['end_ts']]; });
        return $rv;
    }

    /** The day's Body Battery, from the start of its night: those hours are in the record of the day before */
    static function body_battery(array $record, array $record_before, $sleep_start) {
        $day = self::samples($record, 'timeOffsetBodyBatteryValues', HealthSummary::RANGES['bb_high']);
        if ($sleep_start === NULL) {
            return $day;
        }
        $end = self::whole($record['startTimeInSeconds'] ?? NULL) ?? PHP_INT_MAX;
        $night = array_filter(self::samples($record_before, 'timeOffsetBodyBatteryValues', HealthSummary::RANGES['bb_high']),
                              function ($sample) use ($sleep_start, $end) { return $sample[0] >= $sleep_start && $sample[0] < $end; });
        return array_merge(array_values($night), $day);
    }

    /** A curve {"<seconds since the start>": value} as [[epoch seconds, value], ...] in time order. Codes and impossible values are left out */
    static function samples(array $record, $field, array $range) {
        $start = self::whole($record['startTimeInSeconds'] ?? NULL);
        $rv = [];
        if ($start !== NULL && is_array($record[$field] ?? NULL)) {
            foreach ($record[$field] as $offset => $v) {
                if (is_numeric($offset) && count(HealthSummary::curve([$v], $range))) {
                    $rv[] = [$start + intval($offset), self::whole($v)];
                }
            }
        }
        sort($rv);
        return $rv;
    }

    private static function whole($v) {
        return is_int($v) || (is_float($v) && is_finite($v)) ? intval(round($v)) : NULL;
    }

    // =========================================================================
    // Parts
    // =========================================================================

    private static function day_state($date, $has_sleep, array $covered, $seen) {
        $complete = $covered[$date] ?? false;
        return ['night' => self::night($date, $has_sleep, $complete, $seen), 'day_complete' => $complete];
    }

    /** @param array $row columns of health_daily, empty when the date has none */
    private static function day_row($date, array $row, array $covered, $seen) {
        $rv = ['date' => $date] + self::day_state($date, isset($row['sleep_s']), $covered, $seen);
        foreach (self::DAY_FIELDS as $column => list($name, $type)) {
            $v = $row[$column] ?? NULL;
            // DECIMAL comes as a text
            $rv[$name] = $v === NULL ? NULL : ($type === 'int' ? intval($v) : ($type === 'float' ? floatval($v) : $v));
        }
        return $rv;
    }

    /**
     * What the user's days are judged by: `first` date with data, `seen` (night()), `last` date to
     * speak of (today where they last slept, or the last day the watch sent) and `until` when it has sent it.
     */
    private function facts($cs_user_id, $now) {
        $first = $this->rows('SELECT MIN(calendar_date) AS d FROM health_daily WHERE cs_user_id = ?', 'i', $cs_user_id)[0]['d'] ?? NULL;
        $latest = $this->rows("SELECT calendar_date, start_ts, duration_s FROM health_summaries WHERE cs_user_id = ? AND type = 'dailies' ORDER BY start_ts DESC LIMIT 1",
                              'i', $cs_user_id)[0] ?? NULL;
        $slept = $this->rows('SELECT calendar_date FROM health_daily WHERE cs_user_id = ? AND sleep_s IS NOT NULL ORDER BY calendar_date DESC LIMIT 1',
                             'i', $cs_user_id)[0]['calendar_date'] ?? NULL;
        $offset = $this->rows('SELECT sleep_offset_s FROM health_daily WHERE cs_user_id = ? AND sleep_offset_s IS NOT NULL ORDER BY calendar_date DESC LIMIT 1',
                              'i', $cs_user_id)[0]['sleep_offset_s'] ?? 0;
        $latest_date = $latest['calendar_date'] ?? NULL;
        return [
            'first' => $first,
            'seen' => max($latest_date, $slept) ?? $first,
            'last' => max(gmdate('Y-m-d', $now + intval($offset)), $latest_date ?? $first ?? ''),
            'until' => $latest ? intval($latest['start_ts']) + intval($latest['duration_s']) : NULL,
        ];
    }

    private function covered_between($cs_user_id, $from, $to) {
        return self::covered($this->rows("SELECT calendar_date, start_ts, duration_s FROM health_summaries "
                                         . "WHERE cs_user_id = ? AND type = 'dailies' AND calendar_date >= ? AND calendar_date <= ?",
                                         'iss', $cs_user_id, $from, self::add_days($to, 1)));
    }

    // =========================================================================
    // Database
    // =========================================================================

    /**
     * $read in one snapshot, if the user's flag is on in that same snapshot.
     * @param callable $read given the time of the user's consent
     * @return mixed its answer; NULL: off; false: the database failed
     */
    private function if_on($cs_user_id, callable $read) {
        return $this->guarded(function () use ($cs_user_id, $read) {
            $conn = $this->sql->connection;
            if (!$conn->begin_transaction(MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT)) {
                throw new RuntimeException('begin ' . $conn->errno);
            }
            try {
                $settings = $this->rows('SELECT enabled, UNIX_TIMESTAMP(enabled_ts) AS consent FROM health_settings WHERE cs_user_id = ?', 'i', $cs_user_id)[0] ?? NULL;
                return $settings && intval($settings['enabled']) == 1 ? $read(intval($settings['consent'])) : NULL;
            } finally {
                $conn->rollback();
            }
        });
    }

    private function guarded(callable $f) {
        try {
            return $f();
        } catch (RuntimeException $e) {
            error_log('health for the app: database error, ' . $e->getMessage());
            return false;
        }
    }

    /** All rows of a query. A failure is an exception, so that it's never read as "no data" */
    private function rows($query, $types = '', ...$params) {
        $conn = $this->sql->connection;
        $stmt = $conn->prepare($query);
        if (!$stmt) {
            throw new RuntimeException('prepare ' . $conn->errno);
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $res = $stmt->execute() ? $stmt->get_result() : false;
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : NULL;
        $errno = $stmt->errno;
        $stmt->close();
        if ($rows === NULL) {
            throw new RuntimeException('query ' . $errno);
        }
        return $rows;
    }
}
