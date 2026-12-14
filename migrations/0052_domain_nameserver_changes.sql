-- Changing a domain's name servers (THREAT-MODEL-PROVISIONING.md §4.21,
-- PV-165 to PV-178). One row per customer request: the checked host list and
-- who asked are written once; only the job columns move (PV-168). The runtime
-- user may insert rows and update the state columns only.
CREATE TABLE domain_nameserver_changes (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    nameservers VARCHAR(1015) CHARACTER SET ascii NOT NULL,
    actor_id CHAR(32) CHARACTER SET ascii NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(6) NULL,
    lease_token CHAR(32) CHARACTER SET ascii NULL,
    lease_expires_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    state_changed_at DATETIME(6) NOT NULL,
    KEY idx_domain_nameserver_changes_domain (domain_id, requested_at),
    KEY idx_domain_nameserver_changes_due (state, next_attempt_at),
    KEY idx_domain_nameserver_changes_lease (state, lease_expires_at),
    CONSTRAINT fk_domain_nameserver_changes_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_nameserver_changes_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    -- PV-167: 2 to 4 lower-case host names, comma-joined; each fully checked before it is stored.
    -- REGEXP_LIKE with 'c': the column's collation would otherwise let upper case through.
    CONSTRAINT chk_domain_nameserver_changes_hosts CHECK (REGEXP_LIKE(nameservers, '^[a-z0-9][a-z0-9.-]{2,252}(,[a-z0-9][a-z0-9.-]{2,252}){1,3}$', 'c')),
    CONSTRAINT chk_domain_nameserver_changes_state CHECK (state IN ('queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff')),
    CONSTRAINT chk_domain_nameserver_changes_attempts CHECK (attempts <= 5),
    CONSTRAINT chk_domain_nameserver_changes_code CHECK (last_code IS NULL OR last_code REGEXP '^[a-z][a-z_]{0,31}$'),
    CONSTRAINT chk_domain_nameserver_changes_lease CHECK ((state = 'running') = (lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)),
    CONSTRAINT chk_domain_nameserver_changes_due CHECK (state NOT IN ('queued', 'retry_wait') OR next_attempt_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
