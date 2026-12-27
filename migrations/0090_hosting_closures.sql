-- Shared hosting, part 8a (THREAT-MODEL-HOSTING.md HO-82, HO-84, HO-85): the
-- days between the end of a service and the day its files may be deleted.
-- Nothing here deletes an account. Every CHECK guards NULLs, because a CHECK
-- that evaluates to NULL passes.
CREATE TABLE hosting_closures (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    ended_at DATETIME(6) NOT NULL,
    -- The files stay at least until then; the last warning can only move it later.
    kept_until DATETIME(6) NOT NULL,
    -- When the last warning was emailed; it stays empty while there is nobody to write to.
    noticed_at DATETIME(6) NULL,
    -- HO-85: the one invoice that brings it back.
    comeback_renewal_id CHAR(32) CHARACTER SET ascii NULL,
    closed_at DATETIME(6) NULL,
    close_code VARCHAR(10) CHARACTER SET ascii NULL,
    open_service CHAR(32) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN closed_at IS NULL THEN service_id ELSE NULL END) STORED,
    UNIQUE KEY uq_hosting_closures_open (open_service),
    UNIQUE KEY uq_hosting_closures_comeback (comeback_renewal_id),
    KEY idx_hosting_closures_service (service_id),
    KEY idx_hosting_closures_kept (closed_at, kept_until),
    CONSTRAINT fk_hosting_closures_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT fk_hosting_closures_comeback FOREIGN KEY (comeback_renewal_id) REFERENCES hosting_renewals (id),
    CONSTRAINT chk_hosting_closures_kept CHECK (kept_until > ended_at),
    CONSTRAINT chk_hosting_closures_closed CHECK (
        (closed_at IS NULL AND close_code IS NULL)
        OR (closed_at IS NOT NULL AND close_code IS NOT NULL AND close_code = 'returned' AND comeback_renewal_id IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-84: kept for a dispute, a request by an authority or a customer who is being helped. A hold is lifted, never removed.
CREATE TABLE hosting_closure_holds (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    closure_id CHAR(32) CHARACTER SET ascii NOT NULL,
    held_at DATETIME(6) NOT NULL,
    held_by CHAR(32) CHARACTER SET ascii NOT NULL,
    note VARCHAR(500) NOT NULL,
    lifted_at DATETIME(6) NULL,
    lifted_by CHAR(32) CHARACTER SET ascii NULL,
    lift_note VARCHAR(500) NULL,
    open_closure CHAR(32) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN lifted_at IS NULL THEN closure_id ELSE NULL END) STORED,
    UNIQUE KEY uq_hosting_closure_holds_open (open_closure),
    KEY idx_hosting_closure_holds_closure (closure_id),
    CONSTRAINT fk_hosting_closure_holds_closure FOREIGN KEY (closure_id) REFERENCES hosting_closures (id),
    CONSTRAINT chk_hosting_closure_holds_lifted CHECK ((lifted_at IS NULL) = (lifted_by IS NULL) AND (lifted_at IS NULL) = (lift_note IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Services that ended before this table existed.
INSERT INTO hosting_closures (id, service_id, ended_at, kept_until)
SELECT LOWER(HEX(RANDOM_BYTES(16))), s.id, s.state_changed_at, DATE_ADD(s.state_changed_at, INTERVAL 14 DAY) FROM hosting_services s WHERE s.state = 'terminated';
