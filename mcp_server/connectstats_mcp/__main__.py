"""ConnectStats MCP server.

    python -m connectstats_mcp stdio --cs-user-id 42     # Claude Code, local process, one user
    python -m connectstats_mcp stdio --demo              # sample data, no database
    python -m connectstats_mcp http                      # Streamable HTTP on :8090, OAuth or dev tokens
    python -m connectstats_mcp token 42                  # new dev token for cs_user_id 42

Database (read-only user, see mcp_server/README.md), from the environment:
    CS_MCP_DB_HOST (db)  CS_MCP_DB_PORT (3306)  CS_MCP_DB_USER  CS_MCP_DB_PASSWORD  CS_MCP_DB_NAME
The service that reads FIT files (docker/fit-reader/), for laps, splits and sets. Without the secret they aren't available:
    CS_FIT_READER_SECRET  shared with it   CS_FIT_READER_URL (http://fit-reader:8091)
HTTP:
    CS_MCP_LOG_DIR        folder of the log files, kept 90 days (audit.py). Empty: only the standard output
    CS_MCP_PUBLIC_URL     base URL clients use (http://localhost:8090). https, except on localhost
  with OAuth (designs/mcp-auth.md), chosen by the presence of its database password:
    CS_MCP_AUTH_DB_PASSWORD   of the MySQL user of the sign-in tables. CS_MCP_AUTH_DB_USER (connectstats_mcp_auth)
    CS_MCP_ALLOWED_USERS      cs_user_id that may connect, comma-separated. Empty: nobody
    CS_MCP_TRUSTED_PROXIES    addresses or networks whose X-Forwarded-For is believed. Empty: none
  or with fixed dev tokens, on localhost only, never both:
    CS_MCP_TOKENS         '<sha256>:<cs_user_id>,...' (from the `token` command)
    CS_MCP_ALLOWED_HOSTS  Host headers accepted (localhost:*,127.0.0.1:*), localhost only
"""

from __future__ import annotations

import argparse
import json
import logging
import os
import sys
from pathlib import Path

from .audit import start_logging
from .auth import SCOPES, DevTokenVerifier, new_token, parse_token_config, parse_users, require_local
from .auth_db import MySQLAuthDatabase
from .data import ActivityStore
from .db import Database, MySQLDatabase, SQLiteDatabase
from .fit_reader import FitReader
from .limits import RateLimiter, parse_networks
from .oauth_store import AuthStore
from .server import build_server

# The server's integration-test sample (setup/), or a copy in the Docker image
SAMPLE = Path(os.environ.get("CS_MCP_DEMO_FILE")
              or Path(__file__).resolve().parents[2] / "setup" / "sample-backfill-activities.json")


MAX_BODY = 256 * 1024  # a tool call is a few hundred bytes


def mysql_from_env() -> MySQLDatabase:
    missing = [k for k in ("CS_MCP_DB_USER", "CS_MCP_DB_PASSWORD", "CS_MCP_DB_NAME") if not os.environ.get(k)]
    if missing:
        sys.exit(f"Missing {', '.join(missing)} (database settings, see mcp_server/README.md)")
    return MySQLDatabase(
        host=os.environ.get("CS_MCP_DB_HOST", "db"),
        port=int(os.environ.get("CS_MCP_DB_PORT", "3306")),
        user=os.environ["CS_MCP_DB_USER"],
        password=os.environ["CS_MCP_DB_PASSWORD"],
        database=os.environ["CS_MCP_DB_NAME"],
    )


def reader_from_env() -> FitReader | None:
    secret = os.environ.get("CS_FIT_READER_SECRET")
    if not secret:
        logging.getLogger("connectstats_mcp.audit").warning("CS_FIT_READER_SECRET isn't set: no laps, splits or sets")
        return None
    return FitReader(os.environ.get("CS_FIT_READER_URL") or "http://fit-reader:8091", secret)


