-- cPanel hosting servers (THREAT-MODEL-HOSTING.md HO-5): one WHM API token per
-- server may be entered in the admin console, sealed to the intake key and
-- opened only in the provider worker, like every other provider credential.
ALTER TABLE provider_credential_intake DROP CHECK chk_credential_intake_provider;
ALTER TABLE provider_credential_intake ADD CONSTRAINT chk_credential_intake_provider CHECK (provider IN ('domainnameapi', 'namecheap', 'dynadot', 'spaceship', 'go54', 'hetzner', 'vultr', 'powerdns', 'whm', 'paystack', 'flutterwave'));
