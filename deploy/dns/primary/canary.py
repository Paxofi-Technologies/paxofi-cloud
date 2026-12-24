"""Writes the current time into the test zone, so anyone can see from outside
whether a public server still receives changes (NS-11), and when the last good
backup was made (NS-12). Uses the primary's own API on loopback."""
import json
import os
import re
import time
import urllib.error
import urllib.request

ZONE = "dns-canary.paxoficloud.com."
API = "http://127.0.0.1:8081/api/v1/servers/localhost/zones"
KEY = os.environ["API_KEY"]
EVERY = int(os.environ.get("CANARY_EVERY", "60"))
NAMESERVERS = [f"ns{n}.paxoficloud.com." for n in (1, 2, 3)]


def call(method, url, body):
    request = urllib.request.Request(url, json.dumps(body).encode(), {"X-API-Key": KEY, "Content-Type": "application/json"}, method=method)
    with urllib.request.urlopen(request, timeout=10) as response:
        return response.status


def last_backup():
    try:
        with open("/state/backup-last", encoding="ascii") as file:
            value = file.read(20).strip()
    except OSError:
        return "0"
    return value if re.fullmatch(r"\d{1,12}", value) else "0"


def txt(name, value):
    return {"name": f"{name}.{ZONE}", "type": "TXT", "ttl": 30, "changetype": "REPLACE", "records": [{"content": f'"{value}"', "disabled": False}]}


def beat():
    body = {"rrsets": [txt("time", int(time.time())), txt("backup", last_backup())]}
    try:
        call("PATCH", f"{API}/{ZONE}", body)
    except urllib.error.HTTPError as error:
        if error.code != 404:
            raise
        call("POST", API, {"name": ZONE, "kind": "Master", "nameservers": NAMESERVERS, "soa_edit_api": "DEFAULT"})
        call("PATCH", f"{API}/{ZONE}", body)


while True:
    try:
        beat()
    except (OSError, ValueError) as error:
        print(f"canary not written: {type(error).__name__}", flush=True)
    time.sleep(EVERY)
