variable "state_passphrase" {
  description = "Passphrase for client-side state encryption (production environment secret TF_STATE_PASSPHRASE)."
  type        = string
  sensitive   = true

  validation {
    condition     = length(var.state_passphrase) >= 32
    error_message = "state_passphrase must be at least 32 characters."
  }
}

variable "hcloud_token" {
  description = "Hetzner Cloud API token (Read & Write) of the paxoficloud-production project (production environment secret HCLOUD_TOKEN)."
  type        = string
  sensitive   = true
}

variable "api_key" {
  description = "PowerDNS API key (production environment secret DNS_API_KEY). The same value is entered in admin, API providers, PowerDNS."
  type        = string
  sensitive   = true

  validation {
    condition     = can(regex("^[A-Za-z0-9_-]{32,128}$", var.api_key))
    error_message = "DNS_API_KEY must be 32 to 128 letters, digits, - or _."
  }
}

variable "backup" {
  description = "Where the nightly encrypted dump of the primary goes: a bucket and token of its own (production environment secrets and variables DNS_BACKUP_*), and the platform's offline backup public key."
  type = object({
    endpoint          = string
    bucket            = string
    access_key_id     = string
    secret_access_key = string
    age_recipient     = string
  })
  sensitive = true

  validation {
    condition = (
      can(regex("^https://[a-z0-9.-]{3,253}$", var.backup.endpoint)) &&
      can(regex("^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$", var.backup.bucket)) &&
      can(regex("^[A-Za-z0-9]{16,128}$", var.backup.access_key_id)) &&
      can(regex("^[A-Za-z0-9/+]{16,128}$", var.backup.secret_access_key)) &&
      can(regex("^age1[a-z0-9]{58}$", var.backup.age_recipient))
    )
    error_message = "A DNS backup setting is missing or malformed."
  }
}

variable "production_server_name" {
  description = "Name of the production server that joins the private network once it exists (infra/production)."
  type        = string
  default     = "paxoficloud-production"
}

variable "zone_name" {
  description = "Cloudflare zone that holds the private host name of the PowerDNS API."
  type        = string
  default     = "paxofi.com"
}

variable "primary_location" {
  description = "Hetzner location of the hidden primary. Override with the production variable DNS_PRIMARY_LOCATION before the first build only: its volume cannot move."
  type        = string
  default     = "nbg1"

  # The private network covers these three.
  validation {
    condition     = contains(["nbg1", "fsn1", "hel1"], var.primary_location)
    error_message = "primary_location must be nbg1, fsn1 or hel1."
  }
}

variable "public_locations" {
  description = "Hetzner location of each public name server: three different ones (ADR-003 rule 1)."
  type        = map(string)
  default     = { ns1 = "nbg1", ns2 = "fsn1", ns3 = "hel1" }

  validation {
    condition     = toset(keys(var.public_locations)) == toset(["ns1", "ns2", "ns3"]) && length(distinct(values(var.public_locations))) == 3
    error_message = "public_locations must give ns1, ns2 and ns3 three different locations."
  }
}

variable "server_type" {
  description = "Hetzner server type for all four servers. Override with the production variable DNS_SERVER_TYPE."
  type        = string
  default     = "cx23"

  validation {
    condition     = can(regex("^[a-z]{2,4}[0-9]{2,3}$", var.server_type))
    error_message = "server_type must be a Hetzner server type such as cx23."
  }
}

variable "image" {
  description = "Hetzner Cloud image name."
  type        = string
  default     = "ubuntu-24.04"
}
