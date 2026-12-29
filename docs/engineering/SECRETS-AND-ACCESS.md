# Secrets and access register

Every secret PaxofiCloud uses: where it lives, what it opens, and how to replace
it, first in an emergency and then on schedule (ClickUp DEVOPS-03, SRS SEC-004,
SEC-005, SEC-009). It names secrets and never holds a value. How provider tokens
are encrypted is in [PROVIDER-CREDENTIALS.md](PROVIDER-CREDENTIALS.md).

`SecretsRegisterTest` fails when a workflow or a server uses a secret that is
not in this file.

## Rules

1. A secret is never put in the repository, a ticket, a document, an email or a chat. A secret that was is treated as leaked.
2. Staging and production use separate values, except `PCF_READ_TOKEN` and the state bucket, which may be shared (each environment has its own state file and passphrase). Staging holds gateway **test** keys only, and its registrar, DNS and hosting writes are off.
3. A person enters a secret in one of two places only: the GitHub environment (`staging` or `production`), or **Admin → API providers**. Everything else is made on the server and never leaves it.
4. Each key gets the least access the provider offers, and an expiry where the provider offers one.
5. Replacing a key means: make the new one, put it in place, check that it works, cancel the old one. **In a leak, cancel the old one first**, even if a service stops.

## If a secret may have leaked

Do these in order. Do not wait to be sure.

1. **Cancel** it at the provider (the tables say where).
2. **Stop the writes** if it is a registrar, DNS or hosting key: **Admin → Switches**, turn off the matching switch. Turning off needs one Security Admin. A payment gateway stops when its key is cancelled.
3. **Replace** it as in the tables.
4. **Look for misuse**: the provider's own activity log, **Admin → Audit log**, and for a registrar or gateway the balance and the latest orders and refunds.
5. **Record** what leaked, when, and what was done, in the incident log. If customers' personal data may have been read, tell counsel the same day: the NDPA gives 72 hours to notify the Commission.

A leaked secret in a commit stays readable after the commit is removed. Cancel it.

## 1. Set by a person in GitHub

One set for each environment. A new value takes effect at the next deploy or infrastructure run.

