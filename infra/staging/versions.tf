terraform {
  required_version = ">= 1.10.0"

  required_providers {
    hcloud = {
      source  = "hetznercloud/hcloud"
      version = "~> 1.68"
    }
    # Kept only until the old Vultr entries are out of the state (the infra
    # workflow's "Forget the old Vultr host" step); no Vultr resource is managed.
    vultr = {
      source  = "vultr/vultr"
      version = "~> 2.32"
    }
    cloudflare = {
      source  = "cloudflare/cloudflare"
      version = "~> 5.27"
    }
  }

  # Remote state lives in an S3-compatible bucket (Cloudflare R2). Endpoint, bucket and credentials are supplied at `tofu init` time by
  # the deploy workflow (-backend-config), never committed.
  backend "s3" {
    key                         = "paxoficloud/staging/terraform.tfstate"
    region                      = "auto"
    use_path_style              = true
    use_lockfile                = true
    skip_credentials_validation = true
    skip_region_validation      = true
    skip_requesting_account_id  = true
    skip_metadata_api_check     = true
    skip_s3_checksum            = true
  }

  # State is encrypted client-side before upload, so the bucket provider never
  # sees provider IDs or IP addresses in clear text. Unencrypted state is refused.
  encryption {
    key_provider "pbkdf2" "state" {
      passphrase = var.state_passphrase
    }
    method "aes_gcm" "state" {
      keys = key_provider.pbkdf2.state
    }
    state {
      method   = method.aes_gcm.state
      enforced = true
    }
    plan {
      method   = method.aes_gcm.state
      enforced = true
    }
  }
}

provider "hcloud" {
  token = var.hcloud_token
}

# No Vultr resources are managed; the placeholder is never sent to Vultr, because
# the old entries are removed from state before any plan.
provider "vultr" {
  api_key = "unused-vultr-resources-are-only-forgotten"
}

provider "cloudflare" {
  # Reads CLOUDFLARE_API_TOKEN from the environment.
}
