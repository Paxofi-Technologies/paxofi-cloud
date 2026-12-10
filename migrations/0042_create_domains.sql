-- Registered domains (THREAT-MODEL-PROVISIONING.md PV-23). One row per paid
-- order line, written by the registration handler when the registrar
-- confirms the domain is ours. `simulated` marks domains "registered" by the
-- staging simulator (PV-16). The runtime user may only SELECT and INSERT.

CREATE TABLE domains (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    order_id CHAR(32) CHARACTER SET ascii NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    name VARCHAR(253) CHARACTER SET ascii NOT NULL,
    registrar VARCHAR(32) CHARACTER SET ascii NOT NULL,
    provider_ref VARCHAR(64) CHARACTER SET ascii NULL,
    simulated TINYINT(1) NOT NULL,
    registered_at DATETIME(6) NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_domains_line (order_id, line_no),
    KEY idx_domains_account (account_id, name),
    KEY idx_domains_name (name),
    CONSTRAINT fk_domains_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_domains_line FOREIGN KEY (order_id, line_no) REFERENCES order_lines (order_id, line_no),
    CONSTRAINT chk_domains_name CHECK (name REGEXP '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?[.])+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$'),
    CONSTRAINT chk_domains_ref CHECK (provider_ref IS NULL OR provider_ref REGEXP '^[A-Za-z0-9._:-]{1,64}$'),
    CONSTRAINT chk_domains_simulated CHECK (simulated IN (0, 1)),
    CONSTRAINT chk_domains_dates CHECK (expires_at > registered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
