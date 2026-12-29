#!/bin/bash
# Status canary for the live API (run twice a day through cronjob). Exits non-zero
# with the details on stdout when something is wrong, so healthchecks alerts.
#
#   1. status/cache.php (run here, it isn't public) must answer with "status": 1 (cache processing healthy)
#   2. smoke_test.php with the synthetic account (health endpoint, signed validateuser,
#      search, file and json, unsigned and wrong-token requests rejected): the whole
#      request path, TLS, auth, both databases, the queue. Until 2026-11-29 this was a
#      signed search as the owner's token 1.
#   3. no user who deleted their account in the app is still waiting for it, which also tells that
#      the job isn't in the crontab (api/connectstats/delete_requested.php).
#   4. with CHECK_MCP_URL, the public MCP service answers and has written no alert.
#
# Goes through the public URL on purpose (DNS, TLS, Caddy), not the container.
set -u

base="${CHECK_BASE_URL:-https://connectstats.app/prod}"
code_dir="${CHECK_CODE_DIR:-/var/www/html/prod}"
problems=0

status=$(cd "${code_dir}/api/status" && timeout 60 php cache.php 2>&1)
if [ "$(jq -r '.status' <<<"$status" 2>/dev/null)" != "1" ]; then
    echo "Issues with api/status/cache.php"
    jq . <<<"$status" 2>/dev/null || echo "$status"
    problems=1
fi

if ! (cd "${code_dir}/api/connectstats" && timeout 90 php smoke_test.php --base="$base"); then
    problems=1
fi

if ! (cd "${code_dir}/api/connectstats" && timeout 60 php delete_requested.php --check); then
    problems=1
fi

# The public MCP service (docker-compose.mcp-public.yml; not set: there is none). Without a token it
# must refuse, and its log must have no ALERT in the last 24 hours (mcp_server/connectstats_mcp/audit.py).
if [ -n "${CHECK_MCP_URL:-}" ]; then
    code=$(curl -s -o /dev/null -m 20 -w '%{http_code}' -X POST -H 'Content-Type: application/json' \
        -H 'Accept: application/json, text/event-stream' -d '{}' "${CHECK_MCP_URL}/mcp")
    if [ "$code" != "401" ]; then
        echo "MCP service: expected 401 without a token, got ${code} (503: switched off or down)"
        problems=1
    fi
    log_dir="${MCP_LOG_DIR:-/var/www/mcp-log}"
    if [ ! -r "${log_dir}/mcp.log" ]; then
        echo "MCP service: no log in ${log_dir}"
        problems=1
    else
        since=$(date -u -d '24 hours ago' '+%F %T')
        alerts=$(cat "${log_dir}"/mcp.log* | awk -v since="$since" '$0 >= since && / ALERT /' | sort | tail -n 10)
        if [ -n "$alerts" ]; then
            echo "MCP service: alerts of the last 24 hours (designs/mcp-auth.md, \"Alerts\")"
            echo "$alerts"
            problems=1
        fi
    fi
fi

[ "$problems" -eq 0 ] && echo "status OK"
exit "$problems"
