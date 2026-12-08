-- go54, formerly Whogohost, as a registrar (THREAT-MODEL-DOMAIN-PRICING.md §9,
-- GO-2): its credential {username, api_key} may be entered in the admin
-- console, sealed to the intake key and opened only in the provider worker.
-- Pinning go54 and its hand-entered costs (GO-3, GO-4) come with their own migration.
ALTER TABLE provider_credential_intake DROP CHECK chk_credential_intake_provider;
ALTER TABLE provider_credential_intake ADD CONSTRAINT chk_credential_intake_provider CHECK (provider IN ('domainnameapi', 'namecheap', 'dynadot', 'spaceship', 'go54', 'hetzner', 'vultr', 'paystack', 'flutterwave'));
