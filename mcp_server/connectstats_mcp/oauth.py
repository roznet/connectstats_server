"""OAuth over HTTP: metadata, /authorize, the pairing pages and /token (designs/mcp-auth.md).

Our own routes rather than the SDK's: its handlers can't refuse a missing `resource`, answer with
a page, send `iss`, accept any port on a loopback redirect or announce public clients. The SDK
still checks the bearer token of every call (`TokenVerifier`, its resource and its scope).

Closed by default: a fixed list of clients, no registration, nothing fetched, no CORS here.
"""

from __future__ import annotations

import hashlib
import hmac
import logging
import re
from collections.abc import Awaitable, Callable
from dataclasses import dataclass
from urllib.parse import parse_qsl, urlencode, urlsplit

import anyio
import anyio.to_thread
from mcp.server.auth.provider import AccessToken
from starlette.datastructures import Headers, MutableHeaders
from starlette.requests import Request
from starlette.responses import HTMLResponse, JSONResponse, RedirectResponse, Response
from starlette.routing import Route

from . import pages
from .audit import FAILURE, REFUSED
from .auth import HEALTH, LOCAL_HOSTS, SCOPES
from .auth_db import AuthUnavailable
from .limits import Network, RateLimiter, client_address
from .oauth_store import AuthStore

log = logging.getLogger("connectstats_mcp.audit")

MAX_FORM = 8 * 1024
BODY_TIME = 5  # seconds to send it: a caller that stops halfway must not keep its place
CHALLENGE = re.compile(r"[A-Za-z0-9_-]{43}")
VERIFIER = re.compile(r"[A-Za-z0-9._~-]{43,128}")
COOKIE = re.compile(r"[A-Za-z0-9_-]{43}")
STATE = re.compile(r"[\x20-\x7e]{1,2048}")

# --- clients


@dataclass(frozen=True)
class Client:
    client_id: str
    name: str
    redirects: tuple[str, ...]
    any_port: bool = False  # RFC 8252: only for a loopback address, on the user's own computer
    by_hand: bool = False  # its page shows the authorization code, and the user copies it into the client

    def accepts(self, redirect_uri: str) -> bool:
        if redirect_uri in self.redirects:
            return True
        if not self.any_port:
            return False
        m = re.fullmatch(r"(http://(?:localhost|127\.0\.0\.1)):([1-9][0-9]{0,4})(/[a-z]+)", redirect_uri, re.ASCII)
        return m is not None and int(m[2]) <= 65535 and m[1] + m[3] in self.redirects


# The clients that may connect. Adding one is a code change and a review (designs/mcp-auth.md)
CLIENTS = {c.client_id: c for c in (
    Client("https://claude.ai/oauth/mcp-oauth-client-metadata", "Claude", ("https://claude.ai/api/mcp/auth_callback",)),
    Client("https://claude.ai/oauth/claude-code-client-metadata", "Claude Code",
           ("http://localhost/callback", "http://127.0.0.1/callback"), any_port=True),
    # The easiest to abuse: whoever gets the user to send the code they see is connected. Hence `by_hand`
    Client("https://antigravity.google/oauth/client-metadata.json", "Google Antigravity",
           ("https://antigravity.google/oauth-callback",), by_hand=True),
)}
BY_HAND = frozenset(c.client_id for c in CLIENTS.values() if c.by_hand)


def browser_name(user_agent: str) -> str:
    """A name from a short list: what the user sees before allowing never holds text of the request."""
    ua = user_agent[:512]
    browser = next((name for mark, name in (("Edg", "Edge"), ("OPR/", "Opera"), ("Firefox/", "Firefox"), ("FxiOS/", "Firefox"),
                                            ("CriOS/", "Chrome"), ("Chrome/", "Chrome"), ("Safari/", "Safari")) if mark in ua), None)
    system = next((name for mark, name in (("iPhone", "an iPhone"), ("iPad", "an iPad"), ("Android", "Android"), ("Windows", "Windows"),
                                           ("Macintosh", "a Mac"), ("CrOS", "a Chromebook"), ("Linux", "Linux")) if mark in ua), None)
    return f"{browser} on {system}" if browser and system else "unknown browser"


# --- the address


