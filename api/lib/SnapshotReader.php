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
 * How the app's own answers read the database (HealthApp, EffortsApp): in one snapshot, and with a failure
 * that is never taken for "no data". For a class with $sql and a constant LOG, its name in the log.
 */
trait SnapshotReader {

    /**
     * $read in one snapshot of the database.
     * @return mixed its answer; false: the database failed
     */
    private function snapshot(callable $read) {
        return $this->guarded(function () use ($read) {
            $conn = $this->sql->connection;
            if (!$conn->begin_transaction(MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT)) {
                throw new RuntimeException('begin ' . $conn->errno);
            }
            try {
                return $read();
            } finally {
                $conn->rollback();
            }
        });
    }

    /** An error is logged by its number only: a MySQL message can quote a value */
    private function guarded(callable $f) {
        try {
            return $f();
        } catch (RuntimeException $e) {
            error_log(self::LOG . ': database error, ' . $e->getMessage());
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
