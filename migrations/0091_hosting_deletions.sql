-- Shared hosting, part 8b (THREAT-MODEL-HOSTING.md HO-83, HO-84, HO-86 to
-- HO-91): a member of staff approves the deletion of an ended account, and
-- the worker looks at everything again before it deletes it. Every CHECK
-- guards NULLs, because a CHECK that evaluates to NULL passes.
CREATE TABLE hosting_deletions (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    closure_id CHAR(32) CHARACTER SET ascii NOT NULL,
    approved_at DATETIME(6) NOT NULL,
    approved_by CHAR(32) CHARACTER SET ascii NOT NULL,
    -- approved: waits for the worker. sent: stored before the one call; only looked at from then on. deleted: the server no longer has it.
    -- staff: something was not as expected (code). void: held, or no longer due, before it was sent.
    state VARCHAR(10) CHARACTER SET ascii NOT NULL,
    state_changed_at DATETIME(6) NOT NULL,
    code VARCHAR(32) CHARACTER SET ascii NULL,
    sent_at DATETIME(6) NULL,
    -- HO-87: the day of the backup the server named, on another machine.
    backup_on DATE NULL,
    open_closure CHAR(32) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN state IN ('void', 'staff') THEN NULL ELSE closure_id END) STORED,
    UNIQUE KEY uq_hosting_deletions_open (open_closure),
    KEY idx_hosting_deletions_closure (closure_id),
    KEY idx_hosting_deletions_approved (approved_at),
    KEY idx_hosting_deletions_state (state, state_changed_at),
    CONSTRAINT fk_hosting_deletions_closure FOREIGN KEY (closure_id) REFERENCES hosting_closures (id),
    CONSTRAINT chk_hosting_deletions_state CHECK (
        (state IN ('approved', 'void') AND code IS NULL AND sent_at IS NULL AND backup_on IS NULL)
        OR (state IN ('sent', 'deleted') AND code IS NULL AND sent_at IS NOT NULL AND backup_on IS NOT NULL)
        OR (state = 'staff' AND code IS NOT NULL AND (sent_at IS NULL) = (backup_on IS NULL))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-83, HO-87: the newest backup on another machine, as the server last told us.
ALTER TABLE hosting_closures
    ADD COLUMN backup_on DATE NULL,
    ADD COLUMN backup_read_at DATETIME(6) NULL,
    DROP CHECK chk_hosting_closures_closed,
    ADD CONSTRAINT chk_hosting_closures_closed CHECK (
        (closed_at IS NULL AND close_code IS NULL)
        OR (closed_at IS NOT NULL AND close_code IS NOT NULL AND (close_code = 'deleted' OR (close_code = 'returned' AND comeback_renewal_id IS NOT NULL)))
    );

-- HO-91: when the account was seen to be gone from its server. Its domain can then be ordered again; its user name is never used again.
ALTER TABLE hosting_services
    ADD COLUMN removed_at DATETIME(6) NULL,
    ADD CONSTRAINT chk_hosting_services_removed CHECK (removed_at IS NULL OR state = 'terminated');
ALTER TABLE hosting_services
    MODIFY COLUMN live_domain VARCHAR(253) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN state = 'abandoned' OR removed_at IS NOT NULL THEN NULL ELSE domain END) STORED;

-- HO-88: the second token of a hosting server, for deleting only.
ALTER TABLE provider_credential_intake DROP CHECK chk_credential_intake_provider;
ALTER TABLE provider_credential_intake ADD CONSTRAINT chk_credential_intake_provider CHECK (provider IN ('domainnameapi', 'namecheap', 'dynadot', 'spaceship', 'go54', 'hetzner', 'vultr', 'powerdns', 'whm', 'whmdel', 'paystack', 'flutterwave'));
