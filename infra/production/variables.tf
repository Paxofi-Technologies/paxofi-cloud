variable "state_passphrase" {
  description = "Passphrase for client-side state encryption (TF_VAR_state_passphrase, production environment secret TF_STATE_PASSPHRASE). Never the staging passphrase."
  type        = string
  sensitive   = true

  validation {
    condition     = length(var.state_passphrase) >= 32
    error_message = "state_passphrase must be at least 32 characters for production."
  }
}

variable "hcloud_token" {
  description = "Hetzner Cloud API token (Read & Write) of the dedicated paxoficloud-production project (production environment secret HCLOUD_TOKEN)."
  type        = string
  sensitive   = true
}

variable "zone_name" {
  description = "Cloudflare zone that holds the production host names."
  type        = string
  default     = "paxofi.com"
}

variable "hostname" {
  description = "Customer portal label inside the zone (cloud.paxofi.com). The staff console is <hostname>-admin and deploy SSH <hostname>-ssh, all one level deep for Universal SSL."
  type        = string
  default     = "cloud"

  validation {
    condition     = can(regex("^[a-z0-9-]+$", var.hostname))
    error_message = "hostname must be a single DNS label (no dots); deeper names are not covered by Universal SSL."
  }
}

variable "location" {
  description = "Hetzner Cloud location. Germany (nbg1, fsn1) or Finland (hel1); the same region as staging by default."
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
  description = "Hetzner Cloud server type. Default cpx32 (4 AMD vCPU, 8 GB RAM): twice staging, for MySQL, Redis, PHP-FPM and the workers on one host. Override with PRODUCTION_SERVER_TYPE."
  type        = string
  default     = "cpx32"

  validation {
    condition     = can(regex("^[a-z]{2,4}[0-9]{2,3}$", var.server_type))
    error_message = "server_type must be a Hetzner server type such as cpx32."
  }
}

variable "image" {
  description = "Hetzner Cloud image name."
  type        = string
  default     = "ubuntu-24.04"
}

variable "admin_ssh_public_key" {
  description = "Administrator public SSH key (production environment variable PRODUCTION_ADMIN_SSH_PUBLIC_KEY), used only by the break-glass rescue path (README). Not the staging key."
  type        = string

  validation {
    condition     = can(regex("^ssh-ed25519 [A-Za-z0-9+/=]+( [^\\r\\n]*)?$", trimspace(var.admin_ssh_public_key)))
    error_message = "admin_ssh_public_key must be one ssh-ed25519 public key."
  }
}

variable "deploy_ssh_public_key" {
  description = "Public half of the production CI deploy key (production environment variable PRODUCTION_DEPLOY_SSH_PUBLIC_KEY). It may only run the deploy agent."
  type        = string

  validation {
    condition     = can(regex("^ssh-ed25519 [A-Za-z0-9+/=]+( [^\\r\\n]*)?$", trimspace(var.deploy_ssh_public_key)))
    error_message = "deploy_ssh_public_key must be one ssh-ed25519 public key."
  }
}

variable "staff_emails" {
  description = "Comma-separated staff addresses allowed through Cloudflare Access to the staff console host (production environment secret PRODUCTION_STAFF_EMAILS). Staff then sign in to the app with password, authenticator and emailed code, or a passkey."
  type        = string

  validation {
    condition = length([for e in split(",", var.staff_emails) : e if trimspace(e) != ""]) > 0 && alltrue([
      for e in split(",", var.staff_emails) : can(regex("^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$", trimspace(e))) if trimspace(e) != ""
    ])
    error_message = "staff_emails must list at least one valid email address, separated by commas."
  }
}