def demo_db(cs_user_id: int = 1) -> SQLiteDatabase:
    """The 24 activities the server's integration test uses, for one user."""
    db = SQLiteDatabase()
    db.create_schema()
    acts = json.loads(SAMPLE.read_text())["activities"]
    ids = {}
    for a in acts:
        ids[a["summaryId"]] = db.execute(
            "INSERT INTO activities (cs_user_id, json, startTimeInSeconds, summaryId, userId) VALUES (%s, %s, %s, %s, %s)",
            [cs_user_id, json.dumps(a), a["startTimeInSeconds"], a["summaryId"], a["userId"]])
    for a in acts:
        if a.get("parentSummaryId") in ids:
            db.execute("UPDATE activities SET parent_activity_id = %s WHERE activity_id = %s",
                       [ids[a["parentSummaryId"]], ids[a["summaryId"]]])
    return db


def main(argv: list[str] | None = None) -> None:
    parser = argparse.ArgumentParser(prog="connectstats_mcp", description=__doc__,
                                     formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = parser.add_subparsers(dest="command", required=True)
    p_stdio = sub.add_parser("stdio", help="serve one user over stdio (Claude Code)")
    p_stdio.add_argument("--cs-user-id", type=int, default=int(os.environ.get("CS_MCP_CS_USER_ID", "0")) or None)
    p_stdio.add_argument("--demo", action="store_true", help="sample activities in memory, no database")
    p_http = sub.add_parser("http", help="serve over Streamable HTTP, with OAuth or dev tokens")
    p_http.add_argument("--host", default=os.environ.get("CS_MCP_HOST", "0.0.0.0"))
    p_http.add_argument("--port", type=int, default=int(os.environ.get("CS_MCP_PORT", "8090")))
    p_token = sub.add_parser("token", help="create a dev token for a cs_user_id")
    p_token.add_argument("cs_user_id", type=int)
    args = parser.parse_args(argv)

    if args.command == "token":
        token, digest = new_token()
        print(f"token (give to the MCP client, shown once): {token}")
        print(f"add to CS_MCP_TOKENS:                       {digest}:{args.cs_user_id}")
        return

    if args.command == "stdio":
        if args.demo:
            db: Database = demo_db()
            user, reader = 1, None
        else:
            if not args.cs_user_id:
                sys.exit("stdio needs --cs-user-id (or CS_MCP_CS_USER_ID), or --demo")
            db, user, reader = mysql_from_env(), args.cs_user_id, reader_from_env()
        build_server(ActivityStore(db), current_user=lambda: user, fit_reader=reader).run("stdio")
        return

    serve_http(args.host, args.port)


def oauth_app(activities: ActivityStore, auth: AuthStore, public_url: str, trusted_proxies: str | None = None,
              limiter: RateLimiter | None = None, fit_reader: FitReader | None = None):
    """The public service: the MCP endpoint, the sign-in, and the guard around both."""
    from mcp.server.auth.routes import create_protected_resource_routes
    from mcp.server.auth.settings import AuthSettings
    from mcp.server.transport_security import TransportSecuritySettings

    from pydantic import AnyHttpUrl

    from .oauth import Guard, OAuthService, OAuthTokenVerifier

    service = OAuthService(auth, public_url, parse_networks(trusted_proxies), limiter)
    # No scope required of every token: a connection has the ones its user chose, and each tool checks its own
    server = build_server(
        activities, fit_reader=fit_reader, token_verifier=OAuthTokenVerifier(auth),
        auth=AuthSettings(issuer_url=service.issuer, resource_server_url=service.resource,
                          required_scopes=[], validate_token_resource=True))
    app = server.streamable_http_app(
        stateless_http=True, json_response=True, host="0.0.0.0", max_request_body_size=MAX_BODY,
        transport_security=TransportSecuritySettings(enable_dns_rebinding_protection=True, allowed_hosts=[service.host],
                                                     allowed_origins=[]))
    # Before the SDK's own, which announces the required scopes, now none: a client asks for what it reads here
    app.router.routes[:0] = create_protected_resource_routes(
        AnyHttpUrl(service.resource), [AnyHttpUrl(service.issuer)], scopes_supported=list(SCOPES))
    app.router.routes.extend(service.routes())
    app.router.routes.append(health_route())
    return Guard(app, service)


def health_route():
    from starlette.responses import JSONResponse
    from starlette.routing import Route

    async def health(_: object) -> JSONResponse:
        return JSONResponse({"status": "ok"})

    return Route("/health", health, methods=["GET"])


def dev_token_app(activities: ActivityStore, tokens: dict[str, int], public_url: str, hosts: list[str],
                  fit_reader: FitReader | None = None):
    from mcp.server.auth.settings import AuthSettings
    from mcp.server.transport_security import TransportSecuritySettings

    server = build_server(
        activities, fit_reader=fit_reader, token_verifier=DevTokenVerifier(tokens, f"{public_url}/mcp"),
        auth=AuthSettings(issuer_url=public_url, resource_server_url=f"{public_url}/mcp",
                          required_scopes=[], validate_token_resource=True))
    app = server.streamable_http_app(
        stateless_http=True, json_response=True, host="0.0.0.0", max_request_body_size=MAX_BODY,
        transport_security=TransportSecuritySettings(enable_dns_rebinding_protection=True, allowed_hosts=hosts,
                                                     allowed_origins=[]))
    app.router.routes.append(health_route())
    return app


def serve_http(host: str, port: int) -> None:
    public_url = os.environ.get("CS_MCP_PUBLIC_URL") or f"http://localhost:{port}"
    auth_password, token_config = os.environ.get("CS_MCP_AUTH_DB_PASSWORD"), os.environ.get("CS_MCP_TOKENS")
    if auth_password and token_config:
        sys.exit("Refusing to start: CS_MCP_TOKENS never expire and can't be served along with OAuth. Remove one")
    try:
        start_logging(os.environ.get("CS_MCP_LOG_DIR"))
        if auth_password:
            read = mysql_from_env()
            auth_db = MySQLAuthDatabase(
                host=os.environ.get("CS_MCP_DB_HOST", "db"), port=int(os.environ.get("CS_MCP_DB_PORT", "3306")),
                user=os.environ.get("CS_MCP_AUTH_DB_USER") or "connectstats_mcp_auth", password=auth_password,
                database=os.environ["CS_MCP_DB_NAME"])
            users = parse_users(os.environ.get("CS_MCP_ALLOWED_USERS"))
            app = oauth_app(ActivityStore(read), AuthStore(auth_db, users, f"{public_url}/mcp"), public_url,
                            os.environ.get("CS_MCP_TRUSTED_PROXIES"), fit_reader=reader_from_env())
            logging.getLogger("connectstats_mcp.audit").info("OAuth at %s for %d user(s)", public_url, len(users))
        elif token_config:
            hosts = [h.strip() for h in (os.environ.get("CS_MCP_ALLOWED_HOSTS") or "localhost:*,127.0.0.1:*").split(",") if h.strip()]
            require_local(public_url, hosts)
            app = dev_token_app(ActivityStore(mysql_from_env()), parse_token_config(token_config), public_url.rstrip("/"), hosts,
                                reader_from_env())
        else:
            sys.exit("No way to sign in: set CS_MCP_AUTH_DB_PASSWORD (OAuth), or CS_MCP_TOKENS (localhost only, "
                     "`python -m connectstats_mcp token <cs_user_id>`)")
    except ValueError as e:
        sys.exit(f"Refusing to start: {e}")

    import uvicorn

    # No access log: it would write the query of /authorize and, on the client's side, codes.
    # proxy_headers off: uvicorn would believe X-Forwarded-For by its own rules (limits.py has ours).
    uvicorn.run(app, host=host, port=port, access_log=False, proxy_headers=False, server_header=False,
                limit_concurrency=60, timeout_keep_alive=15, log_config=None)


if __name__ == "__main__":
    main()
