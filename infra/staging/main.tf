# PaxofiCloud staging: one Hetzner Cloud server reachable only through a Cloudflare
# Tunnel (docs/security/THREAT-MODEL-DEPLOY-PIPELINE.md, option B).
#
# Exposure model:
#   - The Hetzner Cloud firewall accepts NO inbound traffic (P-12). cloudflared on the
#     host dials out to Cloudflare; the origin IP is useless to an attacker.
#   - cloud-staging.<zone>      -> tunnel -> nginx on 127.0.0.1:8080
#   - cloud-staging-admin.<zone> -> tunnel -> the same nginx; the staff admin
#     console and /admin-api (identity threat model §6.18, §6.19). Same email
#     gate as the web host in front of the passkey sign-in.
#   - cloud-staging-ssh.<zone>  -> tunnel -> sshd on 127.0.0.1:22, behind a
#     Cloudflare Access policy that admits only the CI service token (D-01).
#   - The deploy user can only run the deploy agent (P-4). The Hetzner Cloud
#     console is the break-glass path.

locals {
  allowed_emails = [for e in split(",", var.staging_allowed_emails) : lower(trimspace(e)) if trimspace(e) != ""]
  name           = "paxoficloud-staging"
  labels         = { app = "paxoficloud", env = "staging", managed-by = "opentofu" }
  account_id     = data.cloudflare_zone.this.account.id
  web_host       = "${var.hostname}.${var.zone_name}"
  ssh_host       = "${var.hostname}-ssh.${var.zone_name}"
  admin_host     = "${var.hostname}-admin.${var.zone_name}"
  # Pinned by digest; the same image is used by CI to reach the host.
  cloudflared_image = "cloudflare/cloudflared@sha256:9b49eed8f62806d5d45ddf59ecefb5710429598ea6d3fcccd2af938f621b2b07"
}

data "cloudflare_zone" "this" {
  filter = {
    name = var.zone_name
  }
}

# --- Cloudflare Tunnel ------------------------------------------------------

# Bumping the host generation gives the tunnel a new identity, so a previous
# server that is still running can no longer answer for staging (moved from
# Vultr to Hetzner Cloud, Dec 2026).
resource "terraform_data" "host_generation" {
  input = "hetzner-1"
}

resource "cloudflare_zero_trust_tunnel_cloudflared" "staging" {
  account_id = local.account_id
  name       = "${local.name}-${terraform_data.host_generation.output}"
  config_src = "cloudflare"

  lifecycle {
    replace_triggered_by = [terraform_data.host_generation]
  }
}

