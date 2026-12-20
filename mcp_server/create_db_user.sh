#!/bin/bash
# Creates (or updates) the MCP service's read-only MySQL user: SELECT on the tables it reads,
# nothing else. No access to tokens, garmin_oauth2, users or any credential.
#
# Run it in the db container, once the server has created its tables:
#   docker compose exec -T -e CS_MCP_DB_PASSWORD=... db bash < mcp_server/create_db_user.sh
#
# Env: MYSQL_ROOT_PASSWORD (set in the db container), CS_MCP_DB_PASSWORD (required),
#      CS_MCP_DB_USER (connectstats_mcp), CS_MCP_DB_NAME (first of CS_DATABASES).
set -euo pipefail

user="${CS_MCP_DB_USER:-connectstats_mcp}"
db="${CS_MCP_DB_NAME:-${CS_DATABASES%% *}}"
: "${CS_MCP_DB_PASSWORD:?set CS_MCP_DB_PASSWORD}"
: "${db:?set CS_MCP_DB_NAME}"
case "${CS_MCP_DB_PASSWORD}" in
    *[!A-Za-z0-9_-]*) echo "CS_MCP_DB_PASSWORD: letters, digits, _ and - only (e.g. openssl rand -hex 24)" >&2; exit 1;;
esac

sql="CREATE USER IF NOT EXISTS '${user}'@'%' IDENTIFIED BY '${CS_MCP_DB_PASSWORD}';"
sql+="ALTER USER '${user}'@'%' IDENTIFIED BY '${CS_MCP_DB_PASSWORD}';"
for table in activities fitsession activity_metrics; do
    sql+="GRANT SELECT ON \`${db}\`.\`${table}\` TO '${user}'@'%';"
done
# A few connections are plenty for one query at a time, and the app must never run out of them
sql+="ALTER USER '${user}'@'%' WITH MAX_USER_CONNECTIONS 10;"
sql+="FLUSH PRIVILEGES;"

mysql -uroot ${MYSQL_ROOT_PASSWORD:+-p"${MYSQL_ROOT_PASSWORD}"} <<< "${sql}"
echo "MCP read-only user ${user}: SELECT on ${db}.activities, ${db}.fitsession, ${db}.activity_metrics"
