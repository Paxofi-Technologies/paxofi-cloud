# Our DNS servers (ADR-003, THREAT-MODEL-DNS-SERVERS.md): the hidden primary
# and ns1 to ns3. What runs on them is in deploy/dns/. Changed only through
# the "PaxofiCloud DNS Servers" workflow, one server at a time (roll.sh).

locals {
  name    = "paxoficloud-dns"
  labels  = { app = "paxoficloud", env = "production", part = "dns", managed-by = "opentofu" }
  api_sub = "pdns-api"

  network_cidr = "10.77.0.0/16"
  subnet_cidr  = "10.77.0.0/24"
  app_ip       = "10.77.0.2"
  primary_ip   = "10.77.0.10"
  public_ips   = { ns1 = "10.77.0.11", ns2 = "10.77.0.12", ns3 = "10.77.0.13" }

  # NS-13: host updates on a different day for each server.
  update_day = { primary = "Sun", ns1 = "Mon", ns2 = "Wed", ns3 = "Fri" }

  # The production server's ID, or nothing while it does not exist.
  production_ids = [for s in data.hcloud_servers.all.servers : s.id if s.name == var.production_server_name]

  # The files each role gets, from deploy/dns.
  source_dir   = "${path.module}/../../deploy/dns"
  common_files = ["host/up.sh", "host/nftables-common.nft"]
  role_files = {
    primary = concat(local.common_files, ["host/nftables-primary.nft", "host/backup.sh"], [for f in fileset(local.source_dir, "primary/*") : f])
    public  = concat(local.common_files, ["host/nftables-public.nft"], [for f in fileset(local.source_dir, "public/*") : f])
  }
  files = {
    for role, names in local.role_files : role => {
      for f in names : f => { content = base64gzip(file("${local.source_dir}/${f}")), mode = endswith(f, ".sh") ? "0755" : "0644" }
    }
  }
}

data "cloudflare_zone" "this" {
  filter = {
    name = var.zone_name
  }
}

# Empty while production is not built: the DNS servers do not need it to run.
data "hcloud_servers" "all" {}

# The administrator key already in the project; without one Hetzner would email
# a root password. SSH itself is off (NS-2).
data "hcloud_ssh_key" "admin" {
  name = "${var.production_server_name}-admin"
}

# --- Private network --------------------------------------------------------

resource "hcloud_network" "dns" {
  name              = local.name
  ip_range          = local.network_cidr
  delete_protection = true
  labels            = local.labels
}

resource "hcloud_network_subnet" "dns" {
  network_id   = hcloud_network.dns.id
  type         = "cloud"
  network_zone = "eu-central"
  ip_range     = local.subnet_cidr
}

# The production server joins with a fixed address, the only one the API accepts.
# Built first without it, the next run adds it. Once joined, a run that finds no
# production server would remove this and is refused (NS-10).
resource "hcloud_server_network" "production" {
  count     = length(local.production_ids) > 0 ? 1 : 0
  server_id = local.production_ids[0]
  subnet_id = hcloud_network_subnet.dns.id
  ip        = local.app_ip
}

# --- Secrets (encrypted state only) -----------------------------------------

# One generated key per secret, used only as 256 bits of randomness: the secret
# is its SHA-256. This needs no provider beyond the ones production uses.
resource "tls_private_key" "secret" {
  for_each    = toset(["tsig", "db", "db_root"])
  algorithm   = "ECDSA"
  ecdsa_curve = "P256"
}

resource "tls_private_key" "ca" {
  algorithm   = "ECDSA"
  ecdsa_curve = "P256"
}

resource "tls_self_signed_cert" "ca" {
  private_key_pem       = tls_private_key.ca.private_key_pem
  is_ca_certificate     = true
  validity_period_hours = 87600 # 10 years
  allowed_uses          = ["cert_signing"]

  subject {
    common_name = "PaxofiCloud DNS API CA"
  }
}

resource "tls_private_key" "api" {
  algorithm   = "ECDSA"
  ecdsa_curve = "P256"
}

