# DNS servers (OpenTofu)

Creates and changes our DNS servers on Hetzner: `ns1` (Nuremberg), `ns2`
(Falkenstein), `ns3` (Helsinki) and the hidden primary, their private network
and their fixed addresses. What runs on them is in `deploy/dns/`. Design:
`docs/architecture/ADR-003-DNS-PROVIDER.md`; threats and controls:
`docs/security/THREAT-MODEL-DNS-SERVERS.md`.

Its state is separate from `infra/production`. The only production resource
here is the production server's connection to the private network. The DNS
servers can be built before production: they answer, but nothing can change a
zone until production is connected.

## One-time setup (CEO)

Everything goes in GitHub → repository **Settings** → **Environments** →
**production**. Never paste a secret into chat, an issue or a pull request.

1. **DNS API key.** With a password manager, generate 48 letters and digits (no
   symbols). Save it as the environment **secret** `DNS_API_KEY` and keep it in
   the password manager: the same value is entered in the admin console later.
2. **Backup bucket.** In Cloudflare → R2, create a private bucket
   `paxoficloud-dns-backups`. In its settings add a lifecycle rule that deletes
   objects after 35 days. Save the name as the environment **variable**
   `DNS_BACKUP_S3_BUCKET`.
3. **Backup token.** In R2 → Manage API tokens, create a token with **Object
   Read & Write** on that bucket **only**. Save its two values as the
   **secrets** `DNS_BACKUP_S3_ACCESS_KEY_ID` and
   `DNS_BACKUP_S3_SECRET_ACCESS_KEY`.

Everything else is already there from the production setup.

## Creating the servers

1. Actions → **PaxofiCloud DNS Servers** → Run workflow → `plan`, and approve
   it. It lists what would be created and changes nothing.
2. Run it again with `apply` and approve. **Hetzner starts charging here**, for
   four servers, three fixed IPv4 addresses and one 10 GB volume.
3. The run's summary page shows the addresses of `ns1` to `ns3` and the DNS
   API's CA certificate.
4. At the registrar of `paxoficloud.com`, register the child name servers
   (also called host records or glue) `ns1`, `ns2` and `ns3` with those
   addresses, and add the matching A and AAAA records in that domain's DNS.
5. If production did not exist yet, the run says so. After production is built,
   run `plan` and `apply` once more: the only change is
   `hcloud_server_network.production[0]`.
6. Connect the application: `docs/engineering/PRODUCTION-GO-LIVE.md` §3a.

If Hetzner is sold out of the server type in a public server's location, that
server is skipped. The others are built, and the run ends as failed and names
what is missing. Run `apply` again later, or set the environment variable
`DNS_SERVER_TYPE` (for example `cpx22`), which changes all four servers. The
hidden primary must exist first. Before the first build only,
`DNS_PRIMARY_LOCATION` (for example `hel1`) puts it in another location.

## Changing the servers

Merge the change, then run `plan` and `apply`. `roll.sh` replaces the hidden
primary first, then `ns1`, `ns2` and `ns3`, checking each from outside before
the next. It stops at the first problem and leaves the others alone. Addresses
and the primary's database survive a replacement. A public server is away for a
few minutes while the other two answer.

To rebuild one broken server, raise its number under `generation` in `main.tf`,
merge, and run the workflow. The rule that every other server must be healthy
still applies.

## Restoring the primary's database

The public servers keep answering meanwhile. On a trusted computer, decrypt the
latest `dns/*.pxbk` from the backup bucket with the offline key
(`age -d -i key.txt file.pxbk | gzip -d > dns.sql`). Import it as the MySQL root
user (it contains a trigger) through Hetzner's console, then restart the
`paxofi-dns` service. If no backup is usable, the application's own database
holds every customer record.

## Checks

```bash
tofu -chdir=infra/dns test
```

```bash
infra/dns/tests/roll-test.sh
```

```bash
deploy/dns/test/run.sh
```
