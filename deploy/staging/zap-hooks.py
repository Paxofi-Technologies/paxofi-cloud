"""ZAP baseline hook: Cloudflare Access service-token headers (SEC-010).

zap-scan.sh passes this file to zap-baseline.py with --hook when
CF_ACCESS_ORIGIN is set. Cloudflare Access with strict service token
authentication (on by default for Zero Trust organisations created on or after
5 Oct 2026) admits a service token on every request but never returns a
CF_Authorization cookie, so the client has to send CF-Access-Client-Id and
CF-Access-Client-Secret itself on each request.

This hook adds two ZAP replacer rules that set those headers on every request
ZAP sends (spider, AJAX spider browser, passive scan fetches), limited by a URL
regular expression to the one origin being scanned, so the token never goes to
any other host. It then checks, through ZAP, that the target answers 2xx; if
Access still refuses ZAP the scan stops instead of passing on Access's error
pages. On success it writes a marker that zap-scan.sh checks.

Values come only from the container environment and are never printed.
"""

import os
import re

_HEADERS = (
    ("CF-Access-Client-Id", "CF_ACCESS_CLIENT_ID"),
    ("CF-Access-Client-Secret", "CF_ACCESS_CLIENT_SECRET"),
)
MARKER = "/zap/wrk/cf-access-admitted"


def _stop(reason):
    # zap-baseline.py logs only the exception class, so say why first.
    print("ZAP hook: " + reason, flush=True)
    raise RuntimeError(reason)


def _origin():
    origin = os.environ.get("CF_ACCESS_ORIGIN", "").rstrip("/")
    if not re.fullmatch(r"https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?", origin):
        _stop("CF_ACCESS_ORIGIN must be scheme://host[:port] with no path")
    return origin


def _status(messages):
    # core/action/sendRequest returns the message(s) ZAP sent and received.
    if isinstance(messages, dict):
        messages = [messages]
    for message in messages or []:
        first = str(message.get("responseHeader", "")).split("\r\n", 1)[0].split()
        if len(first) >= 2 and first[1].isdigit():
            return int(first[1])
    return None


def zap_started(zap, target):
    origin = _origin()
    if not target.startswith(origin + "/") and target != origin:
        _stop("the scan target is not on CF_ACCESS_ORIGIN")
    # The whole URL must be on this origin: exact scheme, host and port.
    url_regex = "^" + re.escape(origin) + r"(?:[/?#].*)?$"

    for header, env_name in _HEADERS:
        value = os.environ.get(env_name, "")
        if not value:
            _stop(env_name + " is not set")
        result, error = None, ""
        try:
            result = zap.replacer.add_rule(
                description="Cloudflare Access " + header,
                enabled="true",
                matchtype="REQ_HEADER",
                matchregex="false",
                matchstring=header,
                replacement=value,
                url=url_regex,
            )
        except Exception as exc:
            # Only the class: a client error may quote the request, token included.
            error = " (" + type(exc).__name__ + ")"
        if result != "OK":
            _stop("ZAP refused the replacer rule for " + header + error)

    host = origin.split("://", 1)[1]
    request = "GET " + target + " HTTP/1.1\r\nHost: " + host + "\r\n\r\n"
    status = None
    try:
        status = _status(zap.core.send_request(request=request, followredirects="false"))
    except Exception as exc:
        _stop("ZAP could not reach " + origin + " (" + type(exc).__name__ + ")")
    if status is None or not 200 <= status < 300:
        _stop("Cloudflare Access did not admit ZAP at " + origin + " (HTTP " + str(status) + ")")
    with open(MARKER, "w", encoding="ascii") as marker:
        marker.write(origin + "\n")
    print("ZAP hook: Cloudflare Access admitted ZAP at " + origin + " (HTTP " + str(status) + ")", flush=True)
