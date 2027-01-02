-- Connecting a domain to the hosting bought with it (THREAT-MODEL-HOSTING.md
-- HO-99 to HO-101). One row per hosting service, so it happens once and is
-- never put back later. The provider worker is the only writer.
-- rollback: yes, older code never reads or writes this table
CREATE TABLE hosting_domain_links (
    service_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    next_at DATETIME(6) NOT NULL,
    connected_at DATETIME(6) NULL,
    -- The sender rule (SPF) and the signing key (DKIM) are each added once.
    sender_done TINYINT(1) NOT NULL DEFAULT 0,
    key_done TINYINT(1) NOT NULL DEFAULT 0,
    told_at DATETIME(6) NULL,
    finished_at DATETIME(6) NULL,
    result VARCHAR(12) CHARACTER SET ascii NULL,
    KEY idx_hosting_domain_links_due (finished_at, next_at),
    CONSTRAINT fk_hosting_domain_links_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT chk_hosting_domain_links_done CHECK (sender_done IN (0, 1) AND key_done IN (0, 1)),
    CONSTRAINT chk_hosting_domain_links_connected CHECK (connected_at IS NOT NULL OR (sender_done = 0 AND key_done = 0 AND told_at IS NULL)),
    CONSTRAINT chk_hosting_domain_links_finished CHECK ((finished_at IS NULL) = (result IS NULL)),
    CONSTRAINT chk_hosting_domain_links_result CHECK (result IS NULL OR result IN ('connected', 'left_alone', 'gave_up', 'before'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Hosting made before this existed is never touched.
INSERT INTO hosting_domain_links (service_id, next_at, finished_at, result)
SELECT id, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), 'before' FROM hosting_services;
