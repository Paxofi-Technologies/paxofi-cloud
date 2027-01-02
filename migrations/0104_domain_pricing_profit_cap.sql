-- Profit cap for domain markup prices (THREAT-MODEL-DOMAIN-PRICING.md DX-17,
-- CEO request 2 Jan 2027). US cents per action and year; NULL means no cap
-- (the default), so nothing changes until staff set one in the admin console.
-- rollback: yes, older code never writes max_profit_usd_minor, so the new check cannot refuse its saves and it ignores the cap
ALTER TABLE domain_pricing_settings
    ADD COLUMN max_profit_usd_minor INT UNSIGNED NULL AFTER ngn_step_minor,
    ADD CONSTRAINT chk_domain_pricing_settings_profit_cap CHECK (max_profit_usd_minor IS NULL OR max_profit_usd_minor BETWEEN 1 AND 100000);
