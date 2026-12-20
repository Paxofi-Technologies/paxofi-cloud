-- Support-led two-step recovery (SRS IAM-013; THREAT-MODEL-IDENTITY §6.35,
-- T-16, T-76..T-80). A member of staff with customer.mfa_reset schedules the
-- removal of a customer's two-step verification after recording two identity
-- checks and a ticket reference. It takes effect no earlier than 24 hours
-- later, at the customer's next password sign-in, unless it was cancelled.
-- The cancel link is stored only as a SHA-256 hash (D-2).
CREATE TABLE mfa_resets (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    identity_id CHAR(32) CHARACTER SET ascii NOT NULL,
    staff_id CHAR(32) CHARACTER SET ascii NOT NULL,
    checks VARCHAR(200) CHARACTER SET ascii NOT NULL,
    reference VARCHAR(32) CHARACTER SET ascii NOT NULL,
    created_at DATETIME(6) NOT NULL,
    effective_at DATETIME(6) NOT NULL,
    cancel_token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    cancelled_at DATETIME(6) NULL,
    cancelled_by VARCHAR(40) CHARACTER SET ascii NULL,
    completed_at DATETIME(6) NULL,
    UNIQUE KEY uq_mfa_resets_cancel_token (cancel_token_hash),
    KEY idx_mfa_resets_identity (identity_id, cancelled_at, completed_at),
    KEY idx_mfa_resets_created (created_at),
    CONSTRAINT fk_mfa_resets_identity FOREIGN KEY (identity_id) REFERENCES identities (id),
    CONSTRAINT chk_mfa_resets_delay CHECK (effective_at > created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
