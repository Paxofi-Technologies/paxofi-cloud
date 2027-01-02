# Production go-live checklist

There is no production deployment yet; only staging runs (`deploy/staging/`).
This is the running list of what must be done, and in what order, when
production is set up. Every change that behaves differently in production adds
its step here in the same pull request, so nothing depends on anyone's memory.

Production is selected by `APP_ENV=production`. That alone changes behaviour
the staging stack never shows; the sections below say what each change needs.

## 0. The production runtime

- **Container set:** `deploy/production/compose.yaml`. It is the staging set
  with `APP_ENV=production`, the production host names (`cloud.paxofi.com`
  for customers, `cloud-admin.paxofi.com` for staff), a private tmpfs for the
  configuration cache (DP-4, below) and the two optional write switches on the
  provider worker. CI starts it from the release images on every pull request
  (`SMOKE_ENV=production deploy/staging/smoke-test.sh`).
- **Deploy agent:** the same `paxoficloud-deploy` as staging. On the
  production host cloud-init writes `/etc/paxoficloud-deploy/environment`
  (root-owned, one line: `production`). With it the agent takes
  `/app/deploy/production/compose.yaml` out of each release image instead of
  the staging file, and allows the `switch` verb. Any other value stops every
  verb, so a typo can never make a production host behave like staging.
- **DP-4 (configuration cache):** with `APP_ENV=production` PCF writes the
  resolved configuration, including the database password, to
  `/app/storage/cache`. Every container built from the php image mounts that
  directory as a 4 MiB tmpfs owned by `www-data` (mode 0700). The cache lives
  in memory, is rebuilt when the container is recreated (every release), and
  never reaches the image or the host disk. No PCF change was needed.
- **Infrastructure:** `infra/production` (OpenTofu): Hetzner Cloud server
  with daily backups and delete protection, a fixed outbound IPv4 for
  registrar and gateway allow-lists, no inbound firewall rule, a Cloudflare
  Tunnel with a public customer host and an Access-protected staff console,
  and a host SSH key that CI pins (P-13). One-time setup and the break-glass
  path (O-3) are in `infra/production/README.md`.
- **Release:** **PaxofiCloud Production Deploy** builds the head of `main` and
  releases it only if the same commit already passed a full staging deploy
  (release and ZAP baseline). It needs the CEO's environment approval.
- **Before the first production deploy:** the deploy threat model is
  re-reviewed for production (§10), and the CEO accepts the break-glass path.

## 1. Settings production refuses to start without

The app throws at start-up rather than run in production without these, so
they must be in the host's env files before the first release:

| Setting | Container | Why |
|---|---|---|
| `MFA_SECRET_KEYS`, `MFA_SECRET_ACTIVE_KEY`, `MFA_RECOVERY_KEY` | `php` | Two-step verification (identity threat model §6.13). Back up `identity-keys.env` with the host: losing it locks every customer who turned on two-step verification out of it. |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | `php` | The sign-up and sign-in challenge cannot be turned off in production (§6.12). Use a Turnstile widget for the production host names. |
| `BREACHED_PASSWORD_CHECK` | `php` | Leave unset (it defaults to `pwnedpasswords`); `off` is refused in production. |

## 2. Behaviour that changes on its own in production

| What | Staging | Production | Check before go-live |
|---|---|---|---|
| Email recipients | Only `EMAIL_RECIPIENT_ALLOWLIST` | Everyone (the allow-list is ignored) | A real provider token is set and the sending domain is verified. |
| Payment gateways | Test mode; only test keys accepted | Live mode; only live keys accepted (PY-4) | Live keys are entered under Admin → API providers → Payment gateways, and the gateway dashboards point their webhooks at the production `/webhooks/paystack` and `/webhooks/flutterwave` URLs. |
| Registrar sandboxes | Allowed | DomainNameAPI OTE, Namecheap and Dynadot sandboxes are refused | Registrar credentials are entered under Admin → API providers → Domain registrars. |
| Domain registration | Always the simulated registrar; nothing is bought | Real registrars, but only with the switch in §3 | See §3. |
| DNS records (ADR-003) | Records on domains held at the simulated registrar go to a simulated DNS provider | New domains use our name servers and customers change their records on the DNS page (THREAT-MODEL-PROVISIONING.md §4.49). The provider worker writes to our PowerDNS primary only with the settings in §3a | **Needed before the first real order.** Until §3a is done, every paid registration waits for staff (`dns_unavailable` or `dns_zone_failed`) and nothing is bought. |

