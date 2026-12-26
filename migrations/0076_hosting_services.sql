-- Shared hosting, part 3 (THREAT-MODEL-HOSTING.md HO-9 to HO-18, HO-31 to
-- HO-34): the account behind a paid hosting line, and one-time requests to
-- open cPanel. Every CHECK guards NULLs, because a CHECK that evaluates to
-- NULL passes.
CREATE TABLE hosting_services (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    order_id CHAR(32) CHARACTER SET ascii NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    domain VARCHAR(253) CHARACTER SET ascii NOT NULL,
    plan_id CHAR(32) CHARACTER SET ascii NOT NULL,
    package VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    cycle VARCHAR(16) CHARACTER SET ascii NOT NULL,
    server_id CHAR(32) CHARACTER SET ascii NOT NULL,
    user_name CHAR(8) CHARACTER SET ascii NOT NULL,
    -- creating: chosen and written before the first call. abandoned: its job failed and nothing was created.
    state VARCHAR(10) CHARACTER SET ascii NOT NULL,
    simulated TINYINT(1) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    activated_at DATETIME(6) NULL,
    paid_until DATETIME(6) NULL,
    state_changed_at DATETIME(6) NOT NULL,
    -- HO-9: one live service per domain. NULLs are not compared, so ended services do not count.
    live_domain VARCHAR(253) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN state IN ('terminated', 'abandoned') THEN NULL ELSE domain END) STORED,
    live_line VARCHAR(40) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN state = 'abandoned' THEN NULL ELSE CONCAT(order_id, '-', line_no) END) STORED,
    UNIQUE KEY uq_hosting_services_domain (live_domain),
    UNIQUE KEY uq_hosting_services_line (live_line),
    UNIQUE KEY uq_hosting_services_user (user_name),
    KEY idx_hosting_services_account (account_id, created_at),
    KEY idx_hosting_services_server (server_id, state),
    KEY idx_hosting_services_created (created_at),
    CONSTRAINT fk_hosting_services_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_hosting_services_line FOREIGN KEY (order_id, line_no) REFERENCES order_line_hosting (order_id, line_no),
    CONSTRAINT fk_hosting_services_plan FOREIGN KEY (plan_id) REFERENCES catalogue_plans (id),
    CONSTRAINT fk_hosting_services_server FOREIGN KEY (server_id) REFERENCES hosting_servers (id),
    CONSTRAINT chk_hosting_services_state CHECK (state IN ('creating', 'active', 'suspended', 'terminated', 'abandoned')),
    CONSTRAINT chk_hosting_services_simulated CHECK (simulated IN (0, 1)),
    CONSTRAINT chk_hosting_services_user CHECK (REGEXP_LIKE(user_name, '^[a-z][a-z0-9]{7}$', 'c') AND user_name NOT LIKE 'test%'),
    CONSTRAINT chk_hosting_services_active CHECK (
        (state IN ('creating', 'abandoned') AND activated_at IS NULL AND paid_until IS NULL)
        OR (state IN ('active', 'suspended', 'terminated') AND activated_at IS NOT NULL AND paid_until IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-16: one row per press of "Open cPanel", deleted when read or after a few minutes.
-- The link is sealed to a key only the browser that asked holds.
CREATE TABLE hosting_open_requests (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    identity_id CHAR(32) CHARACTER SET ascii NOT NULL,
    app VARCHAR(8) CHARACTER SET ascii NOT NULL,
    public_key CHAR(44) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    answered_at DATETIME(6) NULL,
    code VARCHAR(32) CHARACTER SET ascii NULL,
    sealed_link TEXT CHARACTER SET ascii COLLATE ascii_bin NULL,
    KEY idx_hosting_open_requests_due (answered_at, requested_at),
    CONSTRAINT fk_hosting_open_requests_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT chk_hosting_open_requests_app CHECK (app IN ('cpanel', 'email')),
    CONSTRAINT chk_hosting_open_requests_answer CHECK (
        (answered_at IS NULL AND code IS NULL AND sealed_link IS NULL)
        OR (answered_at IS NOT NULL AND code IS NOT NULL AND (code = 'ready') = (sealed_link IS NOT NULL))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-6: the accounts of the simulated server. Always empty in production.
CREATE TABLE hosting_simulated_accounts (
    server_id CHAR(32) CHARACTER SET ascii NOT NULL,
    user_name CHAR(8) CHARACTER SET ascii NOT NULL,
    domain VARCHAR(253) CHARACTER SET ascii NOT NULL,
    package VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (server_id, user_name),
    UNIQUE KEY uq_hosting_simulated_accounts_domain (server_id, domain),
    CONSTRAINT fk_hosting_simulated_accounts_server FOREIGN KEY (server_id) REFERENCES hosting_servers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
