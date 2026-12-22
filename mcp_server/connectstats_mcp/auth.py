"""Fixed dev tokens: the ConnectStats user (`cs_user_id`) behind a request, on this computer only.

A list of tokens, each mapped to one `cs_user_id`. Only the
SHA-256 of each token is configured (like `tokens.server_token_hash` for the app), so the
config never holds a usable token. Make one with `python -m connectstats_mcp token <cs_user_id>`.

    CS_MCP_TOKENS="<sha256 hex>:<cs_user_id>,<sha256 hex>:<cs_user_id>"

Everything else signs in with OAuth (oauth.py, designs/mcp-auth.md). Garmin tokens and the app's
server_token are never accepted here: an MCP token is its own credential, and revoking it
doesn't log the app out.
"""

from __future__ import annotations

import hashlib
import hmac
import secrets
from urllib.parse import urlsplit

from mcp.server.auth.provider import AccessToken

# What a connection may be given: McpPairing::SCOPES
ACTIVITIES, HEALTH = "activities:read", "health:read"
SCOPES = (ACTIVITIES, HEALTH)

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


def parse_users(value: str | None) -> frozenset[int]:
    """`CS_MCP_ALLOWED_USERS`: cs_user_id, comma-separated. Empty: nobody. A typo raises."""
    entries = [e.strip() for e in (value or "").split(",") if e.strip()]
    if any(not (e.isascii() and e.isdigit()) or int(e) == 0 for e in entries):
        raise ValueError("CS_MCP_ALLOWED_USERS must be cs_user_id numbers, comma-separated")
    return frozenset(int(e) for e in entries)


LOCAL_HOSTS = {"localhost", "127.0.0.1", "::1"}


def require_local(public_url: str, allowed_hosts: list[str]) -> None:
    """Dev tokens never expire, so they are for this computer only: refuse to serve them under
    any other name. The public address will take OAuth only (designs/mcp-auth.md)."""
    names = [public_url, *(f"//{h.removesuffix(':*')}" for h in allowed_hosts)]
    for name in names:
        if urlsplit(name).hostname not in LOCAL_HOSTS:
            raise ValueError(f"dev tokens are for localhost only, not {name.removeprefix('//')} "
                             "(CS_MCP_PUBLIC_URL, CS_MCP_ALLOWED_HOSTS)")


class DevTokenVerifier:
    """`resource` is the MCP address the tokens are for: the SDK refuses them anywhere else."""

    def __init__(self, tokens: dict[str, int], resource: str):
        self._tokens, self._resource = tokens, resource

    async def verify_token(self, token: str) -> AccessToken | None:
        digest = hash_token(token)
        for known, cs_user_id in self._tokens.items():
            if hmac.compare_digest(known, digest):
                return AccessToken(token=token, client_id=CLIENT_ID, scopes=list(SCOPES), subject=str(cs_user_id),
                                   resource=self._resource)
        return None
