-- The customer's notification bell (THREAT-MODEL-NOTIFICATIONS.md NB-1 to NB-8).
-- One row per email of the allow-list, written with it: its subject, when, and
-- the part of the portal it belongs to. Never a link, code or name.
CREATE TABLE customer_notices (
    id CHAR(32) CHARACTER SET ascii NOT NULL,
    identity_id CHAR(32) CHARACTER SET ascii NOT NULL,
    area VARCHAR(16) CHARACTER SET ascii NOT NULL,
    title VARCHAR(255) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    read_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    KEY idx_customer_notices_identity (identity_id, created_at),
    KEY idx_customer_notices_created (created_at),
    CONSTRAINT fk_customer_notices_identity FOREIGN KEY (identity_id) REFERENCES identities (id),
    CONSTRAINT chk_customer_notices_area CHECK (area IN ('billing', 'domains', 'hosting', 'security')),
    CONSTRAINT chk_customer_notices_title CHECK (title <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
