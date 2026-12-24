terraform {
  required_version = ">= 1.10.0"

  required_providers {
    hcloud = {
      source  = "hetznercloud/hcloud"
      version = "~> 1.68"
    }
    cloudflare = {
      source  = "cloudflare/cloudflare"
      version = "~> 5.27"
    }
    # The private CA of the PowerDNS API and the generated secrets (NS-7, NS-8).
    tls = {
      source  = "hashicorp/tls"
      version = "~> 4.1"
    }
  }

  # Remote state in the production state bucket, under its own key: a change
  # to the DNS servers can never touch the production server's resources. Endpoint, bucket and credentials are supplied at
  # `tofu init` time by the workflows (-backend-config), never committed.
  backend "s3" {
    key                         = "paxoficloud/dns/terraform.tfstate"
    region                      = "auto"
    use_path_style              = true
    use_lockfile                = true
    skip_credentials_validation = true
    skip_region_validation      = true
    skip_requesting_account_id  = true
    skip_metadata_api_check     = true
    skip_s3_checksum            = true
  }

  # Encrypted client-side with the production passphrase (never the staging
  # one); unencrypted state and plans are refused.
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

provider "cloudflare" {
  # Reads CLOUDFLARE_API_TOKEN from the environment (the production token).
}
