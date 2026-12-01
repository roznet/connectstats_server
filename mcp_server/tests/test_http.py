"""The HTTP transport end to end: Bearer dev token required, and it decides the user."""

import json
import socket
import threading
import time

import httpx2
import pytest
import uvicorn
from mcp import Client
from mcp.client.streamable_http import streamable_http_client
from mcp.server.auth.settings import AuthSettings
from mcp.server.transport_security import TransportSecuritySettings

from connectstats_mcp.auth import DevTokenVerifier, new_token, parse_token_config
from connectstats_mcp.server import build_server

pytestmark = pytest.mark.anyio


@pytest.fixture
def anyio_backend():
    return "asyncio"


@pytest.fixture
def http_server(store):
    token1, hash1 = new_token()
    token2, hash2 = new_token()
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        port = s.getsockname()[1]
    url = f"http://127.0.0.1:{port}"
    server = build_server(
        store,
        token_verifier=DevTokenVerifier(parse_token_config(f"{hash1}:1,{hash2}:2")),
        auth=AuthSettings(issuer_url=url, resource_server_url=f"{url}/mcp", required_scopes=["activities:read"],
                          validate_token_resource=False),
    )
    app = server.streamable_http_app(
        stateless_http=True, json_response=True, host="127.0.0.1",
        transport_security=TransportSecuritySettings(allowed_hosts=["127.0.0.1:*"], allowed_origins=[]))
    uv = uvicorn.Server(uvicorn.Config(app, host="127.0.0.1", port=port, log_level="warning"))
    thread = threading.Thread(target=uv.run, daemon=True)
    thread.start()
    for _ in range(100):
        if uv.started:
            break
        time.sleep(0.05)
    yield url, token1, token2
    uv.should_exit = True
    thread.join(timeout=5)


async def overview(url, token):
    async with httpx2.AsyncClient(headers={"Authorization": f"Bearer {token}"}) as http:
        async with Client(streamable_http_client(f"{url}/mcp", http_client=http)) as client:
            result = await client.call_tool("get_data_overview", {})
    return json.loads(result.content[0].text)


async def test_no_token_or_wrong_token_is_401(http_server):
    url, _, _ = http_server
    body = {"jsonrpc": "2.0", "id": 1, "method": "tools/list", "params": {}}
    async with httpx2.AsyncClient() as http:
        r = await http.post(f"{url}/mcp", json=body)
        assert r.status_code == 401
        r = await http.post(f"{url}/mcp", json=body, headers={"Authorization": "Bearer csmcp_wrong"})
        assert r.status_code == 401


async def test_token_decides_the_user(http_server):
    url, token1, token2 = http_server
    assert (await overview(url, token1))["activities"] == 24
    assert (await overview(url, token2))["activities"] == 1


def test_token_config_is_strict():
    with pytest.raises(ValueError):
        parse_token_config("abc:1")
    with pytest.raises(ValueError):
        parse_token_config("0" * 64 + ":x")
    assert parse_token_config(" " + "A" * 64 + ":7 ,") == {"a" * 64: 7}