| Secret | Opens | Cancel and replace at | Schedule |
|---|---|---|---|
| `HCLOUD_TOKEN` | The Hetzner project: servers, firewall, server data with the tunnel token | Hetzner Console → project → Security → API tokens. After a leak also look for servers and SSH keys you do not know, and replace the tunnel (§5) | 90 days |
| `CLOUDFLARE_API_TOKEN` | DNS of the zone, tunnels, the Access rules in front of the staff console | Cloudflare → API Tokens → Roll. After a leak also review DNS records, Access policies and tunnels | 90 days |
| `STATE_S3_ACCESS_KEY_ID`, `STATE_S3_SECRET_ACCESS_KEY`, `STATE_S3_ENDPOINT` | The infrastructure state bucket (its files are encrypted) | Cloudflare → R2 → API tokens | Yearly |
| `TF_STATE_PASSPHRASE` | The contents of the state: tunnel, service token and host key | Cannot be replaced by changing the value (§5) | On a leak only |
| `STAGING_DEPLOY_SSH_KEY`, `PRODUCTION_DEPLOY_SSH_KEY` | The deploy agent's fixed commands, and only together with the Access service token | Cancel: delete the `-deploy` service token in Cloudflare → Zero Trust → Access → Service credentials. Replacing the key replaces the server (§5) | With a server replacement |
| `PCF_READ_TOKEN` | Read-only access to the framework repository | GitHub → Developer settings → Fine-grained tokens. Also stored as a repository secret | Its expiry date, 1 year at most |
| `POSTMARK_SERVER_TOKEN` | Sending email as PaxofiCloud | Postmark → Server → API Tokens | Yearly |
| `BREVO_API_KEY`, `BREVO_SMTP_LOGIN`, `BREVO_SMTP_KEY` | Sending email as PaxofiCloud | Brevo → SMTP & API | Yearly |
| `RESEND_API_KEY` | Sending email as PaxofiCloud | Resend → API Keys | Yearly |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_TLS_NAME` | Sending email through a mail server, if one is used | The mail server's own panel | Yearly |
| `EMAIL_WEBHOOK_POSTMARK_SECRET`, `EMAIL_WEBHOOK_BREVO_TOKEN`, `EMAIL_WEBHOOK_RESEND_SECRET` | Delivery reports: a holder could mark addresses as failing | New random value in the GitHub environment and in the provider's webhook settings | Yearly |
| `TURNSTILE_SECRET_KEY` | Checking the "are you human" box | Cloudflare → Turnstile → widget → Rotate secret key | Yearly |
| `BACKUP_S3_ACCESS_KEY_ID`, `BACKUP_S3_SECRET_ACCESS_KEY`, `BACKUP_S3_ENDPOINT` | The backup bucket (its files are encrypted) | Cloudflare → R2 → API tokens | Yearly |
| `BACKUP_AGE_IDENTITY` | **Every backup: all customer data and every key in §3.** In GitHub only during a restore drill or a restore, then deleted | New key pair: new `BACKUP_AGE_RECIPIENT`. Old backups still open with the old key, so after a leak also replace the bucket keys, every key the backups held (§2, §3), and delete the old backups once a new one is proven | On a leak only |
| `BACKUP_HEARTBEAT_URL` | Reporting a backup as done | The monitoring service | On a leak only |
| `DNS_API_KEY` | The records of every domain on our DNS servers | New random value, then the DNS infrastructure workflow and the PowerDNS entry in API providers | Yearly |
| `DNS_BACKUP_S3_ACCESS_KEY_ID`, `DNS_BACKUP_S3_SECRET_ACCESS_KEY` | The DNS backup bucket | Cloudflare → R2 → API tokens | Yearly |
| `STAGING_ALLOWED_EMAILS`, `PRODUCTION_STAFF_EMAILS` | Not a password: who may reach the staff pages | Remove the address and run the infrastructure workflow | Access review |
| `STAGING_FIRST_ADMIN_EMAIL`, `PRODUCTION_FIRST_ADMIN_EMAIL`, `STAGING_SIGN_IN_RESET_EMAIL`, `PRODUCTION_SIGN_IN_RESET_EMAIL` | Not a password: who a staff invitation or sign-in reset goes to | Clear after use | Access review |

`GITHUB_TOKEN` is made by GitHub for each run and ends with it.

## 2. Set by a Security Admin in API providers

The admin page seals the value, so no one can read it back. Each has a review
date, at most a year ahead. Security Admins get an email and a bell notice 30,
14 and 7 days before that date, then every day from 3 days before until the key
is replaced. Hosting server tokens have the same reminders.

| Secret | Opens | Cancel at |
|---|---|---|
| DomainNameAPI, Namecheap, Dynadot, Spaceship and go54 keys | Domains and the reseller balance | The registrar's API settings. DomainNameAPI: My Account → Reseller Settings → Integration Information |
| Paystack restricted key and webhook signing secret | Payments, refunds and checking webhooks | Paystack → API configuration |
| Flutterwave secret key and webhook hash | Payments and refunds | Flutterwave → Settings → API keys, and Webhooks |
| Hetzner and Vultr keys | Servers | The provider's API page |
| PowerDNS key | See `DNS_API_KEY` | See `DNS_API_KEY` |
| cPanel server tokens (`whm-…`, `whmdel-…`) | Hosting accounts; the second one can delete them | WHM → Manage API Tokens |

## 3. Made on the server

Made at the first release, in `/etc/paxoficloud`, readable by root. Each
container receives only the files it needs.

| File | Holds | Read by | Replace |
|---|---|---|---|
| `app.env`, `mysql.env`, `redis.env` | Database and Redis passwords | Application containers, MySQL, Redis | §5 |
| `owner.env` | The database owner's password | Deploy agent only | §5 |
| `identity-keys.env` | Two-step keys. **Losing it breaks every authenticator code** | Web | §5 |
| `contact-data-keys.env` | Encrypts the domain owner contacts changed here. **Losing it makes the stored contacts unreadable**; the registrar still has them | Web, provider worker | §5. Add a new key, make it active and **keep the old one listed**: stored contacts stay under the key that sealed them |
| `outbox-secret.env`, `outbox-public.env` | Key pair of queued email | Mail worker; the public half everywhere | §5 |
| `credential-intake-secret.env`, `credential-intake-public.env` | Opens newly entered provider keys | Provider worker; the public half in the web | §5 |
| `provider-credential-keys.env` | Encrypts stored provider keys | Provider worker | Deploy workflow, `new-provider-keys` |
| `payments-intake-secret.env`, `payments-intake-public.env` | Opens newly entered gateway keys | Payments worker; the public half in the web | §5 |
| `payments-credential-keys.env` | Encrypts stored gateway keys | Payments worker | Deploy workflow, `new-payment-keys` |
| `payments-webhook-keys.env` | Encrypts the copies of the values that check payment webhooks | Payments worker, payment webhooks | Deploy workflow, `new-payment-keys` |
| `mail-providers.env`, `web.env`, `backup.env` | Copies of the values in §1 | Mail worker; web; backup script | §1 |
| `registrar-writes.env`, `dns-writes.env`, `hosting-writes.env`, `hosting-deletions.env` | Not a secret: the on and off switches | Workers | Deploy workflow |

**A new encryption key.** Run the deploy workflow of the environment with
`new-provider-keys` or `new-payment-keys`, once a year and after a leak of the
server's files. It makes the new key, re-encrypts every stored key and only then
removes the old one. If it fails, both keys stay: run it again. The provider or
payments worker restarts twice, for a few seconds. Backups made earlier still
open with the old key, so after a leak also replace the keys at the providers.

## 4. Made by the infrastructure workflow

| Secret | Opens | Runs out | Replace |
|---|---|---|---|
| Access service token `…-deploy` (one for each environment) | The way in for the deploy agent | **90 days after it was made; deploys then stop.** Production's is from 20 Dec 2026, so about 20 Mar 2027 | Run the environment's infrastructure workflow with `renew-deploy-token`. It makes a new token, changes the policy to it and only then deletes the old one, so do not run it during a deploy. If it stops halfway, run it again. Then run a deploy to prove it. **To be tried on staging first.** After a leak, delete the token in Cloudflare first: deploys stop until the renewal has run. Every deploy run warns from 21 days before |
| Tunnel token | Answering for the website's address | Never | §5 |
| Server host key | Proves to the deploy that it is our server | Never | With a server replacement |

## 5. What cannot be replaced from the workflows yet

Today these need someone with root on the server or a shell with the
infrastructure state. Why they stay so is in
[THREAT-MODEL-DEPLOY-PIPELINE.md](../security/THREAT-MODEL-DEPLOY-PIPELINE.md) §11.

| What | In an emergency today |
|---|---|
| Database and Redis passwords, two-step keys, contact key, outbox and intake keys | Reachable only from inside the server. If the server was broken into, build a new one from a backup, without restoring the key files. Provider and gateway keys must then be entered again, staff and customers must set up two-step again, and the stored domain owner contacts can no longer be read |
| Tunnel token, deploy key, host key | Delete the tunnel in Cloudflare to cut the server off, then build a new server |
| State passphrase | Replace what the state holds (tunnel, service token, host key) and the state bucket keys |

## 6. Who has access: review every three months

Last review: 28 Dec 2026, by the CEO, who reported the access as correct.
Next review: March 2027, and when the second Security Admin is added at launch.
Remove a leaver the same day, in every row.

| Where | Look for |
|---|---|
| GitHub: organisation members, repository collaborators, deploy keys, installed apps | Only people and apps in use; two-step required for all |
| GitHub: environments `staging` and `production` | Required reviewer is the CEO; branch `main` only |
| Cloudflare: members, API tokens, Access policies | Tokens you can name; staff addresses still correct |
| Hetzner: members and tokens of each project | Staging, production and hosting are separate projects |
| Registrars, Paystack, Flutterwave, Postmark, Brevo | Users, two-step sign-in, API keys not in use |
| **Admin → Staff** | Roles still needed; at least two Security Admins in production |
| **Admin → API providers** | Review dates |
| Password manager | Holds the admin SSH keys, state passphrases and the backup key; who can open it |

## 7. What each provider key can do (SEC-05)

The least access each key can have, where it works from, and the worst a thief
could do with it. Check a key against its row before entering it, and at every
review. Provider facts were read on 29 Dec 2026 and can change.

"Our address" is the fixed outbound IPv4 of the environment
([PRODUCTION-GO-LIVE.md](PRODUCTION-GO-LIVE.md) §4). It changes when a server
without a fixed address is replaced.

| Provider | Least access | Works only from | Worst case if stolen |
|---|---|---|---|
| `domainnameapi` | The provider offers no smaller key | Our address, in the dashboard's IP limit (seen there by the CEO, 29 Dec 2026): **required here** | Spends the reseller balance; changes any domain held there |
| `namecheap` | The provider offers no smaller key | **Our address, required by Namecheap** | Only from our own server: spends the balance, changes domains |
| `dynadot` | The provider offers no smaller key | Our address, if set in the account: optional there, **required here** | Without the limit: spends the balance, changes domains |
| `spaceship` | Exactly `domains:read`, `domains:write`, `contacts:write`, `domains:billing` | Our address, in the dashboard's IP limit (seen there by the CEO, 29 Dec 2026): **required here** | Spends the balance, changes name servers and privacy; has no transfer right |
| `go54` | The provider offers no smaller key; the go54 team issues it | Our address, in the dashboard's IP limit (seen there by the CEO, 29 Dec 2026): **required here** | Spends the reseller balance; changes any `.ng` domain held there |
| `hetzner` | Read & Write on one project that holds nothing else | No documented limit | Creates and deletes servers of that project only |
| `vultr` | A sub-user key with only the rights in use | Our address, in the user's API access list | Servers of the account, as far as the sub-user's rights go |
| `powerdns` | One key; it has no smaller form | Our private network; the API has no public address | Only from inside: changes the records of every domain on our DNS servers |
| `whm` | A reseller user, never `root`, without `kill-acct` | Our address (`whitelist_ip`) | Only from our own server: creates, changes and suspends accounts; cannot delete |
| `whmdel` | Only `kill-acct` and reading accounts and backups | Our address (`whitelist_ip`) | Only from our own server: deletes hosting accounts |
| `paystack` | A restricted key: Transactions and Disputes & Refunds, both Write. The full secret key is refused | Our address, in the dashboard's IP list (up to 10 IPv4 addresses) | Without the limit: refunds to whoever paid, and answers to bank disputes. No payouts. Keep the approval code for transfers on |
| `flutterwave` | No documented smaller key | Our address, in the dashboard's IP limit (seen there by the CEO, 29 Dec 2026): **required here** | Refunds, and payouts from the Flutterwave balance |

Keep every reseller and gateway balance as small as the business allows: it is
the most a stolen key can spend at once.

**If a provider itself is broken into.** We cannot prevent it, only contain it:

1. Turn off its switch (**Admin → Switches**), or cancel the gateway key. New
   domains move to another registrar, except `.ng`; customers can pay with the
   other gateway ([PROVIDER-REGISTRY.md](PROVIDER-REGISTRY.md) §7).
2. Its keys open nothing else: each provider has its own, and the gateways are
   on a separate key ring in a separate container.
3. What it says is never enough to move money. A payment counts only after our
   own `verify()` call, and a webhook alone changes nothing. If the gateway's
   own answers may be false, stop deliveries and compare with the bank.
4. Compare our domains with the registrar's list, and look for name servers or
   contacts we did not change.
5. Enter new keys only after the provider confirms that it is safe.