def check_public_url(url: str) -> str:
    """The issuer: https://name, or http://localhost while developing. @return its host[:port]"""
    parts = urlsplit(url)
    if f"{parts.scheme}://{parts.netloc}" != url or not parts.hostname or "@" in parts.netloc:
        raise ValueError("CS_MCP_PUBLIC_URL must be scheme://host[:port], nothing else")
    if parts.scheme != "https" and not (parts.scheme == "http" and parts.hostname in LOCAL_HOSTS):
        raise ValueError("CS_MCP_PUBLIC_URL must be https, except on localhost")
    return parts.netloc


# --- requests


class BadRequest(Exception):
    pass


def single(pairs: list[tuple[str, str]]) -> dict[str, str]:
    """Parameters that come once: which of two values another program checks isn't ours to guess."""
    out: dict[str, str] = {}
    for key, value in pairs:
        if key in out:
            raise BadRequest(f"{key} is given twice")
        out[key] = value
    return out


async def form(request: Request) -> dict[str, str]:
    if request.headers.get("content-type", "").split(";")[0].strip().lower() != "application/x-www-form-urlencoded":
        raise BadRequest("the body must be application/x-www-form-urlencoded")
    body = b""
    try:
        with anyio.fail_after(BODY_TIME):
            async for chunk in request.stream():
                body += chunk
                if len(body) > MAX_FORM:
                    raise BadRequest("the body is too large")
    except TimeoutError:
        raise BadRequest("the body took too long") from None
    try:
        return single(parse_qsl(body.decode("ascii"), keep_blank_values=True, max_num_fields=20, errors="strict"))
    except ValueError:
        raise BadRequest("the body is malformed") from None


def page(html: str, status: int = 200, refresh: int | None = None) -> HTMLResponse:
    response = HTMLResponse(html, status, headers=pages.HEADERS)
    if refresh is not None:
        response.headers["Refresh"] = f"{refresh}; url=/pair"
    return response


def oauth_error(error: str, description: str, status: int = 400) -> JSONResponse:
    return JSONResponse({"error": error, "error_description": description}, status, headers={"Cache-Control": "no-store"})


