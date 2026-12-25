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
 * Connections of AI clients to a user's data through the MCP service (designs/mcp-auth.md):
 * pairing codes, the user's Allow, the list, and ending access. All the rules of the PHP side
 * live here; mcp_pair.php and the app endpoints only call it. The MCP service (mcp_server/)
 * does the rest of the sign-in on the same tables, with its own MySQL user.
 *
 *   waiting  -> the code was created, nobody typed it yet            (start, here)
 *   typed    -> typed in the browser that carries a sign-in          (MCP service)
 *   allowed  -> the user said yes                                    (allow, here)
 *   used     -> the connection exists                                (MCP service)
 *   refused  -> refused, cancelled by a newer code, or access ended
 *
 * - Every change of state is one conditional UPDATE and its affected rows decide: two requests
 *   can't both win. Times are MySQL's (UNIX_TIMESTAMP()), never the caller's clock.
 * - Locks are taken in the same order everywhere: tokens, then mcp_pairings, then
 *   mcp_connections. A sign-out clears the app login and ends the connections in one
 *   transaction, so a code created or allowed meanwhile is either ended with the rest, or refused.
 * - A database failure is never "nothing to do": functions return false, and callers must stop.
 * - Codes are only in the answer of start(). Never log one.
 */
class McpPairing {

    /**
     * What a connection may be given. A user can only choose `health:read` with their health flag
     * on (available_scopes()), and the MCP service checks the flag again at every call.
     */
    const SCOPES = ['activities:read', 'health:read'];
    const HEALTH_SCOPE = 'health:read';

    const PAIRING_COLUMNS = [
        'pairing_id' => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        // The app login that created the code; NULL for the command line
        'token_id' => 'BIGINT(20) UNSIGNED',
        'code_hash' => 'CHAR(64) NOT NULL',
        'scopes' => 'VARCHAR(255) NOT NULL',
        'pairing_state' => "VARCHAR(16) NOT NULL DEFAULT 'waiting'",
        // The sign-in whose browser typed the code
        'login_id' => 'BIGINT(20) UNSIGNED',
        'created_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'typed_at' => 'BIGINT(20) UNSIGNED',
        'expires_at' => 'BIGINT(20) UNSIGNED NOT NULL',
    ];
    const PAIRING_KEYS = [
        'UNIQUE KEY `code_hash` (`code_hash`)',
        'INDEX `cs_user_id` (`cs_user_id`)',
        'INDEX `login_id` (`login_id`)',
        'INDEX `expires_at` (`expires_at`)',
    ];

    /** Sign-ins in progress, written by the MCP service only */
    const LOGIN_COLUMNS = [
        'login_id' => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
        // SHA-256 of the cookie that ties the sign-in to one browser
        'browser_hash' => 'CHAR(64) NOT NULL',
        // open, typed, done or failed
        'step' => "VARCHAR(16) NOT NULL DEFAULT 'open'",
        'client_id' => 'VARCHAR(255) NOT NULL',
        // From the service's own list of clients, never from the request
        'client_name' => 'VARCHAR(64) NOT NULL',
        // "Chrome on a Mac": one of a few known names
        'browser' => 'VARCHAR(64) NOT NULL',
        'redirect_uri' => 'VARCHAR(255) NOT NULL',
        'oauth_state' => 'TEXT NOT NULL',
        'code_challenge' => 'CHAR(43) NOT NULL',
        'scopes' => 'VARCHAR(255) NOT NULL',
        'wrong_codes' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'created_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'expires_at' => 'BIGINT(20) UNSIGNED NOT NULL',
    ];
    const LOGIN_KEYS = [
        'UNIQUE KEY `browser_hash` (`browser_hash`)',
        'INDEX `expires_at` (`expires_at`)',
    ];

