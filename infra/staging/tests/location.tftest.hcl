# Offline checks with made-up providers: `tofu test`. No server is created.
mock_provider "hcloud" {
  mock_resource "hcloud_primary_ip" {
    defaults = { id = "1001" }
  }
  mock_resource "hcloud_ssh_key" {
    defaults = { id = "1002" }
  }
  mock_resource "hcloud_firewall" {
    defaults = { id = "1003" }
  }
}
mock_provider "cloudflare" {}

variables {
  state_passphrase       = "test-only-placeholder-not-a-real-passphrase"
  hcloud_token           = "test-only-placeholder"
  admin_ssh_public_key   = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPlaceholder test"
  deploy_ssh_public_key  = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPlaceholder test"
  staging_allowed_emails = "test@example.com"
}

run "nuremberg_is_accepted" {
  command = plan
  variables { location = "nbg1" }
  assert {
    condition     = hcloud_server.staging.location == "nbg1"
    error_message = "The server must be planned in the chosen location."
  }
}

run "falkenstein_is_accepted" {
  command = plan
  variables { location = "fsn1" }
}

run "helsinki_is_accepted" {
  command = plan
  variables { location = "hel1" }
}

# 30 December 2026: this slip deleted the staging server, and no new one was made.
run "a_mistyped_location_stops_the_plan" {
  command = plan
  variables { location = "ngb1" }
  expect_failures = [var.location]
}

run "a_location_outside_europe_stops_the_plan" {
  command = plan
  variables { location = "ash1" }
  expect_failures = [var.location]
}
