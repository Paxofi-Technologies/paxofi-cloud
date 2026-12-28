output "portal_url" {
  description = "Public customer portal URL (served through the Cloudflare Tunnel)."
  value       = "https://${local.web_host}"
}

output "admin_url" {
  description = "Staff console URL (Cloudflare Access, then the app's staff sign-in)."
  value       = "https://${local.admin_host}"
}

output "deploy_ssh_host" {
  description = "Access-protected SSH host name used by the deploy workflow."
  value       = local.ssh_host
}

output "deploy_ssh_known_host" {
  description = "The host's SSH public key, generated here and installed by cloud-init, so the deploy workflow pins it (P-13)."
  value       = trimspace(tls_private_key.host.public_key_openssh)
}

output "deploy_access_client_id" {
  description = "Cloudflare Access service-token client ID for the deploy workflow."
  value       = cloudflare_zero_trust_access_service_token.deploy.client_id
  sensitive   = true
}

output "deploy_access_client_secret" {
  description = "Cloudflare Access service-token client secret for the deploy workflow."
  value       = cloudflare_zero_trust_access_service_token.deploy.client_secret
  sensitive   = true
}

output "egress_ipv4" {
  description = "The production host's fixed outbound IPv4 address, for registrar and gateway API allow-lists. Read it locally (tofu output); never print it in the public Actions log."
  value       = hcloud_primary_ip.ipv4.ip_address
  sensitive   = true
}

output "instance_id" {
  description = "Hetzner Cloud server ID."
  value       = hcloud_server.production.id
}

output "deploy_access_expires_at" {
  description = "When the deploy workflow's Access service token runs out (SA-2)."
  value       = cloudflare_zero_trust_access_service_token.deploy.expires_at
}