## 3. Turning on real domain registrations (DR-4, PV-16)

Without this switch, paid domain orders in production stop at "needs staff"
with the code `writes_disabled`, and no money is spent at a registrar. Turn it
on only when someone is ready to watch the first real registration (start with
a cheap `.name.ng`).

1. Run **PaxofiCloud Production Deploy** with `registrar-writes-on`. It runs
   the deploy agent's `switch registrar-writes on`, so the change needs the
   CEO's environment approval and is recorded. The agent writes
   `/etc/paxoficloud/registrar-writes.env` (mode 0600, in the deploy-owned
   secrets directory) containing exactly one line:

   ```
   REGISTRAR_WRITES=enabled
   ```

   Do not create the file by hand as root: the deploy user runs Docker
   Compose, and Compose must be able to read every env file it lists.
2. The file is listed under the **`provider-worker` service only** in
   `deploy/production/compose.yaml` (optional, so absent means off). No other
   container gets it: the web tier, the payments containers and the mail
   worker never call a registrar.
3. The agent then recreates only the provider worker of the running release.
   On every start the worker checks that `APP_ENV` is `production` and that
   `REGISTRAR_WRITES` is `enabled` before allowing any registration. Staging
   ignores the setting, and the agent refuses `switch` on a staging host.

**Console switches (THREAT-MODEL-OPERATING-SWITCHES.md).** The deploy setting is
the ceiling and the emergency stop; day to day, staff use **Admin → Switches**.
A write is sent only when the deploy setting is on **and** the console switch is
on: *Registrar writes* (everything), and per registrar *Renewals*, *Transfers in*
and *Transfers out*; *DNS writes* sits under `DNS_WRITES` (§3a). Turning a switch
on needs two Security Admins (one asks, a different one approves within 24
hours); turning one off needs one and takes effect within 30 seconds. Renewals
start on at the five registrars that renew today; everything else starts off.
So at launch: set the deploy setting once with the workflow below, then ask for
and approve *Registrar writes* in the console.

*Public abuse report form* starts off and has no deploy setting. Turn it on only
after the lawyer has approved the words about it in the Acceptable Use and
Privacy Policies, and when two people hold the Abuse role
(THREAT-MODEL-ABUSE-REPORTS.md AB-1). Until then the page shows the mailbox.

To switch registrations off again, run the workflow with `registrar-writes-off`: the agent
removes the file and recreates the provider worker. Jobs waiting on it then
stop at "needs staff" again. `status` prints every switch.

The same switch covers renewals (PV-156, PV-163, PV-185, PV-193, PV-201).
Customers can renew domains held at every production registrar (DomainNameAPI,
Namecheap, Spaceship, Dynadot and go54) online in production; with the switch
off, a paid renewal stops at "needs staff" with `writes_disabled` and nothing is
renewed. Namecheap, Dynadot and go54 domains can be renewed online only until
one day before expiry (PV-159, PV-192, PV-200); after that, staff handle them.
Dynadot renewals are charged to the funded Dynadot account, like registrations
(PV-92), and go54 renewals to the go54 reseller credit: keep it topped up, as a
go54 refusal for low credit refunds the customer (PV-201). The Spaceship key
needs the `domains:read` and `domains:billing` scopes (registration already
needs both). Staff watch the first live renewal at each registrar except
DomainNameAPI on the order page (R-35, R-38 to R-40).

It also covers customer name server changes (PV-171, PV-203, PV-211).
Customers can change the name servers of domains held at any of the five
registrars from My domains; with the switch off, a change stops at "needs
staff" with `writes_disabled` and nothing is sent. The Spaceship key already
has the `domains:write` scope this needs (PV-121). At Namecheap, custom name
servers end Namecheap's own DNS for that domain (PV-217). Staff cannot change
name servers for a customer (PV-176), and watch the first live change at
Dynadot, Spaceship, Namecheap and go54 (R-41, R-42).

Domain expiry reminders (PV-219 to PV-226) need no setting: the provider
worker emails the account owner 60, 30, 7 and 1 days before a domain expires
and at expiry, once per stage, so outgoing email must work before launch.
Reminders trust our own expiry record (R-43): a domain renewed directly at the
registrar can still get one until somebody looks at the difference on the
Reconciliation page.

`DOMAIN_DEFAULT_NAMESERVERS` (provider worker, set in the compose file) gives new
domains our own name servers, so finish §3a before the first real order. A
Spaceship domain gets them a moment after it is registered (PV-396).

