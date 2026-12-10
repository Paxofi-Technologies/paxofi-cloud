-- Provisioning jobs (THREAT-MODEL-PROVISIONING.md PV-1 to PV-12; SRS
-- PRV-001…006). One job per order line and kind, created in the same
-- transaction that moves a paid order to 'fulfilling'. Jobs hold references
-- only, never customer data or provider replies. The runtime user may update
-- only the state columns; the event timeline is append-only (RuntimeGrants).

CREATE TABLE provisioning_jobs (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    order_id CHAR(32) CHARACTER SET ascii NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    kind VARCHAR(24) CHARACTER SET ascii NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- 1 when the last attempt may have reached the provider (PV-7).
    uncertain TINYINT(1) NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(6) NULL,
    lease_token CHAR(32) CHARACTER SET ascii NULL,
    lease_expires_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    provider_ref VARCHAR(64) CHARACTER SET ascii NULL,
    created_at DATETIME(6) NOT NULL,
    state_changed_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_provisioning_jobs_line (order_id, line_no, kind),
    KEY idx_provisioning_jobs_due (state, next_attempt_at),
    KEY idx_provisioning_jobs_lease (state, lease_expires_at),
    CONSTRAINT fk_provisioning_jobs_line FOREIGN KEY (order_id, line_no) REFERENCES order_lines (order_id, line_no),
    CONSTRAINT chk_provisioning_jobs_kind CHECK (kind IN ('domain_register')),
    CONSTRAINT chk_provisioning_jobs_state CHECK (state IN ('queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff')),
    CONSTRAINT chk_provisioning_jobs_attempts CHECK (attempts <= 6),
    CONSTRAINT chk_provisioning_jobs_code CHECK (last_code IS NULL OR last_code REGEXP '^[a-z][a-z_]{0,31}$'),
    CONSTRAINT chk_provisioning_jobs_ref CHECK (provider_ref IS NULL OR provider_ref REGEXP '^[A-Za-z0-9._:-]{1,64}$'),
    CONSTRAINT chk_provisioning_jobs_lease CHECK ((state = 'running') = (lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)),
    CONSTRAINT chk_provisioning_jobs_due CHECK (state NOT IN ('queued', 'retry_wait') OR next_attempt_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE provisioning_job_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    job_id CHAR(32) CHARACTER SET ascii NOT NULL,
    at DATETIME(6) NOT NULL,
    event VARCHAR(16) CHARACTER SET ascii NOT NULL,
    attempt TINYINT UNSIGNED NOT NULL,
    code VARCHAR(32) CHARACTER SET ascii NULL,
    KEY idx_provisioning_job_events_job (job_id, id),
    CONSTRAINT fk_provisioning_job_events_job FOREIGN KEY (job_id) REFERENCES provisioning_jobs (id),
    CONSTRAINT chk_provisioning_job_events_event CHECK (event IN ('created', 'claimed', 'succeeded', 'retry', 'failed', 'needs_staff', 'lease_expired')),
    CONSTRAINT chk_provisioning_job_events_code CHECK (code IS NULL OR code REGEXP '^[a-z][a-z_]{0,31}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
