# Production go-live checklist

There is no production deployment yet; only staging runs (`deploy/staging/`).
This is the running list of what must be done, and in what order, when
production is set up. Every change that behaves differently in production adds
its step here in the same pull request, so nothing depends on anyone's memory.

Production is selected by `APP_ENV=production`. That alone changes behaviour
the staging stack never shows; the sections below say what each change needs.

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
| DNS records (ADR-003) | Records on domains held at the simulated registrar go to a simulated DNS provider | Customers can see records but not change them (`dns_not_live`). The provider worker can write to our PowerDNS primary only with the settings in §3a | Nothing to set for launch. Customer edits on real domains come with zone creation at registration, in a later change. |

## 3. Turning on real domain registrations (DR-4, PV-16)

Without this switch, paid domain orders in production stop at "needs staff"
with the code `writes_disabled`, and no money is spent at a registrar. Turn it
on only when someone is ready to watch the first real registration (start with
a cheap `.name.ng`).

1. On the production server, create `/etc/paxoficloud/registrar-writes.env`,
   owned by root and readable by root only (mode 0600), containing exactly one
   line:

   ```
   REGISTRAR_WRITES=enabled
   ```

2. Add that file to the **`provider-worker` service only**, under its
   `env_file` list in the production compose file. No other container gets it:
   the web tier, the payments containers and the mail worker never call a
   registrar.
3. Restart the provider worker. On every start it checks that `APP_ENV` is
   `production` and that `REGISTRAR_WRITES` is `enabled` before allowing any
   registration. Staging ignores the setting, even if it is present.

To switch registrations off again, remove the file (or the line) and restart
the provider worker. Jobs waiting on it then stop at "needs staff" again.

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
registrar can still get one until nightly reconciliation exists.

Optional: `DOMAIN_DEFAULT_NAMESERVERS` (2 to 4 host names, provider worker) sets
the name servers new domains get. When it is empty, DomainNameAPI uses its own
parking name servers and go54 uses its default.

## 3a. Connecting our DNS servers (ADR-003, DM-17)

The provider worker writes DNS zones and records to the hidden PowerDNS primary
only when all of these are in place. Until then, a DNS change on a real domain
stops at "needs staff" and nothing is sent.

1. **Private API address.** The PowerDNS API listens only on the private
   network, behind a TLS proxy on a private host name (for example
   `pdns-api.internal.paxoficloud.com`) on port 443, with a certificate for
   that name. The name must resolve to a private address (10/8, 172.16/12,
   192.168/16 or fc00::/7) from the provider worker; the worker refuses any
   public address. The proxy and the API accept only the provider worker's
   private address.
2. **Settings, provider worker only:** `POWERDNS_API_URL`, the API base, for
   example `https://pdns-api.internal.paxoficloud.com/api/v1`, and, if the
   proxy's certificate comes from our own CA, `POWERDNS_API_CA_FILE` (an
   absolute `.pem` or `.crt` path inside the container). Certificate checks
   stay on either way.
3. **Credential.** Enter the PowerDNS `api-key` under Admin → API providers →
   Server providers → PowerDNS. It is at least 32 printable characters and is
   generated on the primary, never kept in the repository or deploy files.
4. **Write switch.** Create `/etc/paxoficloud/dns-writes.env` (root only, mode
   0600) with the single line `DNS_WRITES=enabled`, add it to the
   `provider-worker` service's `env_file` list only, and restart the provider
   worker. Writes are refused in every other environment, and each refusal is
   audited as `dns.write_refused`. Remove the file and restart to switch writes
   off again.

With the switch off, a DNS change stops at "needs staff" with
`writes_disabled`; with no key stored, with `credential_missing`.

## 4. After the first release

- Create the first staff Security Admin as on staging (`staff-bootstrap`), then
  invite the rest of the team from the console.
- Run the go54 API check from the console, and confirm that domain costs and
  exchange rates are current, before taking the first order (the loss guard
  holds every registration whose cost or rate is missing).
- Place one real order for a cheap domain with registrations switched on (§3)
  and watch its job on the order page until it succeeds.

## Review log

| Date | Change |
|---|---|
| 11 Dec 2026 | First version: start-up settings, production-only behaviour, the registrar write switch. |
| 15 Dec 2026 | §3a: connecting the PowerDNS primary (private API address, key, `DNS_WRITES` switch). |
