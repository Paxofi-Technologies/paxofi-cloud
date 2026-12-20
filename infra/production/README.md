# Production infrastructure (OpenTofu)

This directory creates the PaxofiCloud **production** environment: the same
design as staging (`infra/staging/README.md`, read it first) on **Hetzner
Cloud** in its own project, with DNS and edge protection on Cloudflare. The
application is released by **PaxofiCloud Production Deploy**
(`.github/workflows/deploy-production.yml`); the runtime is
`deploy/production/`. Design: `docs/security/THREAT-MODEL-DEPLOY-PIPELINE.md`
§10.

## What differs from staging

| | Staging | Production |
|---|---|---|
| Customer host | `cloud-staging.paxofi.com`, private (Access) | `cloud.paxofi.com`, **public** |
| Staff console | Access: staging viewers | `cloud-admin.paxofi.com`, Access: `PRODUCTION_STAFF_EMAILS`, then the app's staff sign-in |
| Server | `cpx22`, no backups | `cpx32` (override `PRODUCTION_SERVER_TYPE`), **Hetzner daily backups**, delete and rebuild protection |
| Outbound IPv4 | changes with the server | **fixed primary IP**, kept if the server is replaced: registrars and gateways allow-list it |
| Host SSH key | trusted on first use | generated here and **pinned** by CI (P-13) |
| Deploy agent | staging | same agent; cloud-init writes `/etc/paxoficloud-deploy/environment` = `production` (PR-1) |
| Workflow guard | none | `apply` refuses any plan that would replace or delete the server, its IP or the tunnel; there is no `destroy` action |
| Deploy | any commit on main | only a commit that already passed a full staging deploy (release and ZAP) |

## One-time setup (CEO)

Everything here needs accounts, money or company credentials, so it is the
CEO's to do. Use **new** credentials: nothing from staging is reused.

1. **Hetzner Cloud:** create a project `paxoficloud-production`, then Security →
   API tokens → Generate, permission **Read & Write**. This project holds
   nothing else. The server, its backups (+20 % of the server price) and the
   primary IPv4 are billed to it.
2. **Cloudflare:** a new API token with the same permissions as the staging
   one (`Zone:DNS:Edit` and `Zone:Zone:Read` on `paxofi.com`; account
   `Cloudflare Tunnel:Edit`, `Access: Apps and Policies:Edit`,
   `Access: Service Tokens:Edit`). A Turnstile widget for `cloud.paxofi.com`
   and `cloud-admin.paxofi.com`.
3. **Keys** (on your own computer; delete the private files after storing them):
   - deploy key: `ssh-keygen -t ed25519 -N '' -C paxoficloud-production-deploy -f deploy_key`
   - admin key for break-glass: `ssh-keygen -t ed25519 -C paxoficloud-production-admin`
     (keep the private half in the company password manager)
   - state passphrase: `openssl rand -base64 48` (store a copy in the password
     manager: losing it makes the state unreadable)
4. **GitHub → Settings → Environments → New environment `production`:**
   required reviewer = the CEO; deployment branches = `main` only. Then add:

   **Secrets:** `HCLOUD_TOKEN`, `CLOUDFLARE_API_TOKEN`, `TF_STATE_PASSPHRASE`,
   `STATE_S3_ACCESS_KEY_ID`, `STATE_S3_SECRET_ACCESS_KEY`, `STATE_S3_ENDPOINT`
   (the same R2 bucket as staging is fine: production uses its own state key
   and passphrase), `PCF_READ_TOKEN`, `PRODUCTION_DEPLOY_SSH_KEY`,
   `PRODUCTION_STAFF_EMAILS`, `PRODUCTION_FIRST_ADMIN_EMAIL`,
   `TURNSTILE_SECRET_KEY`, the email provider secrets (as on staging, for the
   production sending domain), and later `PRODUCTION_SIGN_IN_RESET_EMAIL` only
   when needed.

   **Variables:** `STATE_BUCKET`, `PRODUCTION_ADMIN_SSH_PUBLIC_KEY`,
   `PRODUCTION_DEPLOY_SSH_PUBLIC_KEY`, `PRODUCTION_FIRST_ADMIN_NAME`,
   `TURNSTILE_SITE_KEY`, `EMAIL_PROVIDER`, `EMAIL_FAILOVER_PROVIDER`.

5. **Backups** (PRODUCTION-GO-LIVE §5): a backup-only R2 bucket with lifecycle
   rules, its Object Read & Write token, an `age` key pair (public key in
   `BACKUP_AGE_RECIPIENT`, private key in the password manager), and
   optionally a heartbeat URL.

## Running

1. Actions → **PaxofiCloud Production Infrastructure** → `plan`, read it, then
   `apply`. Each run waits for the environment approval.
2. Read the fixed outbound IPv4 **locally** (never in the public log):
   `tofu output -raw egress_ipv4`, with the same backend and passphrase. Give it
   to each registrar and gateway that allow-lists API callers.
3. Deploy the commit to staging first; when that run is fully green, run
   **PaxofiCloud Production Deploy** with `deploy`, then `backup-now`, then
   `staff-bootstrap`. Run the restore drill before the first real order.
4. Continue with `docs/engineering/PRODUCTION-GO-LIVE.md`.

Never change these resources in the Hetzner or Cloudflare dashboards: the next
plan would show the drift. The exceptions are the break-glass steps below.

## Break-glass access (O-3)

Normal access is only the deploy agent through the tunnel. If the tunnel or the
host is broken and the agent cannot be reached:

1. **Hetzner console, read-only first:** Cloud Console → the server → Graphs
   and the console window show whether it is running and booting.
2. **Rescue system:** Cloud Console → the server → Rescue → enable with the
   production admin SSH key, then Power → Reset. The firewall still drops every
   inbound packet, so add **one** temporary inbound rule: TCP 22 from your own
   IP address only. `ssh root@<server IPv4>`, mount the disk
   (`mount /dev/sda1 /mnt`), read `/mnt/var/log/paxoficloud/deploy.log` and the
   Docker logs, copy out what is needed.
3. **Afterwards:** remove the temporary firewall rule, disable rescue, reboot,
   and run the infrastructure `plan`: it must show no changes. Record what was
   done in the incident log.

The application data is also in the hourly encrypted off-site backups, so a
lost host is restored onto a new one rather than repaired by hand.

## Changing the host after launch

A change to the cloud-init template or the deploy agent replaces the server,
which empties its database, so the workflow refuses to apply it. Do it as
planned maintenance: take and check a backup, lift delete protection on
purpose, apply, restore, verify. The procedure, with routine maintenance
(reboots, token rotation, restore drills), is the PKDMS page *PaxofiCloud
Production Server Maintenance (runbook)*. The deploy agent has no `restore`
verb yet, so the restore step is manual (threat model §10.1, PR-R6).