resource "cloudflare_zero_trust_tunnel_cloudflared_config" "staging" {
  account_id = local.account_id
  tunnel_id  = cloudflare_zero_trust_tunnel_cloudflared.staging.id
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

data "cloudflare_zero_trust_tunnel_cloudflared_token" "staging" {
  account_id = local.account_id
  tunnel_id  = cloudflare_zero_trust_tunnel_cloudflared.staging.id
}

resource "cloudflare_dns_record" "web" {
  zone_id = data.cloudflare_zone.this.zone_id
  name    = local.web_host
  type    = "CNAME"
  content = "${cloudflare_zero_trust_tunnel_cloudflared.staging.id}.cfargotunnel.com"
  proxied = true
  ttl     = 1
  comment = "PaxofiCloud staging web (managed by OpenTofu; do not edit by hand)"
}

resource "cloudflare_dns_record" "admin" {
  zone_id = data.cloudflare_zone.this.zone_id
  name    = local.admin_host
  type    = "CNAME"
  content = "${cloudflare_zero_trust_tunnel_cloudflared.staging.id}.cfargotunnel.com"
  proxied = true
  ttl     = 1
  comment = "PaxofiCloud staging staff admin console, Access-protected (managed by OpenTofu)"
}

resource "cloudflare_dns_record" "ssh" {
  zone_id = data.cloudflare_zone.this.zone_id
  name    = local.ssh_host
  type    = "CNAME"
  content = "${cloudflare_zero_trust_tunnel_cloudflared.staging.id}.cfargotunnel.com"
  proxied = true
  ttl     = 1
  comment = "PaxofiCloud staging deploy SSH, Access-protected (managed by OpenTofu)"
}

# --- Cloudflare Access: only the CI service token reaches SSH (D-01, D-12) --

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

# --- Cloudflare Access: staging web is private ------------------------------
# Only the listed people (email one-time PIN) can open the site. The deploy
# service token may too, so the pipeline can verify a release end to end.

resource "cloudflare_zero_trust_access_policy" "staging_viewers" {
  account_id = local.account_id
  name       = "${local.name}-viewers"
  decision   = "allow"
  include    = [for email in local.allowed_emails : { email = { email = email } }]
}

resource "cloudflare_zero_trust_access_application" "web" {
  account_id           = local.account_id
  name                 = "${local.name}-web"
  type                 = "self_hosted"
  domain               = local.web_host
  session_duration     = "24h"
  app_launcher_visible = false
  policies = [
    { id = cloudflare_zero_trust_access_policy.deploy.id, precedence = 1 },
    { id = cloudflare_zero_trust_access_policy.staging_viewers.id, precedence = 2 },
  ]
}

# Provider webhooks cannot sign in to Access, so exactly these paths bypass
# it; nothing else on the host does (a more specific path wins in Access).
# Gateways (payments threat model PY-7, PY-18): the app checks the gateway's
# signature before reading the body; nginx accepts only POST up to 64 KiB and
# sends it to payments-web alone. Email delivery reports (email threat model
# E-15, M-19): the app checks the provider's token or signature first and
# answers 404 while no secret is set; nginx accepts only POST up to 64 KiB.
resource "cloudflare_zero_trust_access_policy" "webhooks" {
  account_id = local.account_id
  name       = "${local.name}-webhooks-bypass"
  decision   = "bypass"
  include    = [{ everyone = {} }]
}

resource "cloudflare_zero_trust_access_application" "webhooks" {
  for_each             = toset(["paystack", "flutterwave", "email/brevo", "email/postmark", "email/resend"])
  account_id           = local.account_id
  name                 = "${local.name}-webhook-${replace(each.key, "/", "-")}"
  type                 = "self_hosted"
  domain               = "${local.web_host}/webhooks/${each.key}"
  session_duration     = "15m"
  app_launcher_visible = false
  policies = [
    { id = cloudflare_zero_trust_access_policy.webhooks.id, precedence = 1 },
  ]
}

# The staff admin console: the same viewers, then a passkey sign-in in the app.
resource "cloudflare_zero_trust_access_application" "admin" {
  account_id           = local.account_id
  name                 = "${local.name}-admin"
  type                 = "self_hosted"
  domain               = local.admin_host
  session_duration     = "8h"
  app_launcher_visible = false
  policies = [
    { id = cloudflare_zero_trust_access_policy.deploy.id, precedence = 1 },
    { id = cloudflare_zero_trust_access_policy.staging_viewers.id, precedence = 2 },
  ]
}

# --- Hetzner Cloud host ----------------------------------------------------

resource "hcloud_ssh_key" "admin" {
  name       = "${local.name}-admin"
  public_key = trimspace(var.admin_ssh_public_key)
  labels     = local.labels
}

# No rules: with a firewall attached and no inbound rule, Hetzner drops every
# inbound packet. Outbound is unrestricted (the host only dials out).
resource "hcloud_firewall" "staging" {
  name   = "${local.name}-no-inbound"
  labels = local.labels
}

# The deploy agent ships gzip+base64 (cloud-init `gz+b64`): Hetzner caps
# user data at 32 KiB, and the plain agent with YAML indentation exceeds it.
locals {
  user_data = templatefile("${path.module}/cloud-init.yaml.tftpl", {
    tunnel_token          = data.cloudflare_zero_trust_tunnel_cloudflared_token.staging.token
    cloudflared_image     = local.cloudflared_image
    deploy_ssh_public_key = trimspace(var.deploy_ssh_public_key)
    deploy_agent_gz_b64   = base64gzip(file("${path.module}/../../deploy/staging/host/paxoficloud-deploy"))
    # The compose file ships inside each release's php image (deploy threat
    # model P-14), so a container change is a deploy, not a new server.
  })
}

resource "hcloud_server" "staging" {
  name         = local.name
  server_type  = var.server_type
  location     = var.location
  image        = var.image
  labels       = local.labels
  backups      = false
  ssh_keys     = [hcloud_ssh_key.admin.id]
  firewall_ids = [hcloud_firewall.staging.id]

  # IPv4 is needed for outbound calls to IPv4-only APIs (registrars, gateways).
  public_net {
    ipv4_enabled = true
    ipv6_enabled = true
  }

  user_data = local.user_data

  lifecycle {
    # A changed host definition (user_data) replaces the server; the plan shows
    # it before anyone approves the apply. New image builds never do.
    ignore_changes = [image]

    # Hetzner refuses user data over 32 KiB only at apply time, after the
    # plan was approved; fail the plan instead.
    precondition {
      condition     = length(local.user_data) <= 32768
      error_message = "Rendered cloud-init is over Hetzner's 32 KiB user-data limit; shrink the deploy agent or the template."
    }
  }
}