resource "tls_cert_request" "api" {
  private_key_pem = tls_private_key.api.private_key_pem
  dns_names       = ["${local.api_sub}.${var.zone_name}"]

  subject {
    common_name = "${local.api_sub}.${var.zone_name}"
  }
}

resource "tls_locally_signed_cert" "api" {
  cert_request_pem      = tls_cert_request.api.cert_request_pem
  ca_private_key_pem    = tls_private_key.ca.private_key_pem
  ca_cert_pem           = tls_self_signed_cert.ca.cert_pem
  validity_period_hours = 26280 # 3 years; renewed by the first run in the last 6 months
  early_renewal_hours   = 4380
  allowed_uses          = ["server_auth", "digital_signature"]
}

# --- Addresses (NS-14: they outlive the servers) ----------------------------

resource "hcloud_primary_ip" "ipv4" {
  for_each          = var.public_locations
  name              = "${local.name}-${each.key}-ipv4"
  type              = "ipv4"
  location          = each.value
  auto_delete       = false
  delete_protection = true
  labels            = local.labels
}

resource "hcloud_primary_ip" "ipv6" {
  for_each          = var.public_locations
  name              = "${local.name}-${each.key}-ipv6"
  type              = "ipv6"
  location          = each.value
  auto_delete       = false
  delete_protection = true
  labels            = local.labels
}

# The API's private host name. It points at a private address: useless from
# outside, but the provider worker needs a real DNS answer (it ignores hosts files).
resource "cloudflare_dns_record" "api" {
  zone_id = data.cloudflare_zone.this.zone_id
  name    = "${local.api_sub}.${var.zone_name}"
  type    = "A"
  content = local.primary_ip
  proxied = false
  ttl     = 300
  comment = "PowerDNS API on the private network (managed by OpenTofu, infra/dns)"
}

# --- Firewalls (NS-1) -------------------------------------------------------

# No rules: nothing from the internet reaches the primary.
resource "hcloud_firewall" "primary" {
  name   = "${local.name}-primary-no-inbound"
  labels = local.labels
}

resource "hcloud_firewall" "public" {
  name   = "${local.name}-public"
  labels = local.labels

  dynamic "rule" {
    for_each = toset(["udp", "tcp"])
    content {
      direction  = "in"
      protocol   = rule.value
      port       = "53"
      source_ips = ["0.0.0.0/0", "::/0"]
    }
  }
}

# --- The hidden primary -----------------------------------------------------

# The database lives here, so the server can be replaced without losing it.
resource "hcloud_volume" "primary" {
  name              = "${local.name}-primary"
  location          = var.primary_location
  size              = 10
  format            = "ext4"
  delete_protection = true
  labels            = local.labels
}

locals {
  primary_env = join("\n", [
    "ROLE=primary",
    "PRIVATE_IP=${local.primary_ip}",
    "APP_PRIVATE_IP=${local.app_ip}",
    "PUBLIC_SERVERS=${join(" ", values(local.public_ips))}",
    "API_KEY=${var.api_key}",
    "TSIG_SECRET=${base64sha256(tls_private_key.secret["tsig"].private_key_pem)}",
    "DB_PASSWORD=${sha256(tls_private_key.secret["db"].private_key_pem)}",
    "DB_ROOT_PASSWORD=${sha256(tls_private_key.secret["db_root"].private_key_pem)}",
    "DATA_DIR=/var/lib/paxofi-dns",
    "TLS_DIR=/opt/paxofi-dns/tls",
    "VOLUME_DEVICE=/dev/disk/by-id/scsi-0HC_Volume_${hcloud_volume.primary.id}",
    "BACKUP_S3_ENDPOINT=${var.backup.endpoint}",
    "BACKUP_S3_BUCKET=${var.backup.bucket}",
    "BACKUP_S3_ACCESS_KEY_ID=${var.backup.access_key_id}",
    "BACKUP_S3_SECRET_ACCESS_KEY=${var.backup.secret_access_key}",
    "BACKUP_AGE_RECIPIENT=${var.backup.age_recipient}",
  ])

  primary_user_data = templatefile("${path.module}/cloud-init.yaml.tftpl", {
    role       = "primary"
    files      = local.files.primary
    env        = local.primary_env
    tls        = { "api.crt" = tls_locally_signed_cert.api.cert_pem, "api.key" = tls_private_key.api.private_key_pem }
    update_day = local.update_day.primary
  })

  public_user_data = {
    for ns, ip in local.public_ips : ns => templatefile("${path.module}/cloud-init.yaml.tftpl", {
      role  = "public"
      files = local.files.public
      env = join("\n", [
        "ROLE=public",
        "PRIVATE_IP=${ip}",
        "PRIMARY_IP=${local.primary_ip}",
        "PUBLIC_IPV4=${hcloud_primary_ip.ipv4[ns].ip_address}",
        # Hetzner configures the first address of the server's /64.
        "PUBLIC_IPV6=${cidrhost(hcloud_primary_ip.ipv6[ns].ip_network, 1)}",
        "TSIG_SECRET=${base64sha256(tls_private_key.secret["tsig"].private_key_pem)}",
      ])
      tls        = {}
      update_day = local.update_day[ns]
    })
  }
}

