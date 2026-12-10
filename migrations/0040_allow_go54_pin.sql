-- go54 may be pinned as the registrar for an extension
-- (THREAT-MODEL-DOMAIN-PRICING.md GO-12, GO-4): the default for Nigerian
-- extensions once its costs are healthy. No pin is set here.
ALTER TABLE domain_extension_settings DROP CHECK chk_domain_extension_settings_pin;
ALTER TABLE domain_extension_settings ADD CONSTRAINT chk_domain_extension_settings_pin
    CHECK (pinned_registrar IS NULL OR pinned_registrar IN ('domainnameapi', 'namecheap', 'dynadot', 'go54', 'spaceship'));
