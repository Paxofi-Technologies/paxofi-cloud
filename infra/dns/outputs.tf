# Name server addresses are public by nature: they are registered as ns1 to
# ns3.paxoficloud.com at the registry, so the workflow may print them.
output "name_servers" {
  description = "Public addresses of ns1 to ns3."
  value = {
    for ns in keys(var.public_locations) : ns => {
      ipv4 = hcloud_primary_ip.ipv4[ns].ip_address
      ipv6 = cidrhost(hcloud_primary_ip.ipv6[ns].ip_network, 1)
    }
  }
}

output "production_connected" {
  description = "Whether the production server is on the private network and can change DNS."
  value       = length(hcloud_server_network.production) > 0
}

output "api_ca_certificate" {
  description = "Public certificate of the PowerDNS API's CA, for the provider worker (POWERDNS_API_CA_FILE)."
  value       = tls_self_signed_cert.ca.cert_pem
}
