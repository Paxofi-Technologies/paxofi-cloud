-- Changing WHOIS privacy after registration (THREAT-MODEL-PROVISIONING.md
-- §4.15, PV-113 to PV-127). One row per request: who asked, what for and the
-- customer's consent are written once; only the job columns move (PV-116).
-- The runtime user may insert rows and update the state columns only.
CREATE TABLE domain_privacy_changes (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    privacy VARCHAR(8) CHARACTER SET ascii NOT NULL,
    requested_by VARCHAR(8) CHARACTER SET ascii NOT NULL,
    actor_id CHAR(32) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(500) NULL,
    consent_at DATETIME(6) NULL,
    requested_at DATETIME(6) NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(6) NULL,
    lease_token CHAR(32) CHARACTER SET ascii NULL,
    lease_expires_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    state_changed_at DATETIME(6) NOT NULL,
    KEY idx_domain_privacy_changes_domain (domain_id, requested_at),
    KEY idx_domain_privacy_changes_due (state, next_attempt_at),
    KEY idx_domain_privacy_changes_lease (state, lease_expires_at),
    CONSTRAINT fk_domain_privacy_changes_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_privacy_changes_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT chk_domain_privacy_changes_privacy CHECK (privacy IN ('private', 'public')),
    CONSTRAINT chk_domain_privacy_changes_by CHECK (requested_by IN ('customer', 'staff')),
    -- PV-115: public only with the customer's consent; PV-123: staff only ever ask for private, with a reason.
    CONSTRAINT chk_domain_privacy_changes_consent CHECK ((privacy = 'public') = (consent_at IS NOT NULL)),
    CONSTRAINT chk_domain_privacy_changes_staff CHECK (requested_by = 'customer' OR (privacy = 'private' AND reason IS NOT NULL)),
    CONSTRAINT chk_domain_privacy_changes_reason CHECK (reason IS NULL OR CHAR_LENGTH(reason) BETWEEN 1 AND 500),
    CONSTRAINT chk_domain_privacy_changes_state CHECK (state IN ('queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff')),
    CONSTRAINT chk_domain_privacy_changes_attempts CHECK (attempts <= 5),
    CONSTRAINT chk_domain_privacy_changes_code CHECK (last_code IS NULL OR last_code REGEXP '^[a-z][a-z_]{0,31}$'),
    CONSTRAINT chk_domain_privacy_changes_lease CHECK ((state = 'running') = (lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)),
    CONSTRAINT chk_domain_privacy_changes_due CHECK (state NOT IN ('queued', 'retry_wait') OR next_attempt_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