    /** One user, one client, one approval */
    const CONNECTION_COLUMNS = [
        'connection_id' => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'cs_user_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'pairing_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        'client_id' => 'VARCHAR(255) NOT NULL',
        'client_name' => 'VARCHAR(64) NOT NULL',
        'browser' => 'VARCHAR(64) NOT NULL',
        'scopes' => 'VARCHAR(255) NOT NULL',
        'created_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'last_used_at' => 'BIGINT(20) UNSIGNED',
        'expires_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'revoked_at' => 'BIGINT(20) UNSIGNED',
        'revoked_why' => 'VARCHAR(32)',
    ];
    const CONNECTION_KEYS = [
        'UNIQUE KEY `pairing_id` (`pairing_id`)',
        'INDEX `cs_user_id` (`cs_user_id`)',
        'INDEX `expires_at` (`expires_at`)',
    ];

    /** Authorization codes, access and refresh tokens, written by the MCP service only */
    const TOKEN_COLUMNS = [
        'token_hash' => 'CHAR(64) NOT NULL PRIMARY KEY',
        // code, access or refresh
        'kind' => 'VARCHAR(16) NOT NULL',
        'connection_id' => 'BIGINT(20) UNSIGNED NOT NULL',
        // For a code: the sign-in, which has the redirect and the PKCE challenge
        'login_id' => 'BIGINT(20) UNSIGNED',
        'scopes' => 'VARCHAR(255) NOT NULL',
        'resource' => 'VARCHAR(255) NOT NULL',
        'created_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        'expires_at' => 'BIGINT(20) UNSIGNED NOT NULL',
        // Codes and refresh tokens work once
        'used_at' => 'BIGINT(20) UNSIGNED',
    ];
    const TOKEN_KEYS = [
        'INDEX `connection_id` (`connection_id`)',
        'INDEX `kind_expires` (`kind`, `expires_at`)',
    ];

    /** 32 characters: no 0/O, no 1/I */
    const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    const CODE_LENGTH = 8;
    /** Seconds to type the code */
    const CODE_LIFETIME = 180;
    /** Seconds for the waiting page to pick up the answer */
    const ALLOWED_LIFETIME = 120;
    /** Seconds without a call from the app before connections pause: PAUSE_AFTER in the MCP service */
    const PAUSE_AFTER = 90 * 86400;
    /** What the user adds in Claude, unless `mcp_url` is in the config */
    const DEFAULT_URL = 'https://mcp.connectstats.app/mcp';

    const DAY = 86400;
    /** Days ended connections and their tokens are kept, to investigate an incident */
    const ENDED_DAYS = 90;

    const NO_SUCH_TABLE = 1146;

    private $sql;
    private $api_config;
    /** Why the last call was refused or failed; never holds a code */
    public $last_error = NULL;
    /** MySQL error number of the last failed statement */
    private $errno = 0;
    /** Connections ended by the last revoke */
    public $revoked = 0;

    function __construct($sql, $api_config) {
        $this->sql = $sql;
        $this->api_config = $api_config;
    }

    // =========================================================================
    // Who may connect
    // =========================================================================

    /** `mcp_allowed_users`: a list of cs_user_id. Missing, empty or not a list: nobody. */
    function is_allowed($cs_user_id) {
        $allowed = $this->api_config['mcp_allowed_users'] ?? [];
        return is_array($allowed) && intval($cs_user_id) > 0
            && in_array(intval($cs_user_id), array_map('intval', $allowed), true);
    }

    /**
     * What this user can choose to share: health only once their health flag is on.
     * @return string[]|false false if the database failed
     */
    function available_scopes($cs_user_id) {
        $scopes = static::SCOPES;
        if (in_array(self::HEALTH_SCOPE, $scopes, true)) {
            $row = $this->row('SELECT enabled FROM health_settings WHERE cs_user_id = ?', 'i', $cs_user_id);
            if ($row === false) {
                return $this->fail('database');
            }
            if (!$row || intval($row['enabled']) != 1) {
                $scopes = array_values(array_diff($scopes, [self::HEALTH_SCOPE]));
            }
        }
        return $scopes;
    }

    /** The address of the MCP service, to add in Claude */
    function url() {
        return $this->api_config['mcp_url'] ?? self::DEFAULT_URL;
    }

