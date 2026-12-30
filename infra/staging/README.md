# Staging infrastructure (OpenTofu)

This directory creates the PaxofiCloud **staging** environment. Staging runs on
**Hetzner Cloud** (primary provider since Dec 2026; it ran on Vultr before),
with DNS and edge protection on Cloudflare. It provisions the host and the Cloudflare Tunnel; the application
is released by the **PaxofiCloud Staging Deploy** workflow
(`.github/workflows/deploy-staging.yml`, design in
`docs/security/THREAT-MODEL-DEPLOY-PIPELINE.md`, option B).

## What it creates

| Resource | Purpose |
|---|---|
| `hcloud_server.staging` | Ubuntu 24.04 server (default type `cpx22`: 2 AMD vCPU, 4 GB RAM, 80 GB; location `nbg1`; override with the `staging` environment variables `STAGING_SERVER_TYPE` and `STAGING_LOCATION` if a type is out of stock; a location is `nbg1`, `fsn1` or `hel1`, and a new location, or a smaller disk, means a new, empty server), IPv4 and IPv6, configured by `cloud-init.yaml.tftpl`: Docker, `cloudflared` and the deploy agent (the runtime `compose.yaml` ships inside each release's php image; deploy threat model P-14) |
| `hcloud_firewall.staging` | **No rules: with a firewall attached, Hetzner drops every inbound packet.** The host only dials out. |
| `hcloud_ssh_key.admin` | Admin public key on the server record (break-glass via the Hetzner Cloud console only; sshd listens on loopback) |
| `terraform_data.host_generation` | Bumping it gives the tunnel a new identity, so a previous server that is still running cannot answer for staging |
| `cloudflare_zero_trust_tunnel_cloudflared.staging` + `_config` | Outbound-only tunnel: `cloud-staging.<zone>` → Nginx on `127.0.0.1:8080`; `cloud-staging-ssh.<zone>` → sshd on `127.0.0.1:22`; everything else 404 |
| `cloudflare_dns_record.web` / `.ssh` | Proxied CNAMEs to the tunnel (no origin IP is ever published) |
| `cloudflare_zero_trust_access_application.ssh` + policy + service token | Only the CI service token (90-day expiry) can open the SSH hostname |
| `cloudflare_zero_trust_access_application.web` + viewers policy | The staging site is private: only addresses in `STAGING_ALLOWED_EMAILS` (email one-time PIN) and the CI service token can open it |

The hostname must be one label deep (`cloud-staging`, not `staging.cloud`).
Cloudflare's free Universal SSL covers only `*.<zone>`, and the variable
validation enforces this.

## Security model

- **No inbound ports.** The firewall drops everything; `cloudflared` connects
  out to Cloudflare. The origin IP is useless to an attacker, and the
  Cloudflare WAF, rate limits and TLS policy cannot be bypassed.
- **Deploy access** goes SSH → Cloudflare Access (service token only) → tunnel →
  sshd on loopback. The `deploy` user's key is restricted to a forced command,
  `/usr/local/sbin/paxoficloud-deploy`, which accepts only `load`, `release
  <sha>` and `status`. No shell, TTY or forwarding. The Hetzner Cloud console is
  the break-glass path.
- **Host hardening (cloud-init):**
  - root login and password authentication off; `AllowUsers deploy`
  - unattended security upgrades
  - containers cannot reach the cloud metadata address (`DOCKER-USER` drop), so
    the tunnel token in user data stays out of reach
  - Docker with `no-new-privileges` and bounded logs
  - kernel network hardening
- **State is encrypted client-side** (OpenTofu `encryption`, PBKDF2 + AES-GCM,
  `enforced = true`). The state bucket never sees resource IDs, IPs or the
  instance's generated root password in clear text. Plans are encrypted the same way.
- **Supply chain:**
  - The OpenTofu binary is verified by SHA-256 in CI.
  - Providers are pinned in `.terraform.lock.hcl` (`h1:` and `zh:` hashes; the `zh:` values match the providers' published `SHA256SUMS`).
  - CI runs `tofu init -lockfile=readonly`.
- **Credentials:**
  - All credentials are GitHub **Environment** secrets on `staging`, which requires the CEO's approval before any plan or apply runs.
  - The Hetzner token is a Read & Write API token of a dedicated `paxoficloud-staging` project that holds nothing else, so it cannot touch production.
  - The Cloudflare token is scoped to `Zone:DNS:Edit` and `Zone:Zone:Read` on one zone, plus account-level `Cloudflare Tunnel:Edit`, `Access: Apps and Policies:Edit` and `Access: Service Tokens:Edit`.
  - The production app will use separate keys.

## One-time setup (GitHub → Settings → Environments → `staging`)

**Secrets**

| Name | Value |
|---|---|
| `HCLOUD_TOKEN` | Hetzner Cloud API token: Cloud Console → project `paxoficloud-staging` → Security → API tokens → Generate, permission **Read & Write** |
| `CLOUDFLARE_API_TOKEN` | Token with `Zone:DNS:Edit` + `Zone:Zone:Read` on the zone, and account `Cloudflare Tunnel:Edit`, `Access: Apps and Policies:Edit`, `Access: Service Tokens:Edit` |
| `STAGING_DEPLOY_SSH_KEY` | Private half of the deploy key (used only by the deploy workflow) |
| `STAGING_ALLOWED_EMAILS` | Comma-separated emails allowed to open the staging site, e.g. `a@example.com,b@example.com`. A secret so addresses stay out of the public logs. Requires **One-time PIN** under Zero Trust → Settings → Authentication → Login methods. |
| `TF_STATE_PASSPHRASE` | Random passphrase, ≥ 32 characters (e.g. `openssl rand -base64 32`). **Store a copy in the company password manager.** Losing it makes the state unreadable. |
| `STATE_S3_ACCESS_KEY_ID` | Access key for the state bucket |
| `STATE_S3_SECRET_ACCESS_KEY` | Secret key for the state bucket |
| `STATE_S3_ENDPOINT` | S3 endpoint: R2 `https://<account-id>.r2.cloudflarestorage.com`. A secret so the account ID is masked in public logs. |

**Variables** (not secret)

| Name | Value |
|---|---|
| `STATE_BUCKET` | Bucket name, e.g. `paxoficloud-tfstate` |
| `STAGING_ADMIN_SSH_PUBLIC_KEY` | An `ssh-ed25519 …` public key (`ssh-keygen -t ed25519 -C paxoficloud-staging`) |
| `STAGING_DEPLOY_SSH_PUBLIC_KEY` | Public half of the deploy key: `ssh-keygen -t ed25519 -N '' -C paxoficloud-staging-deploy -f deploy_key`. Put `deploy_key` in the secret above, then delete both local files. |

**State bucket:** Cloudflare R2's free tier is enough.
1. Create a private bucket.
2. Create an R2 API token with **Object Read & Write** on that bucket only.

## Moving from Vultr to Hetzner (Dec 2026, one time)

1. Hetzner Cloud Console: create a project `paxoficloud-staging`, then Security
   → API tokens → **Generate API token**, permission **Read & Write**.
2. GitHub → Settings → Environments → `staging`: add the secret `HCLOUD_TOKEN`
   with that token. Delete the old `VULTR_API_KEY` secret (and the variable
   `STAGING_VULTR_PLAN` if it exists).
3. **Delete the old Vultr instance** in the Vultr console first, so it cannot
   keep answering for staging and stops any charges. OpenTofu will only forget
   it; it never calls Vultr.
4. Run **PaxofiCloud Staging Infrastructure** with `plan`. Expect: the Hetzner
   SSH key, firewall and server **created**; the tunnel **replaced or renamed**
   with its config, token and DNS records **updated**. Before the plan, the step
   "Forget the old Vultr host" removes the three Vultr entries from the state
   without contacting Vultr. Then run `apply`.
5. Run **PaxofiCloud Staging Deploy**, then `staff-bootstrap` and the usual
   first-run setup. The new server starts with an empty database: load the
   catalogue settings file (Domain extensions → Back up catalogue settings)
   and re-enter the provider and payment keys.

## Running

GitHub → Actions → **PaxofiCloud Staging Infrastructure** → **Run workflow**.

1. Run `plan` first and read the plan in the job log.
2. Run `apply`. Each run waits for the environment approval. Changing the
   cloud-init template or the deploy agent replaces the server; staging data
   does not survive that, by design. `deploy/staging/compose.yaml` is not part
   of the instance any more: a container change is an ordinary deploy.
3. Release the application: Actions → **PaxofiCloud Staging Deploy** → Run
   workflow on `main`. It builds the images, smoke-tests them, streams them to
   the host and runs `release`, which migrates, starts, health-checks and rolls
   back automatically on failure.
4. To switch staging off and stop paying for the server, run `destroy` and type
   `destroy-staging` in the confirmation box. This removes the server, its
   firewall, the tunnel, the Access application and token, the SSH key and the
   DNS records. Run `apply` again to bring it back.

Never delete or change these resources in the Hetzner or Cloudflare dashboards.
OpenTofu would then hold a stale record of them. If something was deleted by
hand, run `destroy` (or `apply`) and the next run reconciles the state.

**Public logs.** This repository is public, so workflow logs are public. Plan and apply print only resource addresses, actions and the summary line, never attribute values such as the origin IP. If a plan needs closer inspection, an operator runs it locally with the same credentials.

Pull requests that touch `infra/` run `fmt` and `validate` only. Those runs have no credentials and don't touch the state.

## Local validation

```sh
cd infra/staging
TF_VAR_state_passphrase=validate-only-placeholder TF_VAR_hcloud_token=x \
  tofu init -backend=false && tofu validate
```
