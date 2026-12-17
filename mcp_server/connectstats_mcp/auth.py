"""Who is asking: the ConnectStats user (`cs_user_id`) behind a request.

Proof of concept: a fixed list of dev tokens, each mapped to one `cs_user_id`. Only the
SHA-256 of each token is configured (like `tokens.server_token_hash` for the app), so the
config never holds a usable token. Make one with `python -m connectstats_mcp token <cs_user_id>`.

    CS_MCP_TOKENS="<sha256 hex>:<cs_user_id>,<sha256 hex>:<cs_user_id>"

This is the "fixed dev token for Claude Code" step of designs/health-mcp.md. claude.ai
connectors need OAuth 2.1 with our own authorization server (a later step), which will
replace this verifier and issue short-lived, read-only tokens. Garmin tokens and the app's
server_token are never accepted here: an MCP token is its own credential, and revoking it
doesn't log the app out.
"""

from __future__ import annotations

import hashlib
import hmac
import secrets

from mcp.server.auth.provider import AccessToken

SCOPE = "activities:read"
CLIENT_ID = "connectstats-dev-token"


def hash_token(token: str) -> str:
    return hashlib.sha256(token.encode()).hexdigest()


def new_token() -> tuple[str, str]:
    token = "csmcp_" + secrets.token_urlsafe(32)
    return token, hash_token(token)


def parse_token_config(value: str | None) -> dict[str, int]:
    """`hash:cs_user_id,...` -> {hash: cs_user_id}. Malformed entries raise, so a typo
    can't silently lock someone out or, worse, map to the wrong user."""
    out: dict[str, int] = {}
    for entry in (value or "").split(","):
        entry = entry.strip()
        if not entry:
            continue
        digest, _, user = entry.partition(":")
        digest = digest.strip().lower()
        if len(digest) != 64 or any(c not in "0123456789abcdef" for c in digest) or not user.strip().isdigit():
            raise ValueError("CS_MCP_TOKENS entries must be '<sha256 hex>:<cs_user_id>'")
        out[digest] = int(user)
    return out


class DevTokenVerifier:
    def __init__(self, tokens: dict[str, int]):
        self._tokens = tokens

    async def verify_token(self, token: str) -> AccessToken | None:
        digest = hash_token(token)
        for known, cs_user_id in self._tokens.items():
            if hmac.compare_digest(known, digest):
                return AccessToken(token=token, client_id=CLIENT_ID, scopes=[SCOPE], subject=str(cs_user_id))
        return None
