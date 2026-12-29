# PaxofiCloud production: one Hetzner Cloud server reachable only through a
# Cloudflare Tunnel, the same design as staging (infra/staging,
# docs/security/THREAT-MODEL-DEPLOY-PIPELINE.md §10) with production
# differences:
#
#   - cloud.<zone>       -> tunnel -> nginx: the PUBLIC customer portal and API,
#                           and the gateway and email webhooks (no Access).
#   - cloud-admin.<zone> -> tunnel -> nginx: the staff console, behind
#                           Cloudflare Access (staff emails, one-time PIN) and
#                           then the app's own staff sign-in.
#   - cloud-ssh.<zone>   -> tunnel -> sshd on loopback, behind Access that
#                           admits only the production CI service token.
#   - The Hetzner firewall accepts NO inbound traffic; the host only dials out.
#   - A fixed primary IPv4 (kept if the server is replaced) for registrar and
#     gateway API allow-lists.
#   - Hetzner daily backups on, plus delete and rebuild protection.
#   - The host SSH key is generated here and pinned by CI (P-13).
#   - cloud-init marks the host as production for the deploy agent (PR-1).

locals {
  staff_emails = [for e in split(",", var.staff_emails) : lower(trimspace(e)) if trimspace(e) != ""]
  name         = "paxoficloud-production"
  labels       = { app = "paxoficloud", env = "production", managed-by = "opentofu" }
  account_id   = data.cloudflare_zone.this.account.id
  web_host     = "${var.hostname}.${var.zone_name}"
  admin_host   = "${var.hostname}-admin.${var.zone_name}"
  ssh_host     = "${var.hostname}-ssh.${var.zone_name}"
  # Pinned by digest; the same image CI uses to reach the host.
  cloudflared_image = "cloudflare/cloudflared@sha256:9b49eed8f62806d5d45ddf59ecefb5710429598ea6d3fcccd2af938f621b2b07"
}

data "cloudflare_zone" "this" {
  filter = {
    name = var.zone_name
  }
}

# --- Cloudflare Tunnel ------------------------------------------------------

resource "terraform_data" "host_generation" {
  input = "production-1"
}

resource "cloudflare_zero_trust_tunnel_cloudflared" "production" {
  account_id = local.account_id
  name       = "${local.name}-${terraform_data.host_generation.output}"
  config_src = "cloudflare"

  lifecycle {
    replace_triggered_by = [terraform_data.host_generation]
  }
}

resource "cloudflare_zero_trust_tunnel_cloudflared_config" "production" {
  account_id = local.account_id
  tunnel_id  = cloudflare_zero_trust_tunnel_cloudflared.production.id
  config = {
    ingress = [
      { hostname = local.web_host, service = "http://127.0.0.1:8080" },
      # cloudflared keeps the original Host header, which the admin API checks.
      { hostname = local.admin_host, service = "http://127.0.0.1:8080" },
      { hostname = local.ssh_host, service = "ssh://127.0.0.1:22" },
      { service = "http_status:404" },
    ]
  }
}

data "cloudflare_zero_trust_tunnel_cloudflared_token" "production" {
  account_id = local.account_id
  tunnel_id  = cloudflare_zero_trust_tunnel_cloudflared.production.id
}

resource "cloudflare_dns_record" "web" {
  zone_id = data.cloudflare_zone.this.zone_id
  name    = local.web_host
  type    = "CNAME"
  content = "${cloudflare_zero_trust_tunnel_cloudflared.production.id}.cfargotunnel.com"
  proxied = true
  ttl     = 1
  comment = "PaxofiCloud production customer portal (managed by OpenTofu; do not edit by hand)"
}

resource "cloudflare_dns_record" "admin" {
  zone_id = data.cloudflare_zone.this.zone_id
  name    = local.admin_host
  type    = "CNAME"
  content = "${cloudflare_zero_trust_tunnel_cloudflared.production.id}.cfargotunnel.com"
  proxied = true
  ttl     = 1
  comment = "PaxofiCloud production staff console, Access-protected (managed by OpenTofu)"
}

resource "cloudflare_dns_record" "ssh" {
  zone_id = data.cloudflare_zone.this.zone_id
  name    = local.ssh_host
  type    = "CNAME"
  content = "${cloudflare_zero_trust_tunnel_cloudflared.production.id}.cfargotunnel.com"
  proxied = true
  ttl     = 1
  comment = "PaxofiCloud production deploy SSH, Access-protected (managed by OpenTofu)"
}

# --- Cloudflare Access ------------------------------------------------------

