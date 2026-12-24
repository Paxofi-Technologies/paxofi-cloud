"""Prepares a public server's zone database: the PowerDNS schema on the first
start, the transfer key, and the catalog zone to follow. Safe to repeat."""
import os
import sqlite3

DATABASE = "/var/lib/powerdns/zones.sqlite3"
CATALOG = "catalog.paxoficloud.internal"
SCHEMA = "/usr/local/share/doc/pdns/schema.sqlite3.sql"

db = sqlite3.connect(DATABASE)
if db.execute("SELECT COUNT(*) FROM sqlite_master WHERE name = 'domains'").fetchone()[0] == 0:
    with open(SCHEMA, encoding="utf-8") as file:
        db.executescript(file.read())
# NS-5: ask for every zone with the transfer key, from the moment it is listed.
db.executescript(
    """
    CREATE TRIGGER IF NOT EXISTS sign_zone_transfers AFTER INSERT ON domains
    WHEN NEW.type IN ('SLAVE', 'CONSUMER')
    BEGIN
      INSERT INTO domainmetadata (domain_id, kind, content) VALUES (NEW.id, 'AXFR-MASTER-TSIG', 'transfer');
    END;
    """
)
primary = os.environ["PRIMARY_IP"] + ":5300"
with db:
    db.execute("DELETE FROM tsigkeys WHERE name = 'transfer'")
    db.execute("INSERT INTO tsigkeys (name, algorithm, secret) VALUES ('transfer', 'hmac-sha256', ?)", (os.environ["TSIG_SECRET"],))
    if db.execute("SELECT COUNT(*) FROM domains WHERE name = ?", (CATALOG,)).fetchone()[0] == 0:
        db.execute("INSERT INTO domains (name, master, type) VALUES (?, ?, 'CONSUMER')", (CATALOG, primary))
    db.execute("UPDATE domains SET master = ? WHERE master <> ?", (primary, primary))
db.close()
