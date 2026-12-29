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
 * Best efforts of a FIT file: the best average over each duration, or the shortest time over each distance
 * (designs/best-efforts.md has the definition and the reasons). `fitjson activity --efforts` calculates them, with the
 * Swift code that the app uses (github.com/roznet/FitFileParser, `BestEfforts`). Here is what the server makes of them:
 * the table and its rows.
 *
 * Pure: no database, no I/O. GarminProcess::save_activity_efforts() stores the rows.
 */
class ActivityEfforts {

    /**
     * The version of the definition that is stored, and that `fitjson` must have: BestEfforts.version there. Change it with
     * the version of fitjson in docker/Dockerfile, in one commit. Then the history job refills older rows
     * (McpHistory::again()) and, for the app, EffortsHistory does when a user opens it.
     */
    const VERSION = 6;

    /** developer_power: a foot pod's (Stryd), on runs. Never mixed with `power`, the watch's or the power meter's */
    const METRICS = [ 'power', 'developer_power', 'hr', 'pace', 'climb_rate' ];

    /** W. A sensor error above this, for the tracks (ActivityTracks) as for the best efforts */
    const MAX_POWER = 2500;

    /** Columns of `activity_efforts` (GarminProcess::ensure_schema()) */
    const COLUMNS = [
        'file_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'session_index' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
        'metric' => 'VARCHAR(16) NOT NULL',
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'start_time' => 'BIGINT(20) UNSIGNED',
        'efforts_version' => 'SMALLINT UNSIGNED NOT NULL',
        // [[seconds or metres, value, start_s, standing_still_s], ...]. []: not recorded, or too short.
        // NULL: the file's records couldn't be read, so nothing is known
        'points' => 'TEXT',
        // The same with paused_s at the end, only the points that are better across pauses
        'joined' => 'TEXT',
        'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ];
    const KEYS = [
        'PRIMARY KEY (`file_id`, `session_index`, `metric`)',
        'INDEX `user_metric_start` (`cs_user_id`, `metric`, `start_time`)',
        // What changed since the app's last sync (EffortsApp). Tables from before v21 get it by hand
        'INDEX `user_ts` (`cs_user_id`, `ts`, `file_id`)',
    ];

    /**
     * One row per session and metric, also for a metric that wasn't recorded: that tells "no power meter" from
     * "not calculated yet". Every row has NULL points when the document came without its curves.
     * Values: W, bpm, seconds over the distance, m/h, to one decimal. start_s counts from the start of the
     * session, pauses included. standing_still_s is NULL when neither speed nor distance says.
     * @param array $doc the `fitjson activity --efforts` document (GarminProcess::fit_import_document())
     * @throws UnexpectedValueException when fitjson has another version of the definition: nothing must be stored then,
     *         not even NULL, which would mean that this version was tried
     * @throws RuntimeException when the curves aren't those of the sessions
     */
    static function from_fit( array $doc ) : array {
        $sessions = $doc['messages']['session'] ?? [];
        $efforts = $doc['efforts'] ?? null;
        if( $efforts !== null && ( $efforts['version'] ?? null ) !== self::VERSION ){
            throw new \UnexpectedValueException( sprintf( 'fitjson has version %s of the best efforts, not %d', json_encode( $efforts['version'] ?? null ), self::VERSION ) );
        }
        if( strpos( $doc['efforts_failed'] ?? '', 'unknown option' ) !== false ){
            throw new \UnexpectedValueException( 'fitjson is too old for best efforts: ' . $doc['efforts_failed'] );
        }
        $curves = $efforts['sessions'] ?? null;
        if( $curves !== null && count( $curves ) != count( $sessions ) ){
            throw new \RuntimeException( sprintf( 'curves of %d sessions, for %d', count( $curves ), count( $sessions ) ) );
        }
        $rows = [];
        foreach( $sessions as $index => $session ){
            $start = ActivityMetrics::num( $session['start_time'] ?? null );
            foreach( self::METRICS as $metric ){
                $curve = $curves === null ? null : $curves[$index][$metric] ?? null;
                if( $curves !== null && ! is_array( $curve['points'] ?? null ) ){
                    throw new \RuntimeException( "no $metric in the curves of session $index" );
                }
                $rows[] = [
                    'session_index' => $index,
                    'metric' => $metric,
                    'start_time' => $start === null ? null : intval( $start ),
                    'efforts_version' => self::VERSION,
                    'points' => $curve['points'] ?? null,
                    'joined' => $curve['joined'] ?? null,
                ];
            }
        }
        return $rows;
    }
}
