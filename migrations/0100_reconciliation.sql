-- Nightly reconciliation (THREAT-MODEL-RECONCILIATION.md): what is compared and
-- when, the differences found, and what staff wrote about them.
-- rollback: yes, older code never reads these tables
CREATE TABLE reconciliation_sources (
    -- 'paystack', 'registrar:spaceship' or 'hosting:<server id>'.
    source VARCHAR(48) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    area VARCHAR(8) CHARACTER SET ascii NOT NULL,
    label VARCHAR(100) NOT NULL,
    requested_at DATETIME(6) NULL,
    tried_at DATETIME(6) NULL,
    -- RC-8: when a comparison was last complete, and why the last try was not.
    completed_at DATETIME(6) NULL,
    code VARCHAR(32) CHARACTER SET ascii NULL,
    compared INT UNSIGNED NOT NULL DEFAULT 0,
    -- RC-T8: more differences than were listed.
    cut_off TINYINT(1) NOT NULL DEFAULT 0,
    CONSTRAINT chk_reconciliation_sources_area CHECK (area IN ('payments', 'domains', 'hosting')),
    CONSTRAINT chk_reconciliation_sources_code CHECK (code IS NULL OR REGEXP_LIKE(code, '^[a-z][a-z_]{0,31}$', 'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE reconciliation_differences (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    source VARCHAR(48) CHARACTER SET ascii NOT NULL,
    area VARCHAR(8) CHARACTER SET ascii NOT NULL,
    label VARCHAR(100) NOT NULL,
    kind VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject VARCHAR(200) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ours VARCHAR(100) CHARACTER SET ascii NOT NULL,
    theirs VARCHAR(100) CHARACTER SET ascii NOT NULL,
    critical TINYINT(1) NOT NULL,
    state VARCHAR(8) CHARACTER SET ascii NOT NULL,
    first_seen_at DATETIME(6) NOT NULL,
    last_seen_at DATETIME(6) NOT NULL,
    state_changed_at DATETIME(6) NOT NULL,
    -- NULL: the comparison itself opened or closed it.
    changed_by CHAR(32) CHARACTER SET ascii NULL,
    -- RC-11: when it was reported, or that it needs no email.
    told_at DATETIME(6) NULL,
    UNIQUE KEY uq_reconciliation_differences_subject (source, kind, subject),
    KEY idx_reconciliation_differences_state (state, critical, last_seen_at),
    KEY idx_reconciliation_differences_told (told_at, critical, state),
    CONSTRAINT fk_reconciliation_differences_staff FOREIGN KEY (changed_by) REFERENCES staff_members (id),
    CONSTRAINT chk_reconciliation_differences_area CHECK (area IN ('payments', 'domains', 'hosting')),
    CONSTRAINT chk_reconciliation_differences_state CHECK (state IN ('open', 'seen', 'solved')),
    CONSTRAINT chk_reconciliation_differences_critical CHECK (critical IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- RC-12: written once.
CREATE TABLE reconciliation_notes (
    seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    difference_id CHAR(32) CHARACTER SET ascii NOT NULL,
    staff_id CHAR(32) CHARACTER SET ascii NOT NULL,
    body VARCHAR(1000) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    KEY idx_reconciliation_notes_difference (difference_id, seq),
    CONSTRAINT fk_reconciliation_notes_difference FOREIGN KEY (difference_id) REFERENCES reconciliation_differences (id),
    CONSTRAINT fk_reconciliation_notes_staff FOREIGN KEY (staff_id) REFERENCES staff_members (id),
    CONSTRAINT chk_reconciliation_notes_body CHECK (body <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