## 3a. Connecting our DNS servers (ADR-003, DM-17)

The provider worker writes DNS zones and records to the hidden PowerDNS primary
only when all of these are in place. Until then, a DNS change on a real domain
stops at "needs staff" and nothing is sent, and no real domain is registered. The servers themselves are created
with the **PaxofiCloud DNS Servers** workflow (`infra/dns/README.md`). If they
were built before production, run that workflow with `apply` once more now: it
connects production to their private network.

1. **Private API address.** The PowerDNS API listens only on the private
   network, behind a TLS proxy on the private host name `pdns-api.paxofi.com`
   on port 443, with a certificate for that name. The name must resolve to a private address (10/8, 172.16/12,
   192.168/16 or fc00::/7) from the provider worker; the worker refuses any
   public address. The proxy and the API accept only the provider worker's
   private address.
2. **Settings, provider worker only:** already in
   `deploy/production/compose.yaml`: `POWERDNS_API_URL` and
   `POWERDNS_API_CA_FILE`, the public certificate of our own authority
   (`deploy/production/dns-api-ca.pem`, copied into the image). It changes only
   if that authority is made again; then take the new one from the DNS
   workflow's summary page. Certificate checks stay on.
3. **Credential.** Enter the PowerDNS `api-key` under Admin → API providers →
   Server providers → PowerDNS: the value saved as the production secret
   `DNS_API_KEY`. It is never kept in the repository or deploy files.
4. **Write switches.** Run **PaxofiCloud Production Deploy** with
   `dns-writes-on`, then ask for and approve *DNS writes* under Admin → Switches
   (two Security Admins). The action runs the deploy agent's
   `switch dns-writes on`: it writes
   `/etc/paxoficloud/dns-writes.env` (mode 0600) with the single line
   `DNS_WRITES=enabled`, which only the `provider-worker` service lists, and
   recreates the provider worker. Writes are refused in every other
   environment, and each refusal is audited as `dns.write_refused`. Run
   `dns-writes-off` to switch writes off again.

With the switch off, a DNS change stops at "needs staff" with
`writes_disabled`; with no key stored, with `credential_missing`.

**Watching the servers.** `DNS_SERVER_ADDRESSES`, in the same file, holds the
three public IPv4 addresses, ns1 first. The worker checks each
server once a minute, shows it on Admin → Service status, and emails staff when
one stops answering, serves old data, or the nightly DNS backup is missed
(SS-14 to SS-18).

**DNS for outside domains.** The switch with that name under Admin → Switches
lets customers keep the DNS of domains they bought from another company with us
(THREAT-MODEL-PROVISIONING.md §4.51). It starts Off and stays Off for the
launch. Later, try it with "Test customers only" (the hosting test customers)
before "On"; each needs a second person. Off is one person, at once, and does
not touch domains customers have added already.

## 3b. Connecting a cPanel hosting server (THREAT-MODEL-HOSTING.md HO-4 to HO-6, HO-77)

Not tried on a real server yet; do it together with the trial in THREAT-MODEL-HOSTING.md §7.

1. The server's name must end in `HOSTING_SERVER_SUFFIX` (set in
   `deploy/production/compose.yaml`), and WHM must answer at `<server>:2087`
   with a valid certificate for the server's name (HO-4, changed 2 Jan 2027).
   The server's firewall must let our fixed outbound IPv4 reach port 2087.
2. Add the server under Admin → Hosting servers, with its disk space for
   accounts in GB (the disk less about 20 GB for the system and backups, for
   example 140 on a 160 GB server). It takes no accounts yet.
3. Enter its token under Admin → API providers → Server providers. The token
   belongs to a reseller user, is limited to our fixed outbound IPv4 and has an
   expiry date.
4. Wait for a good check on the Hosting servers page, then open the server.
5. **Write switch.** Run **PaxofiCloud Production Deploy** with
   `hosting-writes-on`, then turn on "Hosting changes" under Admin → Switches.
   Without either, no account is created, changed or suspended. Run
   `hosting-writes-off` to stop all of it at once.
6. **Sales switch.** "Hosting sales" under Admin → Switches starts Off, so no
   customer can buy hosting. For the tests, add the test customers' emails on
   the same page, then set it to "Test customers only"; for the launch, once
   THREAT-MODEL-HOSTING.md HO-58 is met, set it to "On". Each of the two needs
   a second person. Off is one person, at once, and does not touch hosting
   that customers already have.