class OAuthService:
    """The routes. `store` blocks on MySQL, so it always runs in a thread."""

    # (limit, seconds). Per address, then for everyone: codes are short, so guesses are counted overall
    SIGN_INS, ALL_SIGN_INS = (20, 600), (200, 600)
    CODES, ALL_WRONG_CODES = (15, 600), (100, 600)
    TOKENS = (60, 60)
    POLLS = (120, 60)
    BAD_TOKENS = (60, 60)
    # Everything together, before any work. claude.ai's users share its addresses: room for several
    REQUESTS, AT_ONCE = (600, 60), 20

    def __init__(self, store: AuthStore, public_url: str, proxies: tuple[Network, ...] = (),
                 limiter: RateLimiter | None = None):
        self.host = check_public_url(public_url)
        self.issuer, self.resource = public_url, f"{public_url}/mcp"
        self.store, self.proxies = store, proxies
        self.limiter = limiter or RateLimiter()
        # `__Host-`: only this host, only over HTTPS. Browsers refuse that name on plain http
        self.secure = public_url.startswith("https://")
        self.cookie = "__Host-csmcp_login" if self.secure else "csmcp_login_dev"

    def routes(self) -> list[Route]:
        return [
            Route("/.well-known/oauth-authorization-server", self.metadata, methods=["GET"]),
            Route("/authorize", self.authorize, methods=["GET"]),
            Route("/pair", self.pair_page, methods=["GET"]),
            Route("/pair", self.pair_code, methods=["POST"]),
            Route("/token", self.token, methods=["POST"]),
        ]

    def address(self, request: Request) -> str:
        return client_address(request.client.host if request.client else None,
                              request.headers.getlist("x-forwarded-for"), self.proxies)

    def within(self, name: str, key: str, limit: tuple[int, int]) -> bool:
        ok = self.limiter.hit(name, key, *limit)
        # Once per window: whoever sends thousands must not fill the disk with our own lines
        if not ok and self.limiter.hit(f"{name}, logged", key, 1, limit[1]):
            log.warning("limit reached: %s from %s", name, key, extra=REFUSED)
        return ok

    # --- metadata

    async def metadata(self, request: Request) -> Response:
        return JSONResponse({
            "issuer": self.issuer,
            "authorization_endpoint": f"{self.issuer}/authorize",
            "token_endpoint": f"{self.issuer}/token",
            "scopes_supported": list(SCOPES),
            "response_types_supported": ["code"],
            "response_modes_supported": ["query"],
            "grant_types_supported": ["authorization_code", "refresh_token"],
            "token_endpoint_auth_methods_supported": ["none"],
            "code_challenge_methods_supported": ["S256"],
            "client_id_metadata_document_supported": True,
            "authorization_response_iss_parameter_supported": True,
        })

    # --- the browser

    def back(self, redirect_uri: str, **params: str) -> RedirectResponse:
        """To the client. `redirect_uri` is one we checked, without a query (RFC 9207: with `iss`)."""
        return RedirectResponse(f"{redirect_uri}?{urlencode({**params, 'iss': self.issuer})}", 302,
                                headers={"Cache-Control": "no-store"})

    async def authorize(self, request: Request) -> Response:
        address = self.address(request)
        too_many = page(pages.message_page("Too many attempts", "Wait ten minutes, then connect again."), 429)
        if not self.within("sign-ins", address, self.SIGN_INS):
            return too_many

        def refuse(why: str) -> Response:
            log.warning("sign-in refused from %s: %s", address, why, extra=REFUSED)
            return page(pages.message_page("This can't be connected", "The request didn't come from an application "
                                           "ConnectStats knows. Nothing was shared."), 400)

        # A client or redirect that isn't ours: an answer here, never a redirect
        try:
            params = single(request.query_params.multi_items())
        except BadRequest:
            return refuse("repeated parameter")
        client = CLIENTS.get(params.get("client_id", ""))
        if client is None:
            return refuse("unknown client")
        redirect_uri = params.get("redirect_uri", "")
        if not client.accepts(redirect_uri):
            return refuse(f"redirect not registered for {client.name}")

        state = params.get("state", "")

        def error(code: str, description: str) -> Response:
            log.warning("sign-in refused from %s, %s: %s", address, client.name, description, extra=REFUSED)
            echo = {"state": state} if STATE.fullmatch(state) else {}
            return self.back(redirect_uri, error=code, error_description=description, **echo)

        if not STATE.fullmatch(state):
            return error("invalid_request", "state is required")
        if params.get("response_type") != "code":
            return error("unsupported_response_type", "response_type must be code")
        if params.get("resource") != self.resource:
            return error("invalid_target", "resource must be this server's")
        if params.get("code_challenge_method") != "S256" or not CHALLENGE.fullmatch(params.get("code_challenge", "")):
            return error("invalid_request", "PKCE with S256 is required")
        # Scopes we don't have are left out, and the token answer says what was given (RFC 6749, 3.3)
        asked = params["scope"].split() if params.get("scope") else list(SCOPES)
        scopes = [s for s in SCOPES if s in asked]
        if not scopes:
            return error("invalid_scope", "no such scope")
        # Only what gets this far counts for everyone, or refused requests could stop all sign-ins
        if not self.within("all sign-ins", "all", self.ALL_SIGN_INS):
            return too_many

        secret = await anyio.to_thread.run_sync(lambda: self.store.create_login(
            client_id=client.client_id, client_name=client.name, redirect_uri=redirect_uri, state=state,
            challenge=params["code_challenge"], scopes=scopes, browser=browser_name(request.headers.get("user-agent", ""))))
        # To an address without the request's parameters
        response = RedirectResponse("/pair", 303, headers={"Cache-Control": "no-store"})
        response.set_cookie(self.cookie, secret, path="/", secure=self.secure, httponly=True, samesite="lax")
        return response

    def secret(self, request: Request) -> str:
        """The browser's cookie, empty when there is none or it can't be ours."""
        value = request.cookies.get(self.cookie, "")
        return value if COOKIE.fullmatch(value) else ""

    @staticmethod
    def csrf(secret: str) -> str:
        """In the form, so that only a page we served to this browser can send a code."""
        return hashlib.sha256(b"csrf:" + secret.encode()).hexdigest()

    def _forget(self, response: Response) -> Response:
        response.delete_cookie(self.cookie, path="/", secure=self.secure, httponly=True, samesite="lax")
        return response

    def _over(self) -> Response:
        return self._forget(page(pages.message_page("This sign-in is over", "Go back to the application and connect again."), 400))

    def _code_page(self, login: dict, secret: str, wrong: bool = False) -> Response:
        return page(pages.code_page(login["client_name"], urlsplit(login["redirect_uri"]).hostname or "", self.csrf(secret),
                                    HEALTH in login["scopes"].split(), wrong, login["client_id"] in BY_HAND),
                    400 if wrong else 200)

    async def pair_page(self, request: Request) -> Response:
        if not self.within("polls", self.address(request), self.POLLS):
            return page(pages.message_page("Too many attempts", "Wait a minute, then connect again."), 429)
        secret = self.secret(request)
        if not secret:
            return self._over()
        step, login, code = await anyio.to_thread.run_sync(self.store.answer, secret, BY_HAND)
        if login is None or step == "ended":
            return self._over()
        if step == "open":
            return self._code_page(login, secret)
        if step == "wait":
            return page(pages.waiting_page(login["client_name"], login["client_id"] in BY_HAND), refresh=3)
        if step == "code" and code:
            return self._forget(self.back(login["redirect_uri"], code=code, state=login["oauth_state"]))
        return self._forget(self.back(login["redirect_uri"], error="access_denied", state=login["oauth_state"]))

    async def pair_code(self, request: Request) -> Response:
        address = self.address(request)
        # With `no-referrer`, browsers send `Origin: null` for our own form too: the cookie and the
        # CSRF token decide, these only refuse what is certainly from elsewhere
        if (request.headers.get("origin", "null") not in ("null", self.issuer)
                or request.headers.get("sec-fetch-site", "same-origin") != "same-origin"):
            log.warning("pairing code refused from %s: sent by another site", address, extra=REFUSED)
            return self._over()
        secret = self.secret(request)
        if not secret:
            return self._over()
        # Limits before the body: reading it is what a slow caller would abuse
        if (self.limiter.over("wrong codes", "all", self.ALL_WRONG_CODES[0])
                or not self.within("codes", address, self.CODES)):
            log.warning("pairing code not checked, too many: %s", address, extra=REFUSED)
            return page(pages.message_page("Too many attempts", "Wait ten minutes, then connect again."), 429)
        try:
            fields = await form(request)
        except BadRequest:
            return self._over()
        if not hmac.compare_digest(self.csrf(secret), fields.get("csrf", "").encode("ascii", "replace").decode()):
            log.warning("pairing code refused from %s: no sign-in in this browser", address, extra=REFUSED)
            return self._over()
        result = await anyio.to_thread.run_sync(self.store.type_code, secret, fields.get("code", ""))
        if result == "typed":
            # A page and not a redirect: `form-action` would also apply to where it leads
            login = await anyio.to_thread.run_sync(self.store.login, secret)
            return page(pages.waiting_page(login["client_name"], login["client_id"] in BY_HAND) if login
                        else pages.waiting_page(""), refresh=2)
        self.limiter.hit("wrong codes", "all", *self.ALL_WRONG_CODES)
        if result == "wrong":
            login = await anyio.to_thread.run_sync(self.store.login, secret)
            if login is not None:
                return self._code_page(login, secret, wrong=True)
        return self._over()

    # --- the client

    async def token(self, request: Request) -> Response:
        address = self.address(request)
        if not self.within("token requests", address, self.TOKENS):
            return oauth_error("temporarily_unavailable", "too many requests", 429)
        try:
            params = await form(request)
        except BadRequest as e:
            return oauth_error("invalid_request", str(e))
        client = CLIENTS.get(params.get("client_id", ""))
        if client is None:
            log.warning("token refused from %s: unknown client", address, extra=REFUSED)
            return oauth_error("invalid_client", "unknown client", 401)
        if params.get("resource") != self.resource:
            log.warning("token refused from %s: resource missing or not ours", address, extra=REFUSED)
            return oauth_error("invalid_target", "resource must be this server's")

        grant_type = params.get("grant_type")
        if grant_type == "authorization_code":
            verifier = params.get("code_verifier", "")
            if not VERIFIER.fullmatch(verifier):
                return oauth_error("invalid_request", "code_verifier is required")
            result = await anyio.to_thread.run_sync(lambda: self.store.exchange_code(
                client_id=client.client_id, code=params.get("code", ""), redirect_uri=params.get("redirect_uri", ""),
                verifier=verifier)) or "invalid_grant"
        elif grant_type == "refresh_token":
            scopes = params["scope"].split() if params.get("scope") else None
            result = await anyio.to_thread.run_sync(lambda: self.store.refresh(
                client_id=client.client_id, token=params.get("refresh_token", ""), scopes=scopes))
        else:
            return oauth_error("unsupported_grant_type", "authorization_code or refresh_token")

        if isinstance(result, str):
            log.warning("token refused from %s, %s: %s %s", address, client.name, grant_type, result, extra=REFUSED)
            # The same words for every reason: used, expired, unknown or ended
            return oauth_error(result, "connect again" if result == "invalid_grant" else "more than was allowed")
        return JSONResponse({"access_token": result.access_token, "token_type": "Bearer", "expires_in": result.expires_in,
                             "refresh_token": result.refresh_token, "scope": " ".join(result.scopes)},
                            headers={"Cache-Control": "no-store", "Pragma": "no-cache"})


