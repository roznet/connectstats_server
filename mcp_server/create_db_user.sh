#!/bin/bash
# Creates (or updates) the MCP service's MySQL users, each with the least it needs
# (designs/mcp-auth.md, "Tables"). Neither can read tokens, garmin_oauth2, users or any credential.
#   connectstats_mcp       the tools: SELECT on the columns they read
#   connectstats_mcp_auth  the sign-in: the mcp_* tables, column by column, and when the app was
#                          last used and whether the FIT history is ready. Only created when CS_MCP_AUTH_DB_PASSWORD is given
#
# Run it in the db container, once the server has created its tables:
#   docker compose exec -T -e CS_MCP_DB_PASSWORD -e CS_MCP_AUTH_DB_PASSWORD -e CS_MCP_DB_NAME db bash < mcp_server/create_db_user.sh
#
# Both users are dropped and made again: the running service gets errors for a moment. Update the
# service in the same step, as an older version may read a column that isn't granted any more.
#
# Env: MYSQL_ROOT_PASSWORD (set in the db container), CS_MCP_DB_PASSWORD (required),
#      CS_MCP_AUTH_DB_PASSWORD, CS_MCP_DB_USER, CS_MCP_AUTH_DB_USER, CS_MCP_DB_NAME (first of CS_DATABASES).
set -euo pipefail

user="${CS_MCP_DB_USER:-connectstats_mcp}"
auth_user="${CS_MCP_AUTH_DB_USER:-connectstats_mcp_auth}"
db="${CS_MCP_DB_NAME:-${CS_DATABASES%% *}}"
: "${CS_MCP_DB_PASSWORD:?set CS_MCP_DB_PASSWORD}"
: "${db:?set CS_MCP_DB_NAME}"
for password in "${CS_MCP_DB_PASSWORD}" "${CS_MCP_AUTH_DB_PASSWORD:-}"; do
    case "${password}" in
        *[!A-Za-z0-9_-]*) echo "passwords: letters, digits, _ and - only (e.g. openssl rand -hex 24)" >&2; exit 1;;
    esac
done
if [ "${user}" = "${auth_user}" ] || [ "${CS_MCP_DB_PASSWORD}" = "${CS_MCP_AUTH_DB_PASSWORD:-}" ]; then
    echo "the two users need different names and passwords: each must be useless as the other" >&2
    exit 1
fi

# create <user> <password>: dropped and made again, so nothing granted earlier is left.
# A few connections are plenty for one query at a time, and the app must never run out of them.
create() {
    sql+="DROP USER IF EXISTS '$1'@'%';"
    sql+="CREATE USER '$1'@'%' IDENTIFIED BY '$2' WITH MAX_USER_CONNECTIONS 10;"
}
grant() { sql+="GRANT $1 ON \`${db}\`.\`$2\` TO '$3'@'%';"; }

sql=""
create "${user}" "${CS_MCP_DB_PASSWORD}"
grant "SELECT (activity_id, cs_user_id, file_id, parent_activity_id, startTimeInSeconds, summaryId, json)" activities "${user}"
grant "SELECT (file_id, cs_user_id, json)" fitsession "${user}"
grant "SELECT (file_id, session_index, cs_user_id, hr_zones)" activity_metrics "${user}"
if [ -n "${CS_MCP_AUTH_DB_PASSWORD:-}" ]; then
    create "${auth_user}" "${CS_MCP_AUTH_DB_PASSWORD}"
    # It can't create a pairing, nor change whose it is or what it gives. No DELETE: the daily
    # cleanup is the server's (api/connectstats/mcp_pair.php)
    grant "SELECT, UPDATE (pairing_state, login_id, typed_at, expires_at)" mcp_pairings "${auth_user}"
    grant "SELECT, INSERT, UPDATE (step, wrong_codes, expires_at)" mcp_logins "${auth_user}"
    grant "SELECT, INSERT, UPDATE (last_used_at, revoked_at, revoked_why)" mcp_connections "${auth_user}"
    grant "SELECT, INSERT, UPDATE (used_at)" mcp_tokens "${auth_user}"
    grant "SELECT (cs_user_id, last_ts)" users_usage "${auth_user}"
    grant "SELECT (cs_user_id, history_state)" mcp_history "${auth_user}"
fi

mysql -uroot ${MYSQL_ROOT_PASSWORD:+-p"${MYSQL_ROOT_PASSWORD}"} <<< "${sql}"
echo "MCP user ${user}: the columns the tools read in ${db}.activities, fitsession and activity_metrics"
if [ -n "${CS_MCP_AUTH_DB_PASSWORD:-}" ]; then
    echo "MCP user ${auth_user}: the sign-in tables of ${db}, users_usage (cs_user_id, last_ts) and mcp_history"
fi
