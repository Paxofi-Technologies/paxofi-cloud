# Threat Model — Deploy Pipeline and Staging Runtime

| | |
|---|---|
| Epics | DEVOPS-02 Deploy pipeline, DEVOPS-01 Environments, SEC-07 Edge protection |
| Method | STRIDE per element of the data-flow diagram |
| Requirements | NFR-011 (layering), NFR-014 (supply chain), OPS-001…004, SEC-003, SEC-004, SEC-007, SEC-012 |
| Standard | OWASP ASVS 5.0 Level 2; **Level 3** for deploy credentials and the runtime secrets the pipeline delivers |
| Status | Baseline, written **before** the pipeline code. §10 re-reviewed against live production on 20 Dec 2026 (§10.1). |

This model covers how a merged commit becomes a running PaxofiCloud on the
staging host. Production will reuse the same pipeline with a separate GitHub
Environment, separate credentials and a static egress address (see
THREAT-MODEL-VPS-PROVIDERS.md, open item O-3).

---

## 1. Scope

In scope:

- Building the runtime images (PHP-FPM with the application code, Nginx) in GitHub Actions.
- Moving the images and runtime configuration to the host.
- Running migrations, switching traffic and rolling back.
- The host's inbound exposure: HTTP(S) and administrative access.
- Runtime secrets that the pipeline delivers: database, Redis, and the provider-credential KEK for workers.

Out of scope:

- Host provisioning (`infra/staging`, already merged).
- Application-level threats (identity, providers and payments each have their own model).

## 2. Assets

| Asset | Why it matters | Classification |
|---|---|---|
| Deploy credential (whatever lets CI change the host) | Equivalent to root on the host and to everything the application can reach | Restricted (L3) |
| Runtime secrets (DB/Redis passwords, provider-credential KEK) | The KEK decrypts every stored provider token | Restricted (L3) |
| Runtime images | They contain the private PCF framework source and all application code | Confidential, integrity-critical |
| Origin host address | If it is known and reachable, the Cloudflare WAF and rate limits can be bypassed | Internal |
| Database contents | Customer and personal data (NDPA 2023) | Confidential |

## 3. Data flow and trust boundaries

```mermaid
flowchart LR
  Dev["Merged commit on main"] --> GA["GitHub Actions runner\n(ephemeral, dynamic IP)"]
  GA -- "B1: build + test images" --> GA
  GA -- "B2: deploy channel" --> Host["Staging host\n(Hetzner Cloud)"]
  User["Browser"] -- "HTTPS" --> CF["Cloudflare edge\n(WAF, TLS, rate limits)"]
  CF -- "B3: origin channel" --> Host
  Host --> DB[("MySQL / Redis\n(local, not exposed)")]
```

- **B1 runner.** It holds environment secrets only for jobs that the `staging` environment approval has gated.
- **B2 deploy channel.** It is the most sensitive boundary, and this model decides it.
- **B3 origin channel.** Today it is HTTPS on port 443, allow-listed to Cloudflare's published ranges.

## 4. Options for B2/B3 (decided: B)

