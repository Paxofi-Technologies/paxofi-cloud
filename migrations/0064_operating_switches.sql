-- Operating switches (THREAT-MODEL-OPERATING-SWITCHES.md OS-1 to OS-13).
-- operating_switches holds the current state of each switch and scope
-- (scope '' for a global switch, else the registrar). operating_switch_changes
-- is the append-only history: each request to turn on (open until approved by
-- a different staff member, cancelled or expired after 24 hours) and each
-- turn-off (done at once). Only the state and decision columns ever move.
CREATE TABLE operating_switches (
    switch_key VARCHAR(40) CHARACTER SET ascii NOT NULL,
    scope VARCHAR(40) CHARACTER SET ascii NOT NULL,
    is_on TINYINT(1) NOT NULL,
    changed_at DATETIME(6) NOT NULL,
    changed_by VARCHAR(40) CHARACTER SET ascii NOT NULL,
    change_id CHAR(32) CHARACTER SET ascii NULL,
    PRIMARY KEY (switch_key, scope),
    CONSTRAINT chk_operating_switches_is_on CHECK (is_on IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE operating_switch_changes (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    switch_key VARCHAR(40) CHARACTER SET ascii NOT NULL,
    scope VARCHAR(40) CHARACTER SET ascii NOT NULL,
    action ENUM('turn_on', 'turn_off') NOT NULL,
    reason VARCHAR(500) NOT NULL,
    requested_by CHAR(32) CHARACTER SET ascii NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    expires_at DATETIME(6) NULL,
    state ENUM('open', 'approved', 'cancelled', 'expired', 'done') NOT NULL,
    decided_by VARCHAR(40) CHARACTER SET ascii NULL,
    decided_at DATETIME(6) NULL,
    KEY idx_operating_switch_changes_switch (switch_key, scope, state),
    KEY idx_operating_switch_changes_requested (requested_at),
    CONSTRAINT chk_operating_switch_changes_reason CHECK (CHAR_LENGTH(reason) BETWEEN 1 AND 500)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- OS-13: renewals already run at these five registrars, so they start on.
-- Every other switch starts off (OS-5).
INSERT INTO operating_switches (switch_key, scope, is_on, changed_at, changed_by, change_id) VALUES
    ('renewals', 'domainnameapi', 1, UTC_TIMESTAMP(6), 'migration', NULL),
    ('renewals', 'namecheap', 1, UTC_TIMESTAMP(6), 'migration', NULL),
    ('renewals', 'spaceship', 1, UTC_TIMESTAMP(6), 'migration', NULL),
    ('renewals', 'dynadot', 1, UTC_TIMESTAMP(6), 'migration', NULL),
    ('renewals', 'go54', 1, UTC_TIMESTAMP(6), 'migration', NULL);
