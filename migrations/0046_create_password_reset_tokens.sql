-- Customer password reset links (SRS IAM-012; threat model
-- THREAT-MODEL-IDENTITY D-1, D-2, D-8, T-25..T-27). Tokens are stored only as
-- SHA-256 hashes, last 30 minutes and work once. A new request replaces every
-- unused link of the identity, and a completed reset removes the rest.
CREATE TABLE password_reset_tokens (
    token_hash CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    identity_id CHAR(32) CHARACTER SET ascii NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    used_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_password_reset_identity (identity_id),
    CONSTRAINT fk_password_reset_identity FOREIGN KEY (identity_id) REFERENCES identities (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