resource "cloudflare_zero_trust_access_service_token" "deploy" {
  account_id = local.account_id
  name       = "${local.name}-deploy"
  duration   = "2160h" # 90 days; replaced by the action renew-deploy-token

  # The new token exists, and the policy admits it, before the old one goes.
  lifecycle {
    create_before_destroy = true
  }
}

resource "cloudflare_zero_trust_access_policy" "deploy" {
  account_id = local.account_id
  name       = "${local.name}-deploy-service-token"
  decision   = "non_identity"
  include = [
    { service_token = { token_id = cloudflare_zero_trust_access_service_token.deploy.id } },
  ]
}

# Deploy SSH: the CI service token only (D-01, D-12).
resource "cloudflare_zero_trust_access_application" "ssh" {
  account_id           = local.account_id
  name                 = "${local.name}-ssh"
  type                 = "self_hosted"
  domain               = local.ssh_host
  session_duration     = "15m"
  app_launcher_visible = false
  policies = [
    { id = cloudflare_zero_trust_access_policy.deploy.id, precedence = 1 },
  ]
}

# Staff console: listed staff (email one-time PIN), then the app's staff
# sign-in; the service token so the pipeline can verify a release.
resource "cloudflare_zero_trust_access_policy" "staff" {
  account_id = local.account_id
  name       = "${local.name}-staff"
  decision   = "allow"
  include    = [for email in local.staff_emails : { email = { email = email } }]
}

resource "cloudflare_zero_trust_access_application" "admin" {
  account_id           = local.account_id
  name                 = "${local.name}-admin"
  type                 = "self_hosted"
  domain               = local.admin_host
  session_duration     = "8h"
  app_launcher_visible = false
  policies = [
    { id = cloudflare_zero_trust_access_policy.deploy.id, precedence = 1 },
    { id = cloudflare_zero_trust_access_policy.staff.id, precedence = 2 },
  ]
}

# The customer host is public, so the webhooks need no Access bypass.

# --- Hetzner Cloud host ----------------------------------------------------

# P-13: the host's SSH key is made here, installed by cloud-init and pinned by
# the deploy workflow, so CI never trusts a host key on first use.
resource "tls_private_key" "host" {
  algorithm = "ED25519"
}

resource "hcloud_ssh_key" "admin" {
  name       = "${local.name}-admin"
  public_key = trimspace(var.admin_ssh_public_key)
  labels     = local.labels
}

# No rules: with a firewall attached and no inbound rule, Hetzner drops every
# inbound packet (P-12). The break-glass rescue path (README) adds a temporary
# rule by hand and removes it afterwards; the next plan shows any leftover.
resource "hcloud_firewall" "production" {
  name   = "${local.name}-no-inbound"
  labels = local.labels
}

# A fixed outbound IPv4: registrars and gateways allow-list it, and it
# survives a server replacement.
resource "hcloud_primary_ip" "ipv4" {
  name              = "${local.name}-ipv4"
  type              = "ipv4"
  location          = var.location
  auto_delete       = false
  delete_protection = true
  labels            = local.labels
}

locals {
  user_data = templatefile("${path.module}/cloud-init.yaml.tftpl", {
    tunnel_token          = data.cloudflare_zero_trust_tunnel_cloudflared_token.production.token
    cloudflared_image     = local.cloudflared_image
    deploy_ssh_public_key = trimspace(var.deploy_ssh_public_key)
    deploy_agent_gz_b64   = base64gzip(file("${path.module}/../../deploy/staging/host/paxoficloud-deploy"))
    backup_script_gz_b64  = base64gzip(file("${path.module}/../../deploy/production/host/paxoficloud-backup"))
    host_key_private      = tls_private_key.host.private_key_openssh
    host_key_public       = trimspace(tls_private_key.host.public_key_openssh)
  })
}

resource "hcloud_server" "production" {
  name                     = local.name
  server_type              = var.server_type
  location                 = var.location
  image                    = var.image
  labels                   = local.labels
  backups                  = true
  delete_protection        = true
  rebuild_protection       = true
  ssh_keys                 = [hcloud_ssh_key.admin.id]
  firewall_ids             = [hcloud_firewall.production.id]
  shutdown_before_deletion = true

  public_net {
    ipv4_enabled = true
    ipv4         = hcloud_primary_ip.ipv4.id
    ipv6_enabled = true
  }

  user_data = local.user_data

  lifecycle {
    # A changed host definition replaces the server and empties its database:
    # never in production without a restore plan. The plan shows it first, and
    # delete protection makes the apply fail until someone lifts it on purpose.
    ignore_changes = [image]

    precondition {
      condition     = length(local.user_data) <= 32768
      error_message = "Rendered cloud-init is over Hetzner's 32 KiB user-data limit; shrink the deploy agent or the template."
    }
  }
}
