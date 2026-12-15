-- DNS change requests (domain management threat model DM-1, DM-15). One row
-- per record set a customer edit touched: which set and who asked are
-- written once; only the job columns move. The provider worker sends the
-- set as it stands in dns_records when the change runs, so a change run
-- twice or late does no harm. The runtime user may insert rows and update
-- the state columns only.
CREATE TABLE dns_changes (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    name VARCHAR(253) CHARACTER SET ascii NOT NULL,
    type VARCHAR(5) CHARACTER SET ascii NOT NULL,
    actor_id CHAR(32) CHARACTER SET ascii NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(6) NULL,
    lease_token CHAR(32) CHARACTER SET ascii NULL,
    lease_expires_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    state_changed_at DATETIME(6) NOT NULL,
    -- DM-15: changes per account per hour are counted on this index.
    KEY idx_dns_changes_account (account_id, requested_at),
    KEY idx_dns_changes_domain (domain_id, requested_at),
    KEY idx_dns_changes_set (domain_id, name, type, state),
    KEY idx_dns_changes_due (state, next_attempt_at),
    KEY idx_dns_changes_lease (state, lease_expires_at),
    CONSTRAINT fk_dns_changes_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_dns_changes_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT chk_dns_changes_name CHECK (REGEXP_LIKE(name, '^(@|[a-z0-9_*]([a-z0-9_.-]{0,251}[a-z0-9_])?)$', 'c')),
    CONSTRAINT chk_dns_changes_type CHECK (type IN ('A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA')),
    CONSTRAINT chk_dns_changes_state CHECK (state IN ('queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff')),
    CONSTRAINT chk_dns_changes_attempts CHECK (attempts <= 5),
    CONSTRAINT chk_dns_changes_code CHECK (last_code IS NULL OR last_code REGEXP '^[a-z][a-z_]{0,31}$'),
    CONSTRAINT chk_dns_changes_lease CHECK ((state = 'running') = (lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)),
    CONSTRAINT chk_dns_changes_due CHECK (state NOT IN ('queued', 'retry_wait') OR next_attempt_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
