-- Existing domains that reach their customer without staff: by the owner's
-- confirmed email, or by a code sent to the old email
-- (THREAT-MODEL-EXISTING-DOMAINS.md ED-3, ED-8 to ED-10, ED-20).
ALTER TABLE registrar_domains
    -- ED-3: keyed, so the table alone does not give the address away; and which key made it.
    ADD COLUMN owner_hash CHAR(64) CHARACTER SET ascii NULL,
    ADD COLUMN owner_key VARCHAR(32) CHARACTER SET ascii NULL,
    -- Set when a customer's confirmed email looks like the owner's; the worker then reads both sides again.
    ADD COLUMN match_due_at DATETIME(6) NULL,
    ADD KEY idx_registrar_domains_owner_hash (owner_hash),
    ADD KEY idx_registrar_domains_match (match_due_at);

-- Which confirmed emails were already compared with the list; a changed email is compared again.
CREATE TABLE existing_domain_email_checks (
    identity_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    email_lookup CHAR(64) CHARACTER SET ascii NOT NULL,
    checked_at DATETIME(6) NOT NULL,
    CONSTRAINT fk_existing_domain_email_checks_identity FOREIGN KEY (identity_id) REFERENCES identities (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ED-9: addresses that prove nothing: "name@example.com", or "@example.com" for all of a company's.
CREATE TABLE domain_shared_emails (
    address VARCHAR(254) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    added_by CHAR(32) CHARACTER SET ascii NOT NULL,
    added_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ED-10: "I already have a domain with Paxofi". A row says nothing about whether we hold the domain.
CREATE TABLE domain_claims (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    name VARCHAR(253) CHARACTER SET ascii NOT NULL,
    state VARCHAR(9) CHARACTER SET ascii NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    registrar_domain_id CHAR(32) CHARACTER SET ascii NULL,
    owner_hash CHAR(64) CHARACTER SET ascii NULL,
    code_hash VARCHAR(255) CHARACTER SET ascii NULL,
    sent_at DATETIME(6) NULL,
    tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(6) NOT NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    finished_at DATETIME(6) NULL,
    KEY idx_domain_claims_due (state, next_attempt_at),
    KEY idx_domain_claims_domain (registrar_domain_id, sent_at),
    KEY idx_domain_claims_requested (requested_at),
    CONSTRAINT fk_domain_claims_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_domain_claims_entry FOREIGN KEY (registrar_domain_id) REFERENCES registrar_domains (id),
    CONSTRAINT chk_domain_claims_state CHECK (state IN ('requested', 'sent', 'confirmed', 'done', 'refused', 'failed')),
    CONSTRAINT chk_domain_claims_sent CHECK (state NOT IN ('sent', 'confirmed', 'done') OR (registrar_domain_id IS NOT NULL AND owner_hash IS NOT NULL AND code_hash IS NOT NULL AND sent_at IS NOT NULL)),
    CONSTRAINT chk_domain_claims_finished CHECK ((state IN ('done', 'refused', 'failed')) = (finished_at IS NOT NULL)),
    CONSTRAINT chk_domain_claims_code CHECK (last_code IS NULL OR last_code REGEXP '^[a-z][a-z_]{0,31}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
