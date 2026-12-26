-- Shared hosting, part 4 (THREAT-MODEL-HOSTING.md HO-19 to HO-21, HO-36 to
-- HO-39): the last reading of each active account. One row per service,
-- overwritten; a failed reading keeps the last good values and their time.
-- Every CHECK guards NULLs, because a CHECK that evaluates to NULL passes.
CREATE TABLE hosting_service_readings (
    service_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    next_at DATETIME(6) NOT NULL,
    usage_tried_at DATETIME(6) NULL,
    usage_code VARCHAR(32) CHARACTER SET ascii NULL,
    usage_read_at DATETIME(6) NULL,
    disk_used_mb INT UNSIGNED NULL,
    -- A NULL limit on a row that was read means unlimited.
    disk_limit_mb INT UNSIGNED NULL,
    bandwidth_used_mb INT UNSIGNED NULL,
    bandwidth_limit_mb INT UNSIGNED NULL,
    mailboxes INT UNSIGNED NULL,
    databases_used INT UNSIGNED NULL,
    -- The address the server says this account's site is served from.
    address VARCHAR(15) CHARACTER SET ascii NULL,
    dns VARCHAR(10) CHARACTER SET ascii NULL,
    dns_checked_at DATETIME(6) NULL,
    certificate VARCHAR(12) CHARACTER SET ascii NULL,
    certificate_issuer VARCHAR(64) CHARACTER SET ascii NULL,
    certificate_expires_at DATETIME(6) NULL,
    certificate_checked_at DATETIME(6) NULL,
    certificate_asked_at DATETIME(6) NULL,
    KEY idx_hosting_service_readings_due (next_at),
    CONSTRAINT fk_hosting_service_readings_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT chk_hosting_service_readings_usage CHECK (
        (usage_read_at IS NULL AND disk_used_mb IS NULL AND bandwidth_used_mb IS NULL AND mailboxes IS NULL AND databases_used IS NULL AND address IS NULL)
        OR (usage_read_at IS NOT NULL AND disk_used_mb IS NOT NULL AND bandwidth_used_mb IS NOT NULL AND mailboxes IS NOT NULL AND databases_used IS NOT NULL AND address IS NOT NULL)
    ),
    CONSTRAINT chk_hosting_service_readings_dns CHECK (
        (dns IS NULL AND dns_checked_at IS NULL) OR (dns IS NOT NULL AND dns IN ('here', 'elsewhere', 'none') AND dns_checked_at IS NOT NULL)
    ),
    CONSTRAINT chk_hosting_service_readings_certificate CHECK (
        (certificate IS NULL AND certificate_checked_at IS NULL AND certificate_expires_at IS NULL AND certificate_issuer IS NULL)
        OR (certificate IS NOT NULL AND certificate IN ('valid', 'not_valid', 'unreachable') AND certificate_checked_at IS NOT NULL
            AND (certificate = 'valid') = (certificate_expires_at IS NOT NULL) AND (certificate = 'valid' OR certificate_issuer IS NULL))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
