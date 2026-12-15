-- DNS records of customer zones (domain management threat model DM-14 to
-- DM-16, ADR-003). The records we hold for each domain: the truth that the
-- DNS servers are brought in line with, one record set at a time, by the
-- provider worker (0056). Names are relative to the domain ("@" is the
-- domain itself); content is the canonical form the application wrote after
-- checking it per type. The runtime user may add, change and remove records.
CREATE TABLE dns_records (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    name VARCHAR(253) CHARACTER SET ascii NOT NULL,
    type VARCHAR(5) CHARACTER SET ascii NOT NULL,
    ttl INT UNSIGNED NOT NULL,
    content VARCHAR(2048) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    -- DM-14: the same record twice is refused by the application; this is the backstop.
    UNIQUE KEY uq_dns_records_record (domain_id, name, type, content),
    KEY idx_dns_records_account (account_id, domain_id),
    KEY idx_dns_records_domain (domain_id, created_at),
    CONSTRAINT fk_dns_records_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_dns_records_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    -- REGEXP_LIKE with 'c': the column's collation would otherwise let upper case through.
    CONSTRAINT chk_dns_records_name CHECK (REGEXP_LIKE(name, '^(@|[a-z0-9_*]([a-z0-9_.-]{0,251}[a-z0-9_])?)$', 'c')),
    CONSTRAINT chk_dns_records_type CHECK (type IN ('A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA')),
    CONSTRAINT chk_dns_records_ttl CHECK (ttl BETWEEN 300 AND 86400),
    -- DM-14: printable ASCII only, so no control character can reach a zone.
    CONSTRAINT chk_dns_records_content CHECK (REGEXP_LIKE(content, '^[ -~]+$', 'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
