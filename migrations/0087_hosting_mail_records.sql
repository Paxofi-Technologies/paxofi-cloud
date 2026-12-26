-- Shared hosting, part 5 (THREAT-MODEL-HOSTING.md HO-79 to HO-81): the
-- websites an account has besides its own domain, and what its email needs in
-- the domain's DNS. All NULL until the next reading.
ALTER TABLE hosting_service_readings
    ADD COLUMN extra_domains INT UNSIGNED NULL AFTER databases_used,
    ADD COLUMN mail_sender VARCHAR(15) CHARACTER SET ascii NULL AFTER address,
    ADD COLUMN mail_key VARCHAR(2048) CHARACTER SET ascii NULL AFTER mail_sender,
    ADD CONSTRAINT chk_hosting_service_readings_extra CHECK (extra_domains IS NULL OR usage_read_at IS NOT NULL),
    ADD CONSTRAINT chk_hosting_service_readings_mail CHECK (
        (mail_sender IS NOT NULL OR mail_key IS NULL) AND (mail_sender IS NULL OR usage_read_at IS NOT NULL)
    );
