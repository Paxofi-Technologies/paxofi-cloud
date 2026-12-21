-- Registrant verification status from the daily sync (THREAT-MODEL-PROVISIONING.md
-- section 4.38, PV-331). Where a registrar's API reports it, the sync reads
-- whether the registrant confirmed their email, and when. Only the flag and
-- the dates are kept: never the address, the registrar's contact handle or
-- any registrar text. All three are NULL until the first such read; a read
-- with no answer keeps the last. The runtime user may UPDATE these columns.
ALTER TABLE domain_registry_reads
    ADD COLUMN verification_read_at DATETIME(6) NULL,
    ADD COLUMN verified TINYINT(1) NULL,
    ADD COLUMN verified_at DATETIME(6) NULL,
    ADD CONSTRAINT chk_domain_registry_reads_verified CHECK (
        (verification_read_at IS NULL AND verified IS NULL AND verified_at IS NULL)
        OR (verification_read_at IS NOT NULL AND verified IN (0, 1) AND (verified = 1 OR verified_at IS NULL))
    );