7. **Deleting ended accounts** (only once the first services are about to reach
   their last day). In WHM, Backup Configuration must keep 7 daily backups, back
   up suspended accounts, and send them to a destination on another machine:
   without such a backup nothing is ever deleted. Enter a second token of the
   same reseller, with only the rights to list accounts, read backups and delete
   accounts, under Admin → API providers → Server providers ("deleting
   accounts"). Then run **PaxofiCloud Production Deploy** with
   `hosting-deletions-on` and turn on "Hosting deletions" under Admin →
   Switches. `hosting-deletions-off`, or the switch, stops it at once; accounts
   that were approved wait.

## 4. After the first release

- Give the fixed outbound IPv4 (`tofu output -raw egress_ipv4`, read locally)
  to every registrar and gateway that allow-lists API callers, before entering
  their live credentials.
- Create the first staff Security Admin with the production workflow's
  `staff-bootstrap` action (`PRODUCTION_FIRST_ADMIN_EMAIL`, which must also be
  in `PRODUCTION_STAFF_EMAILS`), then invite the rest of the team from the
  console.
- Run the go54 API check from the console, and confirm that domain costs and
  exchange rates are current, before taking the first order (the loss guard
  holds every registration whose cost or rate is missing).
- Place one real order for a cheap domain with registrations switched on (§3)
  and watch its job on the order page until it succeeds.

## 4a. When a release turns out to be wrong

A release that fails its health check goes back by itself. For one that starts
well and is wrong, run **PaxofiCloud Production Deploy** with `action: rollback`:

1. Read the notes of the newer release first: a security fix in it is undone too.
2. Approve the run. It goes back one release, and only once. Real registrations
   and hosting changes go off. "Refused" means nothing changed and the database
   no longer fits the older release: release a corrected version instead.
3. Check the portal, the staff console and open orders. What the newer release
   saved is still there.
4. Turn `registrar-writes-on` and `hosting-writes-on` (and `hosting-deletions-on`
   if it was on) on again when the open work looks right.

## 5. Backups and monitoring

Production does not take its first real order before a backup has been
restored successfully.

- **What is backed up:** every hour (systemd timer on the host, as the deploy
  user) a consistent `mysqldump` of the database and an archive of
  `/etc/paxoficloud` (MFA keys, provider and payments key rings, outbox keys,
  database passwords), in one file encrypted on the host with `age` to the
  backup **public** key, uploaded to the backup bucket as
  `hourly/<UTC stamp>.pxbk`, and the midnight run also as
  `daily/<UTC date>.pxbk`. Hetzner's daily server backups are a second layer.
- **Recovery point:** up to one hour of data (hourly dumps). The SRS target is
  15 minutes (binary-log shipping); the CEO accepts one hour for the domains
  launch or asks for binary-log shipping before launch.
- **Settings:** the production deploy delivers them on every release
  (`backup-config` verb) from the `production` environment: secrets
  `BACKUP_S3_ENDPOINT`, `BACKUP_S3_ACCESS_KEY_ID`,
  `BACKUP_S3_SECRET_ACCESS_KEY`, optional `BACKUP_HEARTBEAT_URL`; variables
  `BACKUP_S3_BUCKET`, `BACKUP_AGE_RECIPIENT`. A deploy without them fails.
- **One-time setup (CEO):**
  1. Cloudflare R2: a private bucket for backups only (not the state bucket),
     with lifecycle rules: delete `hourly/` after 7 days and `daily/` after
     35 days. An R2 API token with **Object Read & Write** on that bucket only.
  2. On your own computer: `age-keygen -pq=false -o paxoficloud-backup.key`.
     age 1.4 makes a post-quantum key (`age1pq1…`, `AGE-SECRET-KEY-PQ-1…`) by
     default, which the hosts and the drill refuse; `-pq=false` makes the
     classic X25519 key they take. The public
     key (`age1…`, 62 characters) goes into `BACKUP_AGE_RECIPIENT`. The private key file goes
     into the company password manager and a second offline copy; it is never
     stored in GitHub except during a drill or a restore. Losing it makes every backup
     unreadable.
  3. Optional, recommended: a free dead-man's-switch check (for example
     healthchecks.io) with a 1-hour period and 30-minute grace; its ping URL
     goes into `BACKUP_HEARTBEAT_URL`, so a missed or failed backup emails you.
