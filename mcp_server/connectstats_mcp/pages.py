"""The pairing pages. No script, nothing from outside, everything escaped."""

from __future__ import annotations

import base64
import hashlib
from html import escape

STYLE = """
:root { color-scheme: light dark; }
body { font: 17px/1.5 system-ui, sans-serif; max-width: 26rem; margin: 12vh auto 0; padding: 0 1.25rem; }
h1 { font-size: 1.35rem; line-height: 1.3; }
label { display: block; font-weight: 600; margin-bottom: .4rem; }
input[type=text] { font: 600 1.6rem ui-monospace, monospace; letter-spacing: .08em; text-transform: uppercase;
  width: 100%; box-sizing: border-box; padding: .6rem .75rem; border: 1px solid #8888; border-radius: .5rem; }
button { font: inherit; font-weight: 600; margin-top: 1rem; width: 100%; padding: .7rem; border: 0;
  border-radius: .5rem; background: #0b63ce; color: #fff; }
.warning { border: 1px solid #c62828; border-radius: .5rem; padding: .6rem .75rem; }
.error { color: #c62828; font-weight: 600; } .note { opacity: .75; font-size: .95rem; }
"""
_STYLE_HASH = base64.b64encode(hashlib.sha256(STYLE.encode()).digest()).decode()

HEADERS = {
    "Content-Security-Policy": f"default-src 'none'; style-src 'sha256-{_STYLE_HASH}'; form-action 'self'; "
                               "frame-ancestors 'none'; base-uri 'none'",
    "X-Frame-Options": "DENY",
    "Cross-Origin-Opener-Policy": "same-origin",
    "Cache-Control": "no-store",
}


def _page(title: str, body: str) -> str:
    return (f'<!DOCTYPE html>\n<html lang="en"><head><meta charset="utf-8"><title>{escape(title)}</title>'
            '<meta name="viewport" content="width=device-width, initial-scale=1">'
            f"<style>{STYLE}</style></head><body><main><h1>{escape(title)}</h1>{body}</main></body></html>\n")


def _by_hand(client: str) -> str:
    """For a client whose code the user copies: someone else may have started the sign-in, to be sent that code."""
    return (f'<p class="warning"><strong>Did someone send you here? Stop, and close this page.</strong> At the end you get a code to '
            f"copy into {escape(client)}, on your own computer. Whoever has that code can read your data. Never send it to anyone, "
            "whatever the reason they give.</p>")


def code_page(client: str, returns_to: str, csrf: str, health: bool, wrong: bool = False, by_hand: bool = False) -> str:
    error = '<p class="error" role="alert">That code doesn\'t work. Check it, or create a new one.</p>' if wrong else ""
    asks_health = ", and your health data if you chose that in the app" if health else ""
    return _page(
        f"Connect {client} to ConnectStats",
        f"<p>{escape(client)} asks to read your ConnectStats activities{asks_health}. When you're done, this page returns to "
        f"<strong>{escape(returns_to)}</strong>.</p>{_by_hand(client) if by_hand else ''}{error}"
        f'<form method="post" action="/pair"><input type="hidden" name="csrf" value="{escape(csrf)}">'
        '<label for="code">Code from ConnectStats</label>'
        '<input type="text" id="code" name="code" required maxlength="12" autofocus autocomplete="off" '
        'autocapitalize="characters" spellcheck="false" placeholder="XXXX-XXXX">'
        "<button>Continue</button></form>"
        f'<p class="note">Only continue if you started this in {escape(client)} yourself, just now. '
        "Never give anyone the code, nor the address of the page you end on.</p>")


def waiting_page(client: str, by_hand: bool = False) -> str:
    return _page("Now allow it in ConnectStats",
                 f"<p>ConnectStats shows what is connecting. Allow it there, and this page returns to {escape(client)} "
                 f'by itself.</p>{_by_hand(client) if by_hand else ""}<p class="note">Nothing is shared until you do.</p>')


def message_page(title: str, text: str) -> str:
    return _page(title, f"<p>{escape(text)}</p>")