    // =========================================================================
    // Pairing
    // =========================================================================

    static function new_code() {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }
        return $code;
    }

    /** K7QF-2MXR */
    static function format_code($code) {
        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    /**
     * Create a code for a user. Cancels the user's previous one. Call it through
     * GarminProcess::mcp_start(), which also makes sure the user is told about the connection.
     *
     * @param int|null $token_id the app login asking, already authenticated by the caller, which
     *        must be an OAuth 2.0 one (server_token). NULL only from the command line.
     * @return array|false ['pairing_id', 'code', 'expires_in'], false with last_error:
     *         not_allowed, bad_scopes, login_needed or database
     */
    function start($cs_user_id, array $scopes, $token_id = NULL) {
        $cs_user_id = intval($cs_user_id);
        if (!$this->is_allowed($cs_user_id)) {
            return $this->fail('not_allowed');
        }
        $scopes = array_values(array_unique($scopes));
        $available = $this->available_scopes($cs_user_id);
        if ($available === false) {
            return false;
        }
        if (count($scopes) == 0 || array_diff($scopes, $available)) {
            return $this->fail('bad_scopes');
        }
        $scopes = implode(' ', $scopes);
        $code = self::new_code();
        $hash = hash('sha256', $code);
        $pairing_id = 0;

        $refused = NULL;
        $ok = $this->transaction(function () use ($cs_user_id, $scopes, $token_id, $hash, &$pairing_id, &$refused) {
            // The user's row: two starts at once would leave two live codes
            $user = $this->row('SELECT cs_user_id FROM users WHERE cs_user_id = ? FOR UPDATE', 'i', $cs_user_id);
            if ($user === false) {
                return false;
            }
            if (!$user) {
                $refused = 'not_allowed';
                return false;
            }
            $live = $this->login_is_live($cs_user_id, $token_id);
            if ($live !== true) {
                $refused = $live === NULL ? 'login_needed' : NULL;
                return false;
            }
            if ($this->change("UPDATE mcp_pairings SET pairing_state = 'refused' WHERE cs_user_id = ? AND pairing_state IN ('waiting', 'typed', 'allowed')",
                              'i', $cs_user_id) === false) {
                return false;
            }
            $n = $this->change('INSERT INTO mcp_pairings (cs_user_id, token_id, code_hash, scopes, created_at, expires_at) '
                               . 'VALUES (?, ?, ?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + ' . self::CODE_LIFETIME . ')',
                               'iiss', $cs_user_id, $token_id, $hash, $scopes);
            $pairing_id = intval($this->sql->connection->insert_id);
            return $n === 1 && $pairing_id > 0;
        });
        if (!$ok) {
            return $this->fail($refused ?? 'database');
        }
        return ['pairing_id' => $pairing_id, 'code' => self::format_code($code), 'expires_in' => self::CODE_LIFETIME];
    }

    /**
     * Where a pairing stands, for the login that started it.
     * @return array|null|false state (with 'expired'), scopes, seconds left and, once typed,
     *         what is connecting. NULL: no such pairing for this user and login. false: database
     */
    function state($pairing_id, $cs_user_id, $token_id = NULL) {
        $row = $this->row('SELECT p.pairing_state, p.scopes, CAST(p.expires_at AS SIGNED) - UNIX_TIMESTAMP() AS seconds, l.client_name, l.browser, l.redirect_uri '
                          . 'FROM mcp_pairings p LEFT JOIN mcp_logins l ON l.login_id = p.login_id '
                          . 'WHERE p.pairing_id = ? AND p.cs_user_id = ? AND p.token_id <=> ?',
                          'iii', $pairing_id, $cs_user_id, $token_id);
        if (!$row) {
            return $row;
        }
        $state = $row['pairing_state'];
        if ($row['seconds'] <= 0 && in_array($state, ['waiting', 'typed', 'allowed'])) {
            $state = 'expired';
        }
        return [
            'state' => $state,
            'scopes' => explode(' ', $row['scopes']),
            'expires_in' => max(0, intval($row['seconds'])),
            'client' => $row['client_name'],
            'browser' => $row['browser'],
            // Where the answer goes: the host, so "localhost" shows it stays on that computer
            'returns_to' => $row['redirect_uri'] ? (string)parse_url($row['redirect_uri'], PHP_URL_HOST) : NULL,
        ];
    }

    /**
     * The pairing in progress of this app login, for an app opened by a push that no longer knows
     * which one it started.
     * @return int|null|false NULL: nothing in progress. false: database
     */
    function current($cs_user_id, $token_id) {
        $row = $this->row("SELECT pairing_id FROM mcp_pairings WHERE cs_user_id = ? AND token_id = ? AND pairing_state IN ('waiting', 'typed', 'allowed') "
                          . 'AND expires_at > UNIX_TIMESTAMP() ORDER BY pairing_id DESC LIMIT 1', 'ii', $cs_user_id, $token_id);
        return $row ? intval($row['pairing_id']) : $row;
    }

    /**
     * How far a pairing got, for the server's own notices (McpNotices): not limited to one user,
     * never an answer to anyone.
     * @return array|null|false cs_user_id, pairing_state, seconds left (negative when over),
     *         expires_at, client_name, browser, connection_id, revoked_at
     */
    function progress($pairing_id) {
        return $this->row('SELECT p.cs_user_id, p.pairing_state, CAST(p.expires_at AS SIGNED) - UNIX_TIMESTAMP() AS seconds, p.expires_at, '
                          . 'l.client_name, l.browser, c.connection_id, c.revoked_at FROM mcp_pairings p '
                          . 'LEFT JOIN mcp_logins l ON l.login_id = p.login_id LEFT JOIN mcp_connections c ON c.pairing_id = p.pairing_id '
                          . 'WHERE p.pairing_id = ?', 'i', $pairing_id);
    }

    /**
     * The user says yes. Only once a code was typed, in time, and from the login that started
     * the pairing, if it's still signed in.
     * @return bool false: nothing allowed, last_error is not_allowed, login_needed, too_late or database
     */
    function allow($pairing_id, $cs_user_id, $token_id = NULL) {
        if (!$this->is_allowed($cs_user_id)) {
            return $this->fail('not_allowed');
        }
        $refused = NULL;
        $ok = $this->transaction(function () use ($pairing_id, $cs_user_id, $token_id, &$refused) {
            $live = $this->login_is_live($cs_user_id, $token_id);
            if ($live !== true) {
                $refused = $live === NULL ? 'login_needed' : NULL;
                return false;
            }
            $n = $this->change("UPDATE mcp_pairings SET pairing_state = 'allowed', expires_at = UNIX_TIMESTAMP() + " . self::ALLOWED_LIFETIME
                               . " WHERE pairing_id = ? AND cs_user_id = ? AND token_id <=> ? AND pairing_state = 'typed' AND expires_at > UNIX_TIMESTAMP()",
                               'iii', $pairing_id, $cs_user_id, $token_id);
            if ($n === 0) {
                $refused = 'too_late';
            }
            return $n === 1;
        });
        if (!$ok) {
            return $this->fail($refused ?? 'database');
        }
        error_log(sprintf('mcp: pairing %d allowed for user %d', $pairing_id, $cs_user_id));
        return true;
    }

    /** The user says no, or cancels. @return bool false: too_late (nothing to refuse) or database */
    function refuse($pairing_id, $cs_user_id, $token_id = NULL) {
        $n = $this->change("UPDATE mcp_pairings SET pairing_state = 'refused' WHERE pairing_id = ? AND cs_user_id = ? AND token_id <=> ? "
                           . "AND pairing_state IN ('waiting', 'typed', 'allowed')", 'iii', $pairing_id, $cs_user_id, $token_id);
        if ($n !== 1) {
            return $this->fail($n === 0 ? 'too_late' : 'database');
        }
        error_log(sprintf('mcp: pairing %d refused for user %d', $pairing_id, $cs_user_id));
        return true;
    }

    /**
     * Whether the app login can create and allow codes: it belongs to the user and has a
     * server_token. An OAuth 1.0 login has none, a signed-out one no longer. Locks the row, so
     * a sign-out waits for the caller's transaction, or the caller sees its result.
     * @return bool|null true, NULL if not, false if the database failed
     */
    private function login_is_live($cs_user_id, $token_id) {
        if ($token_id === NULL) {
            return PHP_SAPI === 'cli' ? true : NULL;
        }
        $row = $this->row("SELECT token_id FROM tokens WHERE token_id = ? AND cs_user_id = ? AND server_token_hash IS NOT NULL AND server_token_hash <> '' FOR SHARE",
                          'ii', $token_id, $cs_user_id);
        return $row === false ? false : ($row ? true : NULL);
    }

    // =========================================================================
    // Connections
    // =========================================================================

    /**
     * Live connections, newest first: of one user, or all for the command line (NULL).
     * `paused`: 1 when the app wasn't used for PAUSE_AFTER, by the same rule as the MCP service.
     * @return array|false
     */
    function connections($cs_user_id = NULL) {
        $query = 'SELECT c.connection_id, c.cs_user_id, c.client_name, c.browser, c.scopes, c.created_at, c.last_used_at, c.expires_at, '
               . 'IF(u.last_ts IS NULL OR UNIX_TIMESTAMP(u.last_ts) + ' . self::PAUSE_AFTER . ' <= UNIX_TIMESTAMP(), 1, 0) AS paused '
               . 'FROM mcp_connections c LEFT JOIN users_usage u ON u.cs_user_id = c.cs_user_id '
               . 'WHERE c.revoked_at IS NULL AND c.expires_at > UNIX_TIMESTAMP()';
        return $cs_user_id === NULL
            ? $this->rows($query . ' ORDER BY c.connection_id DESC')
            : $this->rows($query . ' AND c.cs_user_id = ? ORDER BY c.connection_id DESC', 'i', $cs_user_id);
    }

    /**
     * End one connection. The app passes its user, so it can only end its own.
     * @return bool false: not_found (or already ended), or database
     */
    function revoke($connection_id, $cs_user_id, $why) {
        $query = 'UPDATE mcp_connections SET revoked_at = UNIX_TIMESTAMP(), revoked_why = ? WHERE connection_id = ? AND revoked_at IS NULL';
        $n = $cs_user_id === NULL
            ? $this->change($query, 'si', $why, $connection_id)
            : $this->change($query . ' AND cs_user_id = ?', 'sii', $why, $connection_id, $cs_user_id);
        if ($n !== 1) {
            return $this->fail($n === 0 ? 'not_found' : 'database');
        }
        error_log(sprintf('mcp: connection %d ended (%s)', $connection_id, $why));
        return true;
    }

    /**
     * End all access of these users: live connections and codes not used yet. On its own when
     * their app logins stay; otherwise use sign_out(), which does both or nothing.
     * @param int $seconds_ago for a sign-out told late (the phone had no network): only what was
     *        paired before it, so that a connection paired since then stays
     * @return bool false if the database failed: the access may still be open
     */
    function revoke_users(array $cs_user_ids, $why, $seconds_ago = 0) {
        $this->revoked = 0;
        $total = 0;
        foreach (array_chunk($this->ids($cs_user_ids), 1000) as $ids) {
            if (!$this->transaction(function () use ($ids, $why, $seconds_ago) { return $this->end_access($ids, $why, $seconds_ago); })) {
                return $this->fail('database');
            }
            $total += $this->revoked;
        }
        $this->revoked = $total;
        return true;
    }

    /**
     * Take health out of what the user allowed so far: they are turning health data on again, and
     * a yes from before they turned it off doesn't count for the new data. Connections keep the
     * rest, and get health by connecting again. One that had health only is ended.
     * In the caller's transaction (Health::enable()), so that health is never on without it.
     * @return bool false if the database failed
     */
    function forget_health($cs_user_id) {
        $has = "FIND_IN_SET('" . self::HEALTH_SCOPE . "', REPLACE(scopes, ' ', ','))";
        $without = "TRIM(REPLACE(CONCAT(' ', scopes, ' '), ' " . self::HEALTH_SCOPE . " ', ' '))";
        // Pairings first, as in end_access()
        if ($this->change("UPDATE mcp_pairings SET scopes = $without WHERE cs_user_id = ? AND pairing_state IN ('waiting', 'typed', 'allowed') AND $has",
                          'i', $cs_user_id) === false) {
            // Not created yet: nothing was allowed
            return $this->errno == self::NO_SUCH_TABLE;
        }
        $only = $this->change("UPDATE mcp_connections SET revoked_at = UNIX_TIMESTAMP(), revoked_why = 'health_off' "
                              . "WHERE cs_user_id = ? AND revoked_at IS NULL AND scopes = '" . self::HEALTH_SCOPE . "'", 'i', $cs_user_id);
        $n = $only === false ? false : $this->change("UPDATE mcp_connections SET scopes = $without WHERE cs_user_id = ? AND revoked_at IS NULL AND $has", 'i', $cs_user_id);
        if ($n === false) {
            return false;
        }
        if ($n + $only > 0) {
            error_log(sprintf('mcp: health taken out of %d connection(s), %d ended', $n, $only));
        }
        return true;
    }

    /** Everything, for everyone. @return bool */
    function revoke_all($why) {
        $ok = $this->transaction(function () use ($why) { return $this->end_access(NULL, $why); });
        return $ok ? true : $this->fail('database');
    }

    /**
     * Remove app logins and end their users' access, in one transaction: a login must never be
     * gone while its connections stay open, as nobody would be left to close them.
     *
     * @param string[] $queries what removes the logins (values already escaped)
     * @param string $users SELECT of the cs_user_id concerned
     * @return bool false: nothing was changed, the caller must report the failure
     */
    function sign_out(array $queries, $users, $why) {
        return $this->transaction(function () use ($queries, $users, $why) {
            // Before the queries, which may remove what the SELECT looks for
            $rows = $this->rows($users);
            if ($rows === false) {
                return false;
            }
            foreach ($queries as $query) {
                if (!$this->sql->execute_query($query)) {
                    return false;
                }
            }
            return $this->end_access($this->ids(array_column($rows, 'cs_user_id')), $why);
        }) ? true : $this->fail('database');
    }

    /** Inside a transaction. $ids NULL: everyone */
    private function end_access($ids, $why, $seconds_ago = 0) {
        $this->revoked = 0;
        if ($ids !== NULL && count($ids) == 0) {
            return true;
        }
        $who = $ids === NULL ? '' : sprintf(' AND cs_user_id IN (%s)', implode(',', $ids));
        $before = $since = '';
        if ($seconds_ago > 0) {
            $before = sprintf(' AND created_at + %d <= UNIX_TIMESTAMP()', $seconds_ago);
            // A code made before the sign-out can become a connection after it: the code's time counts
            $since = " AND (created_at + $seconds_ago <= UNIX_TIMESTAMP() OR pairing_id IN (SELECT pairing_id FROM mcp_pairings WHERE 1 = 1$who$before))";
        }
        // Pairings first: the MCP service turns an allowed one into a connection while holding its lock
        $n = $this->change("UPDATE mcp_pairings SET pairing_state = 'refused' WHERE pairing_state IN ('waiting', 'typed', 'allowed')$who$before");
        if ($n === false) {
            // Not created yet (first request after a deploy): there is nothing to end. The four tables
            // are created together, so without this one there is no mcp_connections either
            return $this->errno == self::NO_SUCH_TABLE;
        }
        $n = $this->change("UPDATE mcp_connections SET revoked_at = UNIX_TIMESTAMP(), revoked_why = ? WHERE revoked_at IS NULL$who$since", 's', $why);
        if ($n === false) {
            return false;
        }
        $this->revoked = $n;
        if ($n > 0) {
            error_log(sprintf('mcp: %d connection(s) ended (%s)', $n, $why));
        }
        return true;
    }

    // =========================================================================
    // Daily cleanup
    // =========================================================================

    /**
     * Pairings, sign-ins and access tokens a day after they expire; connections 90 days after
     * they ended, with all their tokens. Used codes and refresh tokens stay as long as their
     * connection: they're how a stolen one is noticed.
     * @return array|false rows deleted (or to delete) per table
     */
    function cleanup($execute) {
        // One time for every step: a connection must not go without its tokens
        $now = $this->row('SELECT UNIX_TIMESTAMP() AS now');
        if (!$now) {
            return $this->fail('database');
        }
        $day = intval($now['now']) - self::DAY;
        $ended = intval($now['now']) - self::ENDED_DAYS * self::DAY;
        $old = "SELECT connection_id FROM mcp_connections WHERE revoked_at < $ended OR expires_at < $ended";
        $steps = [
            'mcp_pairings' => ["FROM mcp_pairings WHERE expires_at < $day"],
            'mcp_logins' => ["FROM mcp_logins WHERE expires_at < $day"],
            // Tokens before their connection
            'mcp_tokens' => ["FROM mcp_tokens WHERE kind = 'access' AND expires_at < $day",
                             "FROM mcp_tokens WHERE connection_id IN ($old)"],
            'mcp_connections' => ["FROM mcp_connections WHERE revoked_at < $ended OR expires_at < $ended"],
        ];
        $counts = [];
        foreach ($steps as $table => $queries) {
            $counts[$table] = 0;
            foreach ($queries as $query) {
                if ($execute) {
                    $n = $this->change("DELETE $query");
                } else {
                    $row = $this->row("SELECT COUNT(*) AS n $query");
                    $n = $row ? intval($row['n']) : false;
                }
                if ($n === false) {
                    return $this->fail('database');
                }
                $counts[$table] += $n;
            }
        }
        return $counts;
    }

    // =========================================================================
    // Database: prepared statements only, nothing goes through the verbose query log
    // =========================================================================

    private function ids(array $cs_user_ids) {
        return array_values(array_unique(array_filter(array_map('intval', $cs_user_ids), function ($id) { return $id > 0; })));
    }

    private function fail($why) {
        $this->last_error = $why;
        return false;
    }

    /** $body returns true to commit, anything else rolls back */
    private function transaction(callable $body) {
        $conn = $this->sql->connection;
        if (!$conn->begin_transaction()) {
            return false;
        }
        $ok = false;
        try {
            $ok = $body() === true && $conn->commit();
        } finally {
            if (!$ok) {
                $conn->rollback();
            }
        }
        return $ok;
    }

    private function statement($query, $types, $values) {
        $this->errno = 0;
        $stmt = $this->sql->connection->prepare($query);
        if ($stmt && $types !== '') {
            $stmt->bind_param($types, ...$values);
        }
        if ($stmt && $stmt->execute()) {
            return $stmt;
        }
        // The number only: the message of a duplicate key has the value
        $this->errno = $stmt ? $stmt->errno : $this->sql->connection->errno;
        error_log(sprintf('mcp: database error %d', $this->errno));
        return false;
    }

    /** @return int|false affected rows */
    private function change($query, $types = '', ...$values) {
        $stmt = $this->statement($query, $types, $values);
        return $stmt ? $stmt->affected_rows : false;
    }

    /** @return array|false */
    private function rows($query, $types = '', ...$values) {
        $stmt = $this->statement($query, $types, $values);
        $res = $stmt ? $stmt->get_result() : false;
        return $res ? $res->fetch_all(MYSQLI_ASSOC) : false;
    }

    /** @return array|null|false NULL: no row */
    private function row($query, $types = '', ...$values) {
        $rows = $this->rows($query, $types, ...$values);
        return $rows === false ? false : ($rows[0] ?? NULL);
    }
}
