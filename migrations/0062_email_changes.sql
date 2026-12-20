-- Customer email change (SRS IAM-015; threat model THREAT-MODEL-IDENTITY
-- §6.34, T-28, T-70..T-75). Links are stored only as SHA-256 hashes (D-2).
--
-- email_change_requests: a confirmation link sent to the new address. It
-- lasts 24 hours and works once; a new request replaces every unused link of
-- the identity.
CREATE TABLE email_change_requests (
    token_hash CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    identity_id CHAR(32) CHARACTER SET ascii NOT NULL,
    new_email VARCHAR(254) CHARACTER SET ascii NOT NULL,
    new_email_lookup CHAR(64) CHARACTER SET ascii NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    used_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_email_change_requests_identity (identity_id),
    CONSTRAINT fk_email_change_requests_identity FOREIGN KEY (identity_id) REFERENCES identities (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- email_changes: one row per completed change. The undo link goes to the old
-- address and lasts 48 hours; until then the old address stays reserved
-- (sign-up and email change treat it as taken) and the identity cannot change
-- its address again. The old address is personal data (open item O-5).
CREATE TABLE email_changes (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    identity_id CHAR(32) CHARACTER SET ascii NOT NULL,
    old_email VARCHAR(254) CHARACTER SET ascii NOT NULL,
    old_email_lookup CHAR(64) CHARACTER SET ascii NOT NULL,
    new_email_lookup CHAR(64) CHARACTER SET ascii NOT NULL,
    changed_at DATETIME(6) NOT NULL,
    revert_token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    revert_expires_at DATETIME(6) NOT NULL,
    reverted_at DATETIME(6) NULL,
    UNIQUE KEY uq_email_changes_revert_token (revert_token_hash),
    KEY idx_email_changes_identity (identity_id, revert_expires_at),
    KEY idx_email_changes_old_lookup (old_email_lookup, revert_expires_at),
    CONSTRAINT fk_email_changes_identity FOREIGN KEY (identity_id) REFERENCES identities (id),
    CONSTRAINT chk_email_changes_window CHECK (revert_expires_at > changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