- **Before every release:** the `deploy` action takes a backup right before the
  new version starts, and stops if it fails. Every update of a running server
  therefore has a restore point from just before it. The file is the newest
  `hourly/` one, kept for 7 days; the run's log names it. Only the first release
  on an empty server has none. An update never copies data from staging.
- **First backup:** after the first release run the deploy workflow with
  `backup-now`. It prints the object names and size.
- **Restore drill (before launch, then monthly):** add the private key as the
  production secret `BACKUP_AGE_IDENTITY`, run **PaxofiCloud Restore Drill**
  (newest daily backup by default), then delete the secret. The secret may be
  the `AGE-SECRET-KEY-1` line or the whole key file; the drill first checks it
  is a private key that matches `BACKUP_AGE_RECIPIENT` and says what is wrong
  if not (`deploy/production/write-age-identity.sh`). The drill
  decrypts, checks checksums and the key files, imports into a throwaway
  MySQL and runs `migrate:status`, `audit:verify` and `ledger:verify`. It
  never touches the production host.
- **Loading a backup into a new server** (server lost or replaced on purpose;
  design: `THREAT-MODEL-DEPLOY-PIPELINE.md` §13; target: serving within 4 hours):
  1. Run **PaxofiCloud Production Infrastructure** (`plan`, then `apply`) to
     build the new, empty server. If its address changed, update it at the
     registrars and payment gateways that keep a list.
  2. In the backup bucket, find the newest `hourly/` file made before the
     problem started. Write its name and time down.
  3. Add the backup private key as the production secret `BACKUP_AGE_IDENTITY`.
  4. Run **PaxofiCloud Production Deploy** with `restore` and the file's name.
     It runs the whole drill on the file, loads it, releases the head of main
     and checks the site. It refuses a server that has had a release. If the
     load succeeded but the release failed, fix the cause and run `deploy`.
  5. Delete the secret `BACKUP_AGE_IDENTITY`.
  6. **Check before anything real starts.** From the backup's time onwards,
     compare new and renewed domains with each registrar, and payments and
     refunds with Paystack and Flutterwave. Write down what is missing here:
     domains go in through *Existing domains*, and a payment that is known only
     at the gateway needs a decision for each customer.
  7. Run `restore-finish`: emails and payments start again. Emails that waited
     at the backup's time go out now, some for the second time.
  8. Turn `registrar-writes-on`, `dns-writes-on`, `hosting-writes-on` and, if it was on,
     `hosting-deletions-on` on again, then run `backup-now`.
- **Uptime:** **PaxofiCloud Production Uptime** checks every 5 minutes that
  `https://cloud.paxofi.com/health/ready` is healthy, the portal serves and the
  certificate has more than 14 days left. Set the repository variable
  `PRODUCTION_MONITOR` to `on` after the first release. GitHub emails a failed
  scheduled run to whoever last changed the schedule. The app's own alerts
  (email delivery problems, provider failures) keep going to staff managers.

## Review log

| Date | Change |
|---|---|
| 11 Dec 2026 | First version: start-up settings, production-only behaviour, the registrar write switch. |
| 15 Dec 2026 | §3a: connecting the PowerDNS primary (private API address, key, `DNS_WRITES` switch). |
| 19 Dec 2026 | §5: hourly encrypted off-site backups, restore drill, uptime check. |
| 19 Dec 2026 | §0: production infrastructure and the production deploy workflow (promotion from staging, pinned host key); §3 via the workflow's `registrar-writes-on/off`; §4 the egress IP for allow-lists. |
| 19 Dec 2026 | §0: the production container set, the environment-aware deploy agent and DP-4 (tmpfs configuration cache). §3, §3a: the write switches are set with the agent's `switch` verb; the earlier "root-owned file" step would have stopped Compose, which runs as the deploy user, from reading it. |
| 20 Dec 2026 | §3: the admin-console switches under the deploy setting. |
| 24 Dec 2026 | §3a: the DNS servers are created by the DNS Servers workflow; the API host name is `pdns-api.paxofi.com`; the key is the production secret `DNS_API_KEY`. |
| 26 Dec 2026 | §3b: connecting a cPanel hosting server and the `HOSTING_WRITES` switch. |
| 29 Dec 2026 | §5: loading a backup into a new server. |
| 30 Dec 2026 | §3b: the "Hosting sales" switch and its test customers. |
| 30 Dec 2026 | §2, §3, §3a: new domains use our name servers; `dns-writes-on` and `dns-writes-off`. |
| 30 Dec 2026 | §3a: the "DNS for outside domains" switch, Off for the launch. |
