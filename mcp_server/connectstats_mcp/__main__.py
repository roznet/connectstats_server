"""ConnectStats MCP server.

    python -m connectstats_mcp stdio --cs-user-id 42     # Claude Code, local process, one user
    python -m connectstats_mcp stdio --demo              # sample data, no database
    python -m connectstats_mcp http                      # Streamable HTTP on :8090, Bearer dev tokens
    python -m connectstats_mcp token 42                  # new dev token for cs_user_id 42

Database (read-only user, see mcp_server/README.md), from the environment:
    CS_MCP_DB_HOST (db)  CS_MCP_DB_PORT (3306)  CS_MCP_DB_USER  CS_MCP_DB_PASSWORD  CS_MCP_DB_NAME
HTTP:
    CS_MCP_TOKENS         '<sha256>:<cs_user_id>,...' (from the `token` command)
    CS_MCP_PUBLIC_URL     base URL clients use (http://localhost:8090), localhost only
    CS_MCP_ALLOWED_HOSTS  Host headers accepted (localhost:*,127.0.0.1:*), localhost only
"""

from __future__ import annotations

import argparse
import json
import os
import sys
from pathlib import Path

from .auth import DevTokenVerifier, new_token, parse_token_config, require_local
from .data import ActivityStore
from .db import Database, MySQLDatabase, SQLiteDatabase
from .server import build_server

# The server's integration-test sample (setup/), or a copy in the Docker image
SAMPLE = Path(os.environ.get("CS_MCP_DEMO_FILE")
              or Path(__file__).resolve().parents[2] / "setup" / "sample-backfill-activities.json")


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
    p_http = sub.add_parser("http", help="serve over Streamable HTTP with Bearer dev tokens")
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
            user = 1
        else:
            if not args.cs_user_id:
                sys.exit("stdio needs --cs-user-id (or CS_MCP_CS_USER_ID), or --demo")
            db, user = mysql_from_env(), args.cs_user_id
        build_server(ActivityStore(db), current_user=lambda: user).run("stdio")
        return

    from mcp.server.auth.settings import AuthSettings
    from mcp.server.transport_security import TransportSecuritySettings
    from starlette.requests import Request
    from starlette.responses import JSONResponse

    tokens = parse_token_config(os.environ.get("CS_MCP_TOKENS"))
    if not tokens:
        sys.exit("CS_MCP_TOKENS is empty: create a token with `python -m connectstats_mcp token <cs_user_id>`")
    public_url = os.environ.get("CS_MCP_PUBLIC_URL", f"http://localhost:{args.port}").rstrip("/")
    hosts = [h.strip() for h in os.environ.get("CS_MCP_ALLOWED_HOSTS", "localhost:*,127.0.0.1:*").split(",") if h.strip()]
    try:
        require_local(public_url, hosts)
    except ValueError as e:
        sys.exit(f"Refusing to start: {e}")
    server = build_server(
        ActivityStore(mysql_from_env()),
        token_verifier=DevTokenVerifier(tokens, f"{public_url}/mcp"),
        auth=AuthSettings(issuer_url=public_url, resource_server_url=f"{public_url}/mcp",
                          required_scopes=["activities:read"], validate_token_resource=True),
    )

    @server.custom_route("/health", methods=["GET"])
    async def health(_: Request) -> JSONResponse:
        return JSONResponse({"status": "ok"})

    import anyio
    anyio.run(lambda: server.run_streamable_http_async(
        host=args.host, port=args.port, stateless_http=True, json_response=True,
        transport_security=TransportSecuritySettings(enable_dns_rebinding_protection=True, allowed_hosts=hosts,
                                                     allowed_origins=[]),
    ))


if __name__ == "__main__":
    main()
