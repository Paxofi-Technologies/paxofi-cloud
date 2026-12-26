-- Shared hosting, part 1 (THREAT-MODEL-HOSTING.md HO-1 to HO-3): the pool of
-- WHM servers with their last reading, and the product hosting plans belong to.
-- A cycle with prices cannot be deleted (prices are append-only), so a cycle
-- that is no longer sold is marked instead.
-- Every CHECK guards NULLs, because a CHECK that evaluates to NULL passes.
ALTER TABLE catalogue_plan_cycles
    ADD COLUMN offered TINYINT(1) NOT NULL DEFAULT 1 AFTER cycle,
    ADD CONSTRAINT chk_catalogue_plan_cycles_offered CHECK (offered IN (0, 1));

CREATE TABLE hosting_servers (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    name VARCHAR(40) NOT NULL,
    host_name VARCHAR(190) CHARACTER SET ascii NOT NULL,
    state ENUM('open', 'full', 'draining', 'off') NOT NULL DEFAULT 'draining',
    max_accounts SMALLINT UNSIGNED NOT NULL,
    max_disk_percent TINYINT UNSIGNED NOT NULL,
    -- The last good reading: all of it, or none of it.
    read_at DATETIME(6) NULL,
    accounts INT UNSIGNED NULL,
    disk_percent TINYINT UNSIGNED NULL,
    -- The last attempt, good or not; last_code is a fixed code, never the server's text.
    tried_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    updated_by VARCHAR(32) CHARACTER SET ascii NOT NULL,
    UNIQUE KEY uq_hosting_servers_name (name),
    UNIQUE KEY uq_hosting_servers_host (host_name),
    CONSTRAINT chk_hosting_servers_host CHECK (REGEXP_LIKE(host_name, '^[a-z0-9]([a-z0-9-]*[a-z0-9])?([.][a-z0-9]([a-z0-9-]*[a-z0-9])?)+$', 'c')),
    CONSTRAINT chk_hosting_servers_accounts CHECK (max_accounts BETWEEN 1 AND 5000),
    CONSTRAINT chk_hosting_servers_disk CHECK (max_disk_percent BETWEEN 10 AND 95),
    CONSTRAINT chk_hosting_servers_reading CHECK (
        (read_at IS NULL AND accounts IS NULL AND disk_percent IS NULL)
        OR (read_at IS NOT NULL AND accounts IS NOT NULL AND disk_percent IS NOT NULL AND disk_percent <= 100)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- The WHM packages each server offered at its last good reading.
CREATE TABLE hosting_server_packages (
    server_id CHAR(32) CHARACTER SET ascii NOT NULL,
    package VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (server_id, package),
    CONSTRAINT fk_hosting_server_packages_server FOREIGN KEY (server_id) REFERENCES hosting_servers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO catalogue_products (id, slug, kind, name, description, sort_order, created_at) VALUES
    ('605f1c0de0000000000000000000000a', 'web-hosting', 'hosting', 'Web hosting', 'Shared hosting with cPanel', 10, UTC_TIMESTAMP(6));