resource "hcloud_server" "primary" {
  name         = "${local.name}-primary"
  server_type  = var.server_type
  location     = var.primary_location
  image        = var.image
  labels       = local.labels
  ssh_keys     = [data.hcloud_ssh_key.admin.id]
  firewall_ids = [hcloud_firewall.primary.id]
  user_data    = local.primary_user_data
  # roll.sh also shuts it down before the plan detaches the volume, which
  # OpenTofu does before it deletes the server.
  shutdown_before_deletion = true

  public_net {
    ipv4_enabled = true
    ipv6_enabled = true
  }

  network {
    network_id = hcloud_network.dns.id
    ip         = local.primary_ip
    alias_ips  = []
  }

  depends_on = [hcloud_network_subnet.dns]

  lifecycle {
    # A change to deploy/dns or a secret never rebuilds a server by itself: a
    # rebuild deletes the server first, and its location may have none left
    # to sell. Rebuilds are asked for by name in the workflow (`rebuild`).
    # Delete protection is set by hand in the Hetzner Console and left alone.
    ignore_changes = [image, user_data, delete_protection, rebuild_protection]

    precondition {
      condition     = length(local.primary_user_data) <= 32768
      error_message = "Rendered cloud-init is over Hetzner's 32 KiB user-data limit."
    }
  }
}

resource "hcloud_volume_attachment" "primary" {
  volume_id = hcloud_volume.primary.id
  server_id = hcloud_server.primary.id
  automount = false
}

# --- The public name servers ------------------------------------------------

resource "hcloud_server" "public" {
  for_each                 = var.public_locations
  name                     = "${local.name}-${each.key}"
  server_type              = var.server_type
  location                 = each.value
  image                    = var.image
  labels                   = local.labels
  ssh_keys                 = [data.hcloud_ssh_key.admin.id]
  firewall_ids             = [hcloud_firewall.public.id]
  user_data                = local.public_user_data[each.key]
  shutdown_before_deletion = true

  public_net {
    ipv4_enabled = true
    ipv4         = hcloud_primary_ip.ipv4[each.key].id
    ipv6_enabled = true
    ipv6         = hcloud_primary_ip.ipv6[each.key].id
  }

  network {
    network_id = hcloud_network.dns.id
    ip         = local.public_ips[each.key]
    alias_ips  = []
  }

  depends_on = [hcloud_network_subnet.dns]

  lifecycle {
    # As for the primary: rebuilt only when asked for by name; protection by hand.
    ignore_changes = [image, user_data, delete_protection, rebuild_protection]

    precondition {
      condition     = length(local.public_user_data[each.key]) <= 32768
      error_message = "Rendered cloud-init is over Hetzner's 32 KiB user-data limit."
    }
  }
}
