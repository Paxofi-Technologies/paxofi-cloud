-- Domain lock and transfer out (THREAT-MODEL-PROVISIONING.md §4.33, PV-273 to
-- PV-286). One row per lock, unlock or transfer code request: the kind and who
-- asked are written once and only the job columns move (PV-275). The transfer
-- code itself is never stored here (PV-278). A transfer out seen at the
-- registrar is one row per domain (PV-281); a domain with left_at set has left
-- us (PV-282).
CREATE TABLE domain_lock_requests (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    kind VARCHAR(9) CHARACTER SET ascii NOT NULL,
    -- PV-280: NULL only for the worker's own lock.
    actor_id CHAR(32) CHARACTER SET ascii NULL,
    requested_at DATETIME(6) NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(6) NULL,
    lease_token CHAR(32) CHARACTER SET ascii NULL,
    lease_expires_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    state_changed_at DATETIME(6) NOT NULL,
    KEY idx_domain_lock_requests_domain (domain_id, kind, requested_at),
    KEY idx_domain_lock_requests_due (state, next_attempt_at),
    KEY idx_domain_lock_requests_lease (state, lease_expires_at),
    CONSTRAINT fk_domain_lock_requests_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_lock_requests_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT chk_domain_lock_requests_kind CHECK (kind IN ('lock', 'unlock', 'auth_code')),
    CONSTRAINT chk_domain_lock_requests_actor CHECK (actor_id IS NOT NULL OR kind = 'lock'),
    CONSTRAINT chk_domain_lock_requests_state CHECK (state IN ('queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff')),
    CONSTRAINT chk_domain_lock_requests_attempts CHECK (attempts <= 5),
    CONSTRAINT chk_domain_lock_requests_code CHECK (last_code IS NULL OR last_code REGEXP '^[a-z][a-z_]{0,31}$'),
    CONSTRAINT chk_domain_lock_requests_lease CHECK ((state = 'running') = (lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)),
    CONSTRAINT chk_domain_lock_requests_due CHECK (state NOT IN ('queued', 'retry_wait') OR next_attempt_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE domain_transfers_out (
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    checked_at DATETIME(6) NOT NULL,
    started_at DATETIME(6) NULL,
    left_at DATETIME(6) NULL,
    KEY idx_domain_transfers_out_checked (checked_at),
    CONSTRAINT fk_domain_transfers_out_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_transfers_out_account FOREIGN KEY (account_id) REFERENCES accounts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
