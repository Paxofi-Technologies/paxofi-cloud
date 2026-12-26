-- Domains found in our registrar reseller accounts (THREAT-MODEL-EXISTING-DOMAINS.md
-- ED-1 to ED-6, ED-17, ED-18). No contact details: only a masked owner email.
CREATE TABLE registrar_domains (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    registrar VARCHAR(32) CHARACTER SET ascii NOT NULL,
    name VARCHAR(253) CHARACTER SET ascii NOT NULL,
    active TINYINT(1) NOT NULL,
    registered_at DATETIME(6) NULL,
    expires_at DATETIME(6) NULL,
    owner_hint VARCHAR(24) NULL,
    -- NULL until the owner's details have been read once.
    owner_read_at DATETIME(6) NULL,
    owner_due_at DATETIME(6) NOT NULL,
    first_seen_at DATETIME(6) NOT NULL,
    last_seen_at DATETIME(6) NOT NULL,
    -- ED-4: missing from one complete list, then gone after another at least 12 hours later.
    missing_since DATETIME(6) NULL,
    gone_at DATETIME(6) NULL,
    hidden_at DATETIME(6) NULL,
    hidden_by CHAR(32) CHARACTER SET ascii NULL,
    UNIQUE KEY uq_registrar_domains_name (registrar, name),
    KEY idx_registrar_domains_owner (owner_due_at),
    KEY idx_registrar_domains_sort (name),
    CONSTRAINT chk_registrar_domains_active CHECK (active IN (0, 1)),
    CONSTRAINT chk_registrar_domains_owner CHECK (owner_hint IS NULL OR owner_read_at IS NOT NULL),
    CONSTRAINT chk_registrar_domains_gone CHECK (gone_at IS NULL OR missing_since IS NOT NULL),
    CONSTRAINT chk_registrar_domains_hidden CHECK ((hidden_at IS NULL) = (hidden_by IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- One row per registrar: a request from staff and how the last sync went.
CREATE TABLE registrar_domain_syncs (
    registrar VARCHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    requested_at DATETIME(6) NULL,
    tried_at DATETIME(6) NULL,
    completed_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    found INT UNSIGNED NOT NULL DEFAULT 0,
    unreadable INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
