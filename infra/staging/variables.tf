variable "state_passphrase" {
  description = "Passphrase for client-side state encryption (TF_VAR_state_passphrase). At least 16 characters."
  type        = string
  sensitive   = true

  validation {
    condition     = length(var.state_passphrase) >= 16
    error_message = "state_passphrase must be at least 16 characters."
  }
}

variable "hcloud_token" {
  description = "Hetzner Cloud API token (Read & Write) of the staging project (TF_VAR_hcloud_token, from the GitHub Environment secret HCLOUD_TOKEN)."
  type        = string
  sensitive   = true
}

variable "zone_name" {
  description = "Cloudflare zone that holds the staging hostname."
  type        = string
  default     = "paxofi.com"
}

variable "hostname" {
  description = "Staging hostname label inside the zone. Must be one level deep so Cloudflare's free Universal SSL covers it."
  type        = string
  default     = "cloud-staging"

  validation {
    condition     = can(regex("^[a-z0-9-]+$", var.hostname))
    error_message = "hostname must be a single DNS label (no dots); deeper names are not covered by Universal SSL."
  }
}

variable "location" {
  description = "Hetzner Cloud location. fsn1, nbg1 (Germany) and hel1 (Finland) are the closest to Nigeria with full server-type stock."
  type        = string
  default     = "nbg1"

  # The exact names, not their shape: with a mistyped one ("ngb1") a plan looks
  # right, and its apply deletes the server before Hetzner refuses the new one.
  validation {
    condition     = contains(["nbg1", "fsn1", "hel1"], var.location)
    error_message = "location must be nbg1, fsn1 or hel1."
  }
}

variable "server_type" {
  description = "Hetzner Cloud server type. cpx22 is 2 AMD vCPU, 4 GB RAM, 80 GB disk (the size of the previous Vultr plan); override with STAGING_SERVER_TYPE if it is out of stock."
  type        = string
  default     = "cpx22"

  validation {
    condition     = can(regex("^[a-z]{2,4}[0-9]{2,3}$", var.server_type))
    error_message = "server_type must be a Hetzner server type such as cpx22 or cx23."
  }
}

variable "image" {
  description = "Hetzner Cloud image name."
  type        = string
  default     = "ubuntu-24.04"
}

variable "admin_ssh_public_key" {
  description = "Administrator public SSH key installed for root by Hetzner (TF_VAR_admin_ssh_public_key). Root login is disabled; the Hetzner Cloud console is the break-glass path. Public keys are not secrets, but are kept out of the repo."
  type        = string

  validation {
    condition     = can(regex("^ssh-ed25519 [A-Za-z0-9+/=]+( [^\\r\\n]*)?$", trimspace(var.admin_ssh_public_key)))
    error_message = "admin_ssh_public_key must be one ssh-ed25519 public key (surrounding whitespace and a trailing Windows line ending are ignored)."
  }
}

variable "deploy_ssh_public_key" {
  description = "Public key of the CI deploy key (TF_VAR_deploy_ssh_public_key). It may only run the deploy agent on the host."
  type        = string

  validation {
    condition     = can(regex("^ssh-ed25519 [A-Za-z0-9+/=]+( [^\\r\\n]*)?$", trimspace(var.deploy_ssh_public_key)))
    error_message = "deploy_ssh_public_key must be one ssh-ed25519 public key (surrounding whitespace and a trailing Windows line ending are ignored)."
  }
}

variable "staging_allowed_emails" {
  description = "Comma-separated email addresses allowed to open the staging site (TF_VAR_staging_allowed_emails, from the STAGING_ALLOWED_EMAILS environment secret, so addresses never appear in the public repository or its logs)."
  type        = string

  validation {
    condition = length([for e in split(",", var.staging_allowed_emails) : e if trimspace(e) != ""]) > 0 && alltrue([
      for e in split(",", var.staging_allowed_emails) : can(regex("^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$", trimspace(e))) if trimspace(e) != ""
    ])
    error_message = "staging_allowed_emails must list at least one valid email address, separated by commas."
  }
}
