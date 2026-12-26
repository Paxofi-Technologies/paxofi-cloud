-- Shared hosting, part 7b (THREAT-MODEL-HOSTING.md HO-50 to HO-53, HO-55,
-- HO-56): suspending, bringing back, ending and not renewing. Every CHECK
-- guards NULLs, because a CHECK that evaluates to NULL passes.
ALTER TABLE hosting_services
    -- HO-56: 0 when the customer turned renewal off.
    ADD COLUMN renew TINYINT(1) NOT NULL DEFAULT 1,
    -- HO-64: set while the server may not match the open rows of hosting_suspensions, until it was seen to.
    ADD COLUMN sync_at DATETIME(6) NULL,
    ADD COLUMN sync_tries SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN sync_code VARCHAR(32) CHARACTER SET ascii NULL,
    ADD KEY idx_hosting_services_sync (sync_at),
    ADD CONSTRAINT chk_hosting_services_renew CHECK (renew IN (0, 1));

-- HO-55: an ended service keeps its domain, because the account is still on the server.
ALTER TABLE hosting_services
    MODIFY COLUMN live_domain VARCHAR(253) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN state = 'abandoned' THEN NULL ELSE domain END) STORED;

-- HO-53: why an account is off, one open row per service and reason.
CREATE TABLE hosting_suspensions (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(8) CHARACTER SET ascii NOT NULL,
    -- What the server is told.
    server_reason VARCHAR(80) CHARACTER SET ascii NOT NULL,
    opened_at DATETIME(6) NOT NULL,
    -- When the server was seen to have it suspended.
    suspended_at DATETIME(6) NULL,
    closed_at DATETIME(6) NULL,
    -- paid; withdrawn: no longer due before the server was told; lifted: by staff.
    close_code VARCHAR(10) CHARACTER SET ascii NULL,
    open_reason VARCHAR(41) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN closed_at IS NULL THEN CONCAT(service_id, '-', reason) ELSE NULL END) STORED,
    UNIQUE KEY uq_hosting_suspensions_open (open_reason),
    KEY idx_hosting_suspensions_service (service_id, closed_at),
    KEY idx_hosting_suspensions_opened (opened_at),
    CONSTRAINT fk_hosting_suspensions_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT chk_hosting_suspensions_reason CHECK (reason IN ('billing', 'abuse', 'staff')),
    CONSTRAINT chk_hosting_suspensions_closed CHECK (
        (closed_at IS NULL AND close_code IS NULL)
        OR (closed_at IS NOT NULL AND close_code IS NOT NULL AND close_code IN ('paid', 'withdrawn', 'lifted'))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-56: the one notice before a service that is not renewed ends, written with its email.
CREATE TABLE hosting_ending_notices (
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    term_end DATETIME(6) NOT NULL,
    -- 0 when the account had no owner to write to.
    emailed TINYINT(1) NOT NULL,
    sent_at DATETIME(6) NOT NULL,
    PRIMARY KEY (service_id, term_end),
    CONSTRAINT fk_hosting_ending_notices_service FOREIGN KEY (service_id) REFERENCES hosting_services (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-51: a day (in Lagos) on which too many services were due to be suspended. Its list never changes.
CREATE TABLE hosting_suspension_holds (
    day DATE NOT NULL PRIMARY KEY,
    wanted INT UNSIGNED NOT NULL,
    active INT UNSIGNED NOT NULL,
    held_at DATETIME(6) NOT NULL,
    released_at DATETIME(6) NULL,
    released_by CHAR(32) CHARACTER SET ascii NULL,
    CONSTRAINT chk_hosting_suspension_holds_released CHECK ((released_at IS NULL) = (released_by IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE hosting_suspension_hold_services (
    day DATE NOT NULL,
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    PRIMARY KEY (day, service_id),
    KEY idx_hosting_suspension_hold_services_service (service_id),
    CONSTRAINT fk_hosting_suspension_hold_services_day FOREIGN KEY (day) REFERENCES hosting_suspension_holds (day),
    CONSTRAINT fk_hosting_suspension_hold_services_service FOREIGN KEY (service_id) REFERENCES hosting_services (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-6: the simulated server can suspend too.
ALTER TABLE hosting_simulated_accounts
    ADD COLUMN suspend_reason VARCHAR(80) CHARACTER SET ascii NULL;
