-- Our own DNS servers (ADR-003 rule 6, domain management DM-17): the PowerDNS
-- API key may be entered in the admin console, sealed to the intake key and
-- opened only in the provider worker, like every other provider credential.
ALTER TABLE provider_credential_intake DROP CHECK chk_credential_intake_provider;
ALTER TABLE provider_credential_intake ADD CONSTRAINT chk_credential_intake_provider CHECK (provider IN ('domainnameapi', 'namecheap', 'dynadot', 'spaceship', 'go54', 'hetzner', 'vultr', 'powerdns', 'paystack', 'flutterwave'));
