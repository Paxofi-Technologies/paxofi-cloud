-- Daily domain sync with the registrars (THREAT-MODEL-PROVISIONING.md section
-- 4.36, PV-302 to PV-311). One row per domain: the last read, its fixed code,
-- the registry expiry from the last read that found the domain, and the times
-- that drive "gone at registrar" (PV-306), "expiry differs" (PV-307) and the
-- unknown streak (PV-308). Fixed codes and dates only: no registrar text and
-- no registrant data (PV-304). The runtime user may insert and update rows,
-- never delete them; domains and domain_renewals are not changed.
CREATE TABLE domain_registry_reads (
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    read_at DATETIME(6) NOT NULL,
    code VARCHAR(32) CHARACTER SET ascii NOT NULL,
    registry_expiry DATE NULL,
    missing_since DATETIME(6) NULL,
    gone_at DATETIME(6) NULL,
    differs_expiry DATE NULL,
    differs_told_expiry DATE NULL,
    unknown_since DATETIME(6) NULL,
    KEY idx_domain_registry_reads_read (read_at),
    KEY idx_domain_registry_reads_gone (gone_at),
    CONSTRAINT fk_domain_registry_reads_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT chk_domain_registry_reads_code CHECK (code IN ('found', 'not_at_registrar', 'credential_missing', 'registrar_unauthorised', 'rate_limited', 'registrar_error'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