class OAuthTokenVerifier:
    """For the SDK's bearer check, at every request. A database failure raises: `Guard` answers 503,
    as a 401 would make the client drop a good token."""

    def __init__(self, store: AuthStore):
        self._store = store

    async def verify_token(self, token: str) -> AccessToken | None:
        access = await anyio.to_thread.run_sync(self._store.check, token)
        if access is None:
            return None
        return AccessToken(token=token, client_id=access.client_id, scopes=list(access.scopes), subject=str(access.cs_user_id),
                           resource=access.resource, expires_at=access.expires_at,
                           claims={"connection_id": access.connection_id, "paused": access.paused,
                                   "history": access.history})


class Guard:
    """Around everything: the Host, headers, and errors that say nothing."""

    def __init__(self, app: Callable[..., Awaitable[None]], service: OAuthService):
        self.app, self.service = app, service
        self._running: dict[str, int] = {}  # per address. One event loop, so no lock

    async def __call__(self, scope, receive, send) -> None:
        if scope["type"] != "http":
            await self.app(scope, receive, send)
            return
        headers, service = Headers(scope=scope), self.service
        started = failed = False
        address = client_address((scope.get("client") or (None,))[0], headers.getlist("x-forwarded-for"), service.proxies)

        async def guarded_send(message) -> None:
            nonlocal started, failed
            # Starlette answers an exception with its own 500, then raises it again: ours instead, below
            failed = failed or message["type"] == "http.response.start" and message["status"] == 500
            if failed:
                return
            if message["type"] == "http.response.start":
                started = True
                out = MutableHeaders(scope=message)
                out["X-Content-Type-Options"] = "nosniff"
                out["Referrer-Policy"] = "no-referrer"
                if service.secure:
                    out["Strict-Transport-Security"] = "max-age=31536000"
                if message["status"] == 401 and scope["path"] == "/mcp" and headers.get("authorization"):
                    # Written down, not blocked: claude.ai's users share its addresses, so one of them with
                    # a dead token would stop the others. Guessing 32 random bytes isn't a risk
                    if service.limiter.over("bad tokens", address, service.BAD_TOKENS[0] - 1):
                        log.warning("many wrong tokens from %s", address, extra=REFUSED)
                    service.limiter.hit("bad tokens", address, *service.BAD_TOKENS)
            await send(message)

        async def answer(response: Response) -> None:
            nonlocal failed
            failed = False
            await response(scope, receive, guarded_send)

        # /health is asked by the container itself, under its own address
        if scope["path"] != "/health" and [h.lower() for h in headers.getlist("host")] != [service.host.lower()]:
            await answer(oauth_error("invalid_request", "unknown host", 421))
            return
        # /health too: only the container itself has the address it comes from
        if self._running.get(address, 0) >= service.AT_ONCE or not service.within("requests", address, service.REQUESTS):
            response = oauth_error("temporarily_unavailable", "too many requests", 429)
            response.headers["Retry-After"] = "30"
            await answer(response)
            return
        self._running[address] = self._running.get(address, 0) + 1
        try:
            await self.app(scope, receive, guarded_send)
        except Exception as e:
            if not isinstance(e, AuthUnavailable):
                # The type only: a message could hold what was sent
                log.error("unexpected error %s on %r", type(e).__name__, scope["path"], extra=FAILURE)
            if started:
                raise RuntimeError("answer interrupted") from None
            failed = True
        finally:
            self._running[address] -= 1
            if not self._running[address]:
                del self._running[address]
        if failed:
            await answer(oauth_error("temporarily_unavailable", "try again later", 503))
