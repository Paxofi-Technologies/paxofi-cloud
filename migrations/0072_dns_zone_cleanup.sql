-- Dangling DNS (THREAT-MODEL-PROVISIONING §4.41, PV-348 to PV-354; domain management
-- G-2, DM-16, DM-T10).
--
-- dns_zone_departures: one row per domain that has left us (a completed transfer out
-- or past its redemption period). The provider worker checks the registry once a day
-- and removes the domain's zone from our DNS servers once the registry no longer sends
-- the domain to them, or 30 days after it left. `outcome` says why the work ended.
CREATE TABLE dns_zone_departures (
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    reason VARCHAR(16) CHARACTER SET ascii NOT NULL,
    left_at DATETIME(6) NOT NULL,
    found_at DATETIME(6) NOT NULL,
    checked_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    done_at DATETIME(6) NULL,
    outcome VARCHAR(16) CHARACTER SET ascii NULL,
    KEY idx_dns_zone_departures_due (done_at, checked_at),
    CONSTRAINT fk_dns_zone_departures_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT chk_dns_zone_departures_reason CHECK (reason IN ('transferred_out', 'expired')),
    CONSTRAINT chk_dns_zone_departures_code CHECK (last_code IS NULL OR REGEXP_LIKE(last_code, '^[a-z][a-z_]{0,31}$', 'c')),
    CONSTRAINT chk_dns_zone_departures_done CHECK (
        (done_at IS NULL AND outcome IS NULL)
        OR (done_at IS NOT NULL AND outcome IS NOT NULL AND outcome IN ('not_registered', 'released', 'deadline', 'in_use'))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- dns_record_flags: records of a live domain that send traffic to a PaxofiCloud host
-- name that is not one of our services (PV-352). Rewritten by the daily scan; a flag
-- goes when its record goes.
CREATE TABLE dns_record_flags (
    record_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(24) CHARACTER SET ascii NOT NULL,
    flagged_at DATETIME(6) NOT NULL,
    KEY idx_dns_record_flags_domain (domain_id),
    CONSTRAINT fk_dns_record_flags_record FOREIGN KEY (record_id) REFERENCES dns_records (id) ON DELETE CASCADE,
    CONSTRAINT fk_dns_record_flags_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_dns_record_flags_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT chk_dns_record_flags_reason CHECK (reason IN ('unused_paxofi_host'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
