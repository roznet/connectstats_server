#!/bin/bash
# Status canary for the live API (run twice a day through cronjob). Exits non-zero
# with the details on stdout when something is wrong, so healthchecks alerts.
#
#   1. status/cache.php (run here, it isn't public) must answer with "status": 1 (cache processing healthy)
#   2. smoke_test.php with the synthetic account (health endpoint, signed validateuser,
#      search, file and json, unsigned and wrong-token requests rejected): the whole
#      request path, TLS, auth, both databases, the queue. Until 2026-11-29 this was a
#      signed search as the owner's token 1.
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

[ "$problems" -eq 0 ] && echo "status OK"
exit "$problems"