| | A. Open SSH | B. Cloudflare Tunnel (recommended) | C. Pull from a registry |
|---|---|---|---|
| How CI reaches the host | SSH on port 22, open to the internet (runner IPs are dynamic), key-only, fail2ban | SSH through an outbound-only `cloudflared` tunnel. A Cloudflare Access policy admits only a CI service token. | CI pushes images to GHCR. A timer on the host polls and pulls. |
| Inbound ports on the host | 22 (world) + 443 (Cloudflare) | **None** | 443 (Cloudflare) |
| Web traffic path | Cloudflare → origin 443. Needs an Origin Certificate on the host. | Cloudflare → tunnel. No origin certificate, and the origin IP is useless to an attacker. | as A |
| Where private code goes | Only to the host | Only to the host (`docker save` streamed over the tunnel) | Into a registry (must be private, which uses GitHub Free's package quota) |
| Long-lived secrets on the host | none extra | tunnel token | registry pull token |
| Credential in CI | SSH private key | Access service token (client ID and secret) and an SSH key | registry push (`GITHUB_TOKEN`) |
| Cost | free | free (Cloudflare Zero Trust free plan) | free within quota |
| Main risk | SSH exposed to the whole internet | Extra Cloudflare token scope; tunnel token on the host | Pull token on the host; private code in a registry |

**Recommendation: B.**
- The host exposes no inbound port at all, so the origin can't be scanned or bypassed.
- No Origin Certificate needs creating or rotating.
- Private code never leaves GitHub's runner except to our own host.

The cost is that the existing Cloudflare API token needs three more account-level permissions, listed in §8.

## 5. Design decisions (option B)

| ID | Decision |
|---|---|
| P-1 | Images are built only from a commit on `main`, after the full CI suite passes on that commit. Base images are pinned by digest. Composer runs with `--no-dev`, and its lock is verified. |
| P-2 | Images are labelled with the git SHA. The host keeps the previous image so a rollback is a retag. Nothing is built on the host. |
| P-3 | Deploys run only via `workflow_dispatch` (later: automatically after main is green), in the `staging` environment, which requires approval. Concurrency is 1 and a deploy is never cancelled mid-way. |
| P-4 | CI connects through the tunnel as user `deploy`, which may only run `/usr/local/sbin/paxoficloud-deploy` (forced command). No interactive shell. |
| P-5 | Runtime secrets (DB and Redis passwords) are generated **on the host** by the deploy agent on the first release, written to `/etc/paxoficloud/*.env` (owner `deploy`, mode 0600) and passed to containers through `env_file`. They never pass through CI and are never put in images, logs or the repository. *(Changed during implementation: generating them on the host removes them from GitHub entirely.)* |
| P-6 | The KEK (`PROVIDER_CREDENTIAL_*`) goes **only** to the worker container. The web container never receives it (VPS threat model D-5). |
| P-7 | Deploy sequence: load images → `migrate:status` → `migrate` → start the new containers → health check `/health/ready`. If any step fails: automatic rollback to the previous image and a non-zero exit. |
| P-8 | Migrations are forward-only and additive (MIGRATIONS.md), so a rollback of the code never needs a rollback of the schema. *(Not always true since migration 0095; see §12.)* |
| P-9 | Containers: non-root, read-only root filesystem, `cap_drop: ALL`, `no-new-privileges`. MySQL and Redis are on an internal Docker network with no published ports. |
| P-10 | The host blocks container access to the cloud metadata address (169.254.169.254) with a `DOCKER-USER` iptables rule, so the tunnel token in user data cannot be read from inside a container. |
| P-11 | Logs print step names and results only: no env files, no `docker inspect`, no IPs. The repository is public, so its Actions logs are public too. |
| P-12 | The cloud firewall drops all inbound traffic: a Hetzner Cloud firewall with no inbound rule (Vultr before Dec 2026). Break-glass access is the provider's web console. |
| P-13 | CI reaches the host by SSH through the tunnel (`cloudflared access ssh` as `ProxyCommand`). The host key is accepted on first use into a per-run `known_hosts`: only the holder of the tunnel token can serve the SSH hostname, and Access admits only our service token, so the tunnel authenticates the endpoint. Residual risk in §7. |
| P-14 | **The compose file ships inside the release** (added 31 Oct 2026). `deploy/staging/compose.yaml` is copied into the php image at `/app/deploy/compose.yaml` (root-owned), so it is built from `main` after CI exactly like the code (P-1) and arrives with `load`; no new SSH verb or input channel is added. On `release <sha>` the agent copies it out of `paxoficloud-php:<sha>` with `docker create`/`docker cp` (never runs the image for this), refuses it if it is larger than 64 KiB, fails `docker compose config`, or contains `privileged: true`, host network or PID mode, a Docker socket mount or a bind mount (named volumes and tmpfs only), and keeps it as `/var/lib/paxoficloud/compose/<sha>.yaml`. Every compose command for a version uses that version's file, so a rollback starts the previous release with **its own** container set. Files are pruned with their images. cloud-init no longer writes a compose file; it installs only the agent, so a new or changed container is an ordinary Staging Deploy and **no longer replaces the server or empties the database**. Changing the agent itself still needs an infra apply. |
| P-15 | **Refusal reasons in the public log** (CEO request 11 Dec 2026). When `staff-bootstrap` or `staff-reset-sign-in` is refused, the agent prints the app's refusal code with a plain explanation, so the operator knows what to fix. The code is taken only from the CLI's `<command> refused: <code>` line, must match `[a-z_]{1,32}`, and is printed only when it is on the agent's fixed list; anything else prints "reason not recognised". The CLI output (which can hold a staff ID) still goes only to the host log, through a 0600 temporary file that is removed straight away. No address, name or ID reaches the Actions log (P-11). |

## 6. Threats (STRIDE)

| ID | Threat | Element | Mitigation | Test |
|---|---|---|---|---|
| D-01 | **S**: someone other than CI connects to the deploy channel | B2 | Access policy admits only the service token. sshd allows only `deploy`, by key. The forced command limits what it can run. | Connecting without the token is refused at the Access layer, and this is checked in the pipeline smoke step. |
| D-02 | **T**: a malicious PR changes the workflow to exfiltrate secrets | B1 | Secrets are only in the `staging` environment (approval required, `main` only). PR workflows get no secrets. Actions are pinned. | A PR run shows the deploy job skipped and no secrets in its env. |
| D-03 | **T**: a tampered base image or dependency | B1 | Base images pinned by digest. `composer.lock` and `npm ci` are verified. Dependabot, Dependency Review and CodeQL gate merges. | The build fails if a digest pin is missing (lint step). |
| D-04 | **I**: secrets leak through public logs | B1 | P-11. Values are GitHub-masked. Env files are written with `umask 077` and never printed. | grep of the log for known secret names returns only `***`. |
| D-05 | **I**: the origin IP is discovered and used to bypass Cloudflare | B3 | Option B leaves no inbound port, so the IP is useless (P-12). | An external probe of port 443 or 22 on the origin times out. |
| D-06 | **I**: a container reads cloud metadata and gets the tunnel token | Host | P-10. The app's outbound client also denies link-local addresses. | `curl 169.254.169.254` from the PHP container fails. |
| D-07 | **I**: the web tier is compromised and reads the KEK | Runtime | P-6: the KEK exists only in the worker environment. | `env` in the PHP-FPM container has no `PROVIDER_CREDENTIAL_KEYS`. |
| D-08 | **T**: a half-applied deploy leaves a broken site | Host | P-7 and P-8, with automatic rollback. | A deliberately broken image triggers a rollback, and the old version keeps serving. |
| D-09 | **D**: a failed or partial migration | DB | Advisory lock in the migrator, `migrate:status` gate, forward-only migrations. | The migration integration tests already pass in CI. |
| D-10 | **E**: container escape to the host | Host | P-9, Docker `no-new-privileges`, unattended security upgrades. | `docker inspect` shows a non-root user, read-only filesystem and dropped capabilities (checked by the deploy script). |
| D-11 | **R**: nobody can tell who deployed what | Pipeline | The environment approval records the approver. The image label carries the SHA, and the host keeps a deploy log (SHA, time, result). | The deploy log entry exists after every run. |
| D-12 | **S**: a stolen service token or deploy key | B2 | Both are scoped to staging only, with a 90-day expiry. Rotate on suspicion. Production uses separate credentials. | Expiry date recorded at creation; reviewed as an operations task. |
| D-13 | **E/T**: a tampered or careless compose file gives a container host-level access (privileged, host network, Docker socket, host path) | Host | P-14: built only from `main` after CI and reviewed like code; the agent refuses privileged, host network or PID, Docker socket and bind mounts before anything starts; the per-version file means a rollback cannot inherit a newer, broken container set. | `test-deploy-agent.sh`: a release whose image carries a privileged service is refused and the current version keeps serving; a rollback uses the previous version's file. |

## 7. Residual risks

- **Cloudflare is a single dependency for both access and serving.** If Cloudflare is down, staging is unreachable. That is acceptable for staging. Production adds a second break-glass path (O-3).
- **Host key trust on first use (P-13).** A per-run `known_hosts` means CI does not pin the host key. An attacker would need the tunnel token or control of our Cloudflare account to impersonate the host, and even then would receive only the images (private code, but no runtime secrets, which never leave the host). Pinning the host key via state is a follow-up before production.
- **The tunnel token sits in the server's user data.** It is readable by root on the host and by anyone with the Hetzner API token. This is mitigated by giving staging its own Hetzner project (the token reaches nothing else) and by P-10. Hetzner API tokens have no expiry date, so the token is rotated by hand at least every 90 days, with the Access service token.

## 8. Open items (CEO)

| ID | Item |
|---|---|
| DP-1 | **Decided 2026-10-10 (CEO): option B, Cloudflare Tunnel.** |
| DP-2 | For B: add to the existing Cloudflare API token: **Account → Cloudflare Tunnel: Edit**, **Account → Access: Apps and Policies: Edit**, **Account → Access: Service Tokens: Edit**. Keep the existing zone permissions. |
| DP-3 | Not needed: the Origin Certificate applied only to option A. |
| DP-4 | **Resolved 19 Dec 2026 (tmpfs, no PCF change):** with `APP_ENV=production`, PCF caches the resolved configuration, including the database password, in `storage/cache`. Every container built from the php image mounts `/app/storage/cache` as a 4 MiB tmpfs owned by `www-data`, mode 0700 (`deploy/production/compose.yaml`). The cache is in memory only, rebuilt with each container, and never written to the image or the host disk. The production smoke test checks the mount, its mode and that PCF wrote the cache there. |

## 9. Review log

| Date | Change |
|---|---|
| 5 Dec 2026 | **Staging host moved from Vultr to Hetzner Cloud** (Vultr credit exhausted; Hetzner is the primary provider). Same design: no inbound rule on the cloud firewall (P-12), Cloudflare Tunnel only, the same cloud-init and deploy agent. The cloud metadata address is the same (169.254.169.254), so the `DOCKER-USER` drop still applies. The tunnel is renamed and marked for replacement (`terraform_data.host_generation`) so the old Vultr host should no longer be able to serve staging; because a rename alone may update the tunnel in place, the CEO also deletes the old Vultr instance **before** the apply. The Vultr resources are **forgotten**, not destroyed, because the Vultr API refuses a suspended account. The infra workflow's one-time step `tofu state rm`s them before the plan, without contacting Vultr. (`removed` blocks were tried first, but OpenTofu still refreshes those resources against the provider API, which failed with 401.) New secret `HCLOUD_TOKEN`: a Read & Write token of a dedicated `paxoficloud-staging` project. Residual risk updated: Hetzner tokens do not expire, so rotation is manual. The new server starts with an empty database; catalogue settings are restored from the DX-15 file. |
| 19 Dec 2026 | §10 Production added (PR-1 to PR-4): environment file, production compose file from the release, write-switch verb, DP-4 closed with a tmpfs configuration cache. |
| 20 Dec 2026 | §10.1 re-review against live production (first release 20 Dec, registrar writes off): PR-8 and PR-9 accepted by the CEO (D5); findings PR-R1 to PR-R9 (uptime check off, slow schedule, no backup heartbeat, no restore yet, no production restore path for a host change, reboots, a 90-day deploy token with no rotation action). |
| 2026-10-10 | Baseline written before any pipeline code. |
| 2026-10-10 | DP-1 decided by the CEO: option B (Cloudflare Tunnel). |
| 2026-10-10 | DP-4 added: the production config cache stores resolved secrets on disk. |
| 2026-10-10 | Implementation: P-5 changed (secrets generated on host), P-13 and its residual risk added. Worker container and KEK delivery (P-6) arrive with the provisioning worker in Sprint 4. |
| 2026-10-31 | P-14 and D-13: the compose file ships inside the php image and is checked and kept per version by the agent; cloud-init carries only the agent, so container changes no longer replace the staging server. The change itself needs one last infra apply. |
| 2026-12-11 | P-15: the agent prints the fixed refusal code of `staff-bootstrap` and `staff-reset-sign-in` (CEO request after a founder bootstrap was refused with no reason shown). Takes effect after Infra Staging plan + apply replaces the host's agent. |
| 28 Dec 2026 | §11 added: review of secrets, rotation and access (DEVOPS-03). Register and test built; SA-1 to SA-5 proposed. PR-R8 needs no new code. |
| 30 Dec 2026 | §10 PR-12: a backup right before every production release; the release stops if it fails (CEO request). |

## 10. Production (added 19 Dec 2026; re-reviewed against live production 20 Dec 2026, §10.1)

Production reuses this pipeline with separate credentials, as planned in §1.
What differs from staging:

| ID | Control |
|---|---|
| PR-1 | **One agent, two environments.** cloud-init writes `/etc/paxoficloud-deploy/environment` (root-owned; the deploy user cannot change it) with `staging` or `production`. Missing means staging, for hosts installed before this existed. Any other value makes the agent refuse every verb, so a corrupted file can never be read as staging on a production host. |
| PR-2 | **Production container set from the release.** On a production host the agent takes `/app/deploy/production/compose.yaml` out of the release image (P-14 unchanged: same size limit, `docker compose config` and host-access checks). The staging file keeps its original path, so staging agents installed earlier keep working. |
| PR-3 | **Write switches as an agent verb.** `switch <registrar-writes\|dns-writes\|hosting-writes> <on\|off>` writes or removes a one-line 0600 file that only the provider worker lists (optional `env_file`), then recreates only the provider worker of the running release. It is refused on staging hosts and when no release is running, accepts only the three fixed names and two states, and is logged. Turning registrations on is therefore an approved, recorded workflow run, never a shell session on the host. |
| PR-4 | **DP-4 closed** by a per-container tmpfs for the configuration cache (§8). |
| PR-5 | **P-13 closed for production.** OpenTofu generates the host's ed25519 key (`tls_private_key`), cloud-init installs it as the only host key, and the deploy workflow writes it to `known_hosts` with `StrictHostKeyChecking yes`. The private key lives only in user data and the encrypted state, beside the tunnel token. |
| PR-6 | **Promotion.** The production deploy releases only a commit that already has a successful staging deploy run whose release and ZAP steps succeeded; secrets come from the `production` environment (CEO approval, `main` only). The ZAP step fails on any High risk alert on the scanned host itself; High alerts on other hosts its pages load (Cloudflare's Turnstile challenge on 21 Dec 2026) are printed as warnings, since we cannot change those pages (`deploy/staging/zap-scan.sh`). |
| PR-7 | **No destructive apply.** The production infrastructure workflow has no destroy action, refuses a plan that deletes or replaces the server, its primary IP or the tunnel, and the server has delete and rebuild protection. Hetzner daily backups are on. |
| PR-8 | **O-3 break-glass.** Besides the provider console: Hetzner rescue system with the production admin key and a temporary firewall rule for one IP (`infra/production/README.md`), removed afterwards and checked by a no-change plan. **Accepted by the CEO on 20 Dec 2026** (production setup checklist, decision D5). |
| PR-9 | **Public customer host.** No Access in front of `cloud.<zone>`; the app's own controls (Turnstile, rate limits, Origin guard, webhook signatures) and Cloudflare's edge face the internet. The staff console keeps Access plus the staff sign-in. The pentest scope covers the public host. **Accepted by the CEO on 20 Dec 2026** (D5). |
| PR-10 | **Backups.** Hourly `mysqldump` plus `/etc/paxoficloud`, encrypted on the host with `age` to a public key whose private half stays offline (password manager), uploaded with curl SigV4 to a backup-only bucket; the bucket credentials reach curl on stdin, never argv; settings arrive through the agent's format-checked `backup-config` verb. A stolen backup, bucket token or host cannot read older backups. Restores are proven by the restore drill workflow (throwaway database, `audit:verify`, `ledger:verify`); the private key is a GitHub secret only for the duration of a drill. Residual: the bucket token can delete objects; R2 lifecycle keeps 7 days hourly and 35 days daily, and Hetzner backups are a second copy. |
| PR-11 | **Uptime.** A secretless scheduled check of the public health endpoint and certificate; a failure notifies by GitHub's failed-run email. An optional backup heartbeat alerts on a missed backup. |
| PR-12 | **A backup before every release (30 Dec 2026, asked for by the CEO).** The `deploy` action runs `backup-now` right before `release`, so a wrong migration loses minutes of data instead of up to an hour. It fails closed: a failed backup, or a server that does not say which release it runs, stops the deploy before anything changes. Only a server without a release passes without one. There is no way around it: when the backup bucket is down, an urgent fix waits until the bucket works. A `rollback` changes no table and takes none; a `restore` has just loaded one. Residual: what customers do between this backup and a restore is lost and must be checked against the registrars and gateways (§13). |

The CEO created the separate production credentials and accepted PR-8 and
PR-9 on 20 Dec 2026. Production was built and first released the same day,
with registrar writes off; the public launch stays planned for 13 Jan 2027.

### 10.1 Re-review against live production (20 Dec 2026)

This re-review was planned for before the first production deploy. The CEO
brought the build forward to 20 Dec, so it was done just after it, against
`main` at 23d7041, the Actions run history of 20 Dec and the production setup
checklist in the PKDMS. Registrar writes were off throughout, so no order or
payment depended on a control that this review found incomplete.

| ID | Finding | Action | Status |
|---|---|---|---|
| PR-R1 | PR-1 to PR-7 hold as built. The production deploy of eea064d ran in the `production` environment (CEO approval, `main` only) and promoted a commit whose staging deploy had passed earlier the same evening. | None. | Closed |
| PR-R2 | **PR-11 is not running.** Every scheduled run of *PaxofiCloud Production Uptime* on 20 Dec was skipped, because the repository variable `PRODUCTION_MONITOR` is not `on`. Until it is, nothing outside the host notices that production is down. | CEO sets `PRODUCTION_MONITOR` to `on` (PRODUCTION-GO-LIVE §5). | Open (CEO) |
| PR-R3 | **The schedule is slower than designed.** GitHub runs this repository's 5-minute schedule only every 4 to 5 hours (20 Dec: 00:53, 05:53, 11:35, 16:18, 20:11 UTC); scheduled workflows are best effort. Once on, PR-11 detects an outage within hours, not minutes. | Keep PR-11 as the certificate and readiness check, and add an independent outside monitor of `/health/ready` (1 to 5 minute interval, email alert) before the public launch. Choosing the service and its account is the CEO's. | Open (CEO) |
| PR-R4 | **No backup heartbeat.** `BACKUP_HEARTBEAT_URL` is not set, so a missed or failed hourly backup alerts nobody (PR-10). | Set it before the first real order (7 Jan). | Open (CEO) |
| PR-R5 | **No restore proven yet.** The first encrypted backup reached the backup bucket at 02:33 UTC on 20 Dec; the restore drill has not run. | Unchanged rule: no real order before a successful restore drill (planned 6 Jan). | Open |
| PR-R6 | **A host change had no restore path into production.** Replacing the server empties its database (PR-7 refuses such a plan). | §13: the `restore` action loads a named backup into a new, empty server. | Built 29 Dec 2026; still to be tried on the new production server before any customer uses it |
| PR-R7 | **Security updates without reboots.** cloud-init turns on unattended security upgrades, but nothing reboots the host, so kernel and core library fixes wait for a reboot. | Monthly reboot window in the runbook (Docker `live-restore` is on; services return with the host). | Closed by runbook |
| PR-R8 | **Credentials that expire or need rotation.** The production deploy's Access service token is created with a 90-day `duration` (`infra/production/main.tf`), so the one created on 20 Dec 2026 expires around 20 Mar 2027 and production deploys stop when it does. The infrastructure workflows have no action that replaces it (the code comment says "rotate by tainting", which needs a shell with the state). §7's manual 90-day rotation of the Hetzner API token also applies to the production token created on 20 Dec. | Before 1 Mar 2027: delete the token in Cloudflare and run the infrastructure workflow, which makes a new one (the pinned provider drops a token that is gone from the state; read in its source, 28 Dec 2026, not tried yet), on staging first; rotate the Hetzner token in the same window (runbook). Staging's token has the same limit. | Open (engineering, due 1 Mar 2027) |
| PR-R9 | **Release drift is expected.** `main` is two merged pull requests ahead of production (#292, #293); each reaches production only through PR-6. | None. | Closed |

## 11. Secrets, rotation and access (DEVOPS-03, 28 Dec 2026)

A review of every secret in the workflows, on the servers and in the admin
console. The register, the emergency steps and the access review are in
[SECRETS-AND-ACCESS.md](../engineering/SECRETS-AND-ACCESS.md), and
`SecretsRegisterTest` keeps it complete.

**Holds as designed.** Workflow tokens can only read the repository, apart from
CodeQL writing its results. Each environment has its own secrets behind the
CEO's approval. Provider and gateway keys are sealed on entry, encrypted at
rest, and opened only by the worker that uses them, plus the payment webhook
check for gateway keys. No secret is an argument, a log line or a file in the
repository.

**Gaps found**

| ID | Threat | Before SA-1 to SA-4 |
|---|---|---|
| SA-T1 | D: a provider or gateway key passes its review date, or the provider lets it run out, and orders or payments stop | The review date is only shown in the admin console. Only hosting server tokens warn staff (HO-78) |
| SA-T2 | I: a copy of the server's key files (a backup, a disk image) keeps opening the stored provider and gateway keys | The key ring supports a new key without downtime, but only by hand as root. For gateway keys the command that re-encrypts does not exist |
| SA-T3 | D: the deploy token runs out and deploys stop (PR-R8) | A date in this document |

**Design (approved by the CEO on 28 Dec 2026)**

| ID | Decision |
|---|---|
| SA-1 | **Reminders for every key.** Security Admins get an email 30, 14 and 7 days before the review date of each stored provider and gateway key, then daily from 3 days before until it is replaced, and a notice in the staff bell (the console has no attention card). The rules of HO-78 are reused. Emails name the provider and the date, never the key. |
| SA-2 | **Reminder for the deploy token.** The deploy workflow warns in its summary when the Access token has 21 days or less left, and fails nothing. |
| SA-3 | **New encryption key without root.** A deploy agent command, `rotate-keys provider` or `rotate-keys payments`, makes a new key next to the old one, restarts the workers, re-encrypts every stored key, checks that none is left on the old one, and only then removes the old one. If a step fails, both keys stay and nothing is lost. The workflow runs it with the CEO's approval, as every deploy. |
| SA-4 | **Re-encryption for gateway keys**, as `credentials:reencrypt` does for provider keys, run in the payments worker, the only place with both the key and the right to write. |
| SA-5 | **Order.** SA-3 changes the deploy agent, and a changed agent replaces the server. It must be merged before the production server is built in January, or it waits for a planned replacement. Staging's server is replaced too. |

**Addition (29 Dec 2026)**

| ID | Decision |
|---|---|
| SA-6 | **The deploy token is replaced by the workflow.** The action `renew-deploy-token` replaces only the Access token and the policy that admits it, and refuses any other plan. The new token is admitted before the old one is deleted, so deploys are not locked out. It needs the CEO's approval like every infrastructure run, and in production it runs from `main` only. The token keeps its 90 days. Before this, the token had to be deleted by hand first. Test: `infra/tests/renew-deploy-token-test.sh`, on the real code against a stand-in Cloudflare. |

**Not proposed.** Rotating database passwords, two-step keys, and the outbox and
intake key pairs from a workflow: they are reachable only from inside the
server, and after a break-in the server is rebuilt with new ones.

**Built (28 Dec 2026).** SA-1: `CredentialReviewReminders`, hourly in the
provider worker, which reads the dates of both tables and no key. SA-2: the
infrastructure output `deploy_access_expires_at`, read by both deploy workflows;
silent until the next infrastructure apply has stored it. SA-3: `rotate-keys` in
the deploy agent, workflow actions `new-provider-keys` and `new-payment-keys`.
SA-4: `payments:reencrypt`. Re-encryption keeps the day a key was set.

**Tests.** `CredentialReviewRemindersTest` (each day of the schedule, a replaced
key stops the emails, other environments ignored), `EmailTemplatesTest` and
`ProvisioningStaffAlertsTest` (once a day, provider and date only),
`CredentialsCliIntegrationTest` (gateway keys on their own ring),
`test-deploy-agent.sh` (refused arguments; a row that cannot be opened keeps
both keys and the next run finishes with the same new key; both payments
services get it; no key in the log). Not tested: a worker that does not come
back after the restart, and the whole path on a real server, which is to be
run on staging first.

## 12. Going back to the previous release (DEVOPS-02, 29 Dec 2026)

OPS-006 asks for a one-command rollback. Before this section the agent went back by itself
only when a new release failed its health check. A release that started well and
turned out to be wrong had no way back except a corrected release through staging.

**Gaps found**

| ID | Threat | Before |
|---|---|---|
| RB-T1 | D/T: a release passes its health check but charges, shows or registers something wrong, and keeps running while a fix is prepared | No command and no written steps. `release <older sha>` is no way back: once the newer release has migrated, the runner refuses the older one because an applied migration is missing from its files |
| RB-T2 | D: old code runs on a database it no longer understands | P-8 says migrations only add. That is no longer always true: 0095 removes the columns that older code reads, in the same release as the code that stopped using them. OPS-007 asks for two releases; no check enforces it. The automatic rollback has the same weakness, because the health check does not read those tables |
| RB-T3 | T: after going back, the worker repeats or misreads work that the newer release left half done, with real money or a registrar | Nothing pauses the workers |
| RB-T4 | E: a way to choose any older version would bring back a fixed security hole | Not possible today, and must stay so |

**Design (approved by the CEO on 29 Dec 2026)**

| ID | Decision |
|---|---|
| RB-1 | **One new agent command, `rollback`, with no arguments.** It goes only to the release recorded as `previous`, whose images and compose file the host already keeps. Nobody can choose a version (RB-T4). |
| RB-2 | **It never migrates.** It starts the previous containers on the current database, then runs the same health check as a release. If that fails, it starts the newer release again and reports failure. The runtime user's table rights (identity §6.22) are set to the older release's own policy first, because the newer one may have taken a right away; tables the older release does not know get no access. The automatic return after a failed release does the same. |
| RB-3 | **It refuses when the database has moved too far.** A migration that older code cannot live with carries the line `-- rollback: no`. The current release holds every applied file, so it is asked which of them the previous release lacks; one marked `no` stops the rollback before anything changes. The message says a corrected release is needed. |
| RB-4 | **A test decides which migrations need the mark.** A new migration that does more than create tables, add ordinary indexes or add columns older code can leave out must carry `-- rollback: no` or a `-- rollback: yes` with its reason, or CI fails. MIGRATIONS.md gains the two-release rule of OPS-007. Applied files cannot be edited, so for files without the line the same rule decides on the server: anything more than an addition stops the rollback. |
| RB-5 | **Real registrations and hosting changes go off first** in production and stay off. Staff check the open work, and the CEO turns them on again with the existing actions. Payments already made keep being recorded. |
| RB-6 | **Once only.** After a rollback there is no `previous`, so a second run cannot return to the bad release. The next normal release starts the count again. |
| RB-7 | **A `rollback` action in both deploy workflows**, with the CEO's approval as for every run, followed by the same outside checks as a release. The agent log records it. |
| RB-8 | **Order.** A changed agent replaces the server and empties its database (§8 of the maintenance runbook), so this must be merged before production is rebuilt in January. On staging it goes in with the replacement already planned, or it waits for the next one. |

**What remains.** The automatic return after a failed health check does not ask
the database first: the older release is still the better of two bad choices.
The DNS switch is not touched. Data the newer release wrote stays as it is. A security fix is
undone if it was part of the newer release, so the operator reads its notes first.
There is a short interruption, as with every release: containers are replaced,
not run side by side, although OPS-006 asks for no interruption.

**Tests.** `test-deploy-agent.sh` (real images): go back after a good release; a
second run is refused; a marked migration refuses it and changes nothing; a
previous release that does not start brings the newer one back; a right the
newer release took away is there again after going back; an argument is
refused; the switches are off afterwards. `RollbackSafetyTest` holds RB-4 and
`MigrateRollbackCheckCommandTest` RB-3. Not tested: the workflow action on a real
server. A run on staging comes before production.

## 13. Loading a backup into a new production server (DEVOPS-05, approved by the CEO 29 Dec 2026, built the same day)

NFR-003 asks for full service within 4 hours of losing the server. Backups are made
every hour (PR-10) and the drill proves that one can be read, but nothing loaded
one into a new server (PR-R6): that was hand work through break-glass.

**Threats**

| ID | Threat | Before this section |
|---|---|---|
| RS-T1 | D: the server is lost and hand work under pressure takes longer than 4 hours, or fails | Written steps only, never tried |
| RS-T2 | T: a restore overwrites a live database | No command exists |
| RS-T3 | I: the backup private key, which opens every backup, stays on the server or in GitHub | The key is in GitHub only during a drill |
| RS-T4 | T: a false or altered backup is loaded. Anyone can encrypt to the public key, so decrypting does not prove where a file came from | The drill checks checksums, which the file itself carries |
| RS-T5 | T/R: work done after the backup is done again: a domain registered twice, an email sent twice, a payment missing | Nothing pauses the workers |

**Design**

| ID | Decision |
|---|---|
| RS-1 | **One new agent command, `restore`, on a production host that has never had a release.** If a release is recorded or a database volume exists, it refuses and changes nothing (RS-T2). There is no option to force it. |
| RS-2 | **The backup is decrypted on the GitHub runner, as in the drill, and sent through the existing protected connection.** The private key never reaches the server. The CEO adds it for the run and deletes it straight after (RS-T3). The backup is loaded before the backup settings are delivered, so the hourly job cannot save a half-loaded database. |
| RS-3 | **The whole drill runs first, on the same file, in the same job.** Only a file that passes is sent. |
| RS-4 | **The CEO names the backup and approves the run.** The job prints its name, time, release and size first, and refuses a file whose own time does not match its name. The bucket's own write rights stay the control against a planted file; the audit chain and ledger checks must also pass (RS-T4). |
| RS-5 | **Only known files are accepted:** the list of key files in `/etc/paxoficloud`, by exact name, with mode 0600. No path, link or other name is unpacked. Each key file may hold only its own settings with plain values, because the server reads one of them with a shell. |
| RS-6 | **Everything real is off afterwards:** registrations, hosting changes, hosting deletions and DNS changes, and the mail and payments workers wait, also through later releases. Switch files inside the backup are not restored (RS-T5). |
| RS-7 | **Then a normal release** of the backup's own release or a newer one: it migrates, sets the table rights and runs the outside checks. |
| RS-8 | **A short written check before switching on:** compare domains with the registrars and payments with the gateways from the backup's time onwards, then start the two workers with `restore-finish` and turn the switches on with the existing actions. |
| RS-9 | **A `restore` action in the production deploy workflow,** and the runbook's step 6 is rewritten to use it. |
| RS-10 | **A failed load leaves the server empty,** by removing only what that run made, so it can be tried again. |

**What remains.** Emails that were waiting when the backup was made are sent when
the workers start, also if the old server had already sent them (at most one
hour's worth). Up to one hour of data is lost (the CEO's decision D4; NFR-002
asks for 15 minutes and stays open). Somebody with write access to the backup
bucket can still delete or withhold newer backups; the printed time shows how old
the loaded one is. They could also make up a whole backup that passes every
check (RS-T4), which is why the bucket's token is kept to the backup job. The DNS primary has its own backup and written steps (`infra/dns/README.md`).

**Order.** The agent reaches a server only when the server is built, so this
must be merged before production is rebuilt in January. It is tried in
`deploy/production/test-restore.sh` with real images, then once on the new production server
before any customer uses it, with the restore time written down against the 4 hours.

**Tests.** A backup made by the real backup script loads into an empty host and a
customer, a stored provider key and an audit entry are readable; refused on a host
with a release, on an existing volume, on a changed checksum, on an extra file
name and on staging; all switches are off and the workers wait afterwards.
