# Offline checks with made-up providers: `tofu test`. No server is created.
mock_provider "hcloud" {
  mock_resource "hcloud_primary_ip" {
    defaults = {
      id         = "1001"
      ip_address = "192.0.2.10"
      ip_network = "2001:db8:1::/64"
    }
  }
  mock_resource "hcloud_network" {
    defaults = { id = "1002" }
  }
  mock_resource "hcloud_network_subnet" {
    defaults = { id = "1002-10.77.0.0/24" }
  }
  mock_resource "hcloud_volume" {
    defaults = { id = "1003" }
  }
  mock_resource "hcloud_server" {
    defaults = { id = "1004" }
  }
  mock_resource "hcloud_firewall" {
    defaults = { id = "1005" }
  }
  mock_data "hcloud_servers" {
    # Every attribute must be named; only the ID and name are read.
    defaults = {
      servers = [{
        id                 = 1006
        name               = "paxoficloud-production"
        backup_window      = null
        backups            = null
        datacenter         = null
        delete_protection  = null
        firewall_ids       = null
        image              = null
        ipv4_address       = null
        ipv6_address       = null
        ipv6_network       = null
        iso                = null
        labels             = null
        location           = null
        network            = null
        placement_group_id = null
        primary_disk_size  = null
        rebuild_protection = null
        rescue             = null
        server_type        = null
        status             = null
      }]
    }
  }
}
mock_provider "cloudflare" {}
# The real one: it makes keys offline, so sizes and certificates are realistic.
provider "tls" {}

variables {
  state_passphrase = "validate-only-placeholder-not-a-real-passphrase"
  hcloud_token     = "placeholder"
  api_key          = "placeholder-placeholder-placeholder-placeholder"
  backup = {
    endpoint          = "https://account.example.com"
    bucket            = "dns-backups"
    access_key_id     = "ABCDEFGHIJKLMNOP"
    secret_access_key = "abcdefghijklmnopqrstuvwxyz"
    age_recipient     = "age1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq"
  }
}

# The DNS servers can be built first; the API then still accepts only the
# address kept for production, which no other server has.
run "before_production_exists" {
  override_data {
    target = data.hcloud_servers.all
    values = {
      servers = [{
        id                 = 1005
        name               = "another-server"
        backup_window      = null
        backups            = null
        datacenter         = null
        delete_protection  = null
        firewall_ids       = null
        image              = null
        ipv4_address       = null
        ipv6_address       = null
        ipv6_network       = null
        iso                = null
        labels             = null
        location           = null
        network            = null
        placement_group_id = null
        primary_disk_size  = null
        rebuild_protection = null
        rescue             = null
        server_type        = null
        status             = null
      }]
    }
  }
  assert {
    condition     = length(hcloud_server_network.production) == 0 && !output.production_connected
    error_message = "Another server was connected in production's place."
  }
  assert {
    condition     = length(hcloud_server.public) == 3 && strcontains(local.primary_user_data, "APP_PRIVATE_IP=10.77.0.2\n")
    error_message = "All servers must be built, with production's address kept."
  }
  assert {
    condition     = !contains(concat([for s in hcloud_server.public : one(s.network).ip], [one(hcloud_server.primary.network).ip]), "10.77.0.2")
    error_message = "A DNS server has the address kept for production."
  }
}

# The same servers, now with production built: it joins them.
run "servers" {
  assert {
    condition     = length(hcloud_firewall.primary.rule) == 0
    error_message = "The primary must accept nothing from the internet (NS-1)."
  }
  assert {
    condition     = toset([for r in hcloud_firewall.public.rule : "${r.direction} ${r.protocol} ${r.port}"]) == toset(["in udp 53", "in tcp 53"])
    error_message = "The public servers accept 53/udp and 53/tcp only (NS-1)."
  }
  assert {
    condition     = length(distinct([for s in hcloud_server.public : s.location])) == 3
    error_message = "ns1 to ns3 must be in three locations."
  }
  assert {
    condition     = length(distinct(values(local.update_day))) == 4
    error_message = "Each server installs updates on its own day (NS-13)."
  }
  assert {
    condition     = can(yamldecode(local.primary_user_data)) && alltrue([for u in local.public_user_data : can(yamldecode(u))])
    error_message = "cloud-init is not valid YAML."
  }
  assert {
    condition     = max([for u in concat([local.primary_user_data], values(local.public_user_data)) : length(u)]...) < 30000
    error_message = "cloud-init is close to Hetzner's 32 KiB limit."
  }
  # A public server is given the transfer key and nothing else that is secret (NS-T3).
  assert {
    condition = alltrue([for u in local.public_user_data : alltrue([
      for word in ["API_KEY", "DB_PASSWORD", "BACKUP_", "api.key"] : !strcontains(u, word)
    ])])
    error_message = "A public server is given a secret of the primary."
  }
  assert {
    condition     = strcontains(local.public_user_data["ns1"], "PUBLIC_IPV6=2001:db8:1::1\n")
    error_message = "The IPv6 address is not the one Hetzner configures."
  }
  assert {
    condition     = hcloud_server_network.production[0].server_id == 1006 && hcloud_server_network.production[0].ip == "10.77.0.2" && output.production_connected && strcontains(local.primary_user_data, "APP_PRIVATE_IP=10.77.0.2\n")
    error_message = "The API must accept the production server's address."
  }
  assert {
    condition     = hcloud_volume.primary.delete_protection && hcloud_network.dns.delete_protection && alltrue([for ip in concat(values(hcloud_primary_ip.ipv4), values(hcloud_primary_ip.ipv6)) : ip.delete_protection])
    error_message = "The volume, network and addresses must be protected from deletion (NS-14)."
  }
}

run "same_location_twice" {
  command = plan
  variables {
    public_locations = { ns1 = "nbg1", ns2 = "nbg1", ns3 = "hel1" }
  }
  expect_failures = [var.public_locations]
}

run "primary_in_helsinki" {
  command = plan
  variables {
    primary_location = "hel1"
  }
  assert {
    condition     = hcloud_server.primary.location == "hel1" && hcloud_volume.primary.location == "hel1"
    error_message = "The primary and its volume must be in the same location."
  }
}

run "primary_outside_the_network" {
  command = plan
  variables {
    primary_location = "ash"
  }
  expect_failures = [var.primary_location]
}

run "short_api_key" {
  command = plan
  variables {
    api_key = "short"
  }
  expect_failures = [var.api_key]
}
