-- Read-only registrar API checks (THREAT-MODEL-DOMAIN-PRICING.md GO-10,
-- GO-T9). Each check makes a registrar's fixed read calls once and keeps,
-- per call, only the HTTP status, a fixed outcome, the content family, the
-- body size and the value-free shape (field names and types). No value from
-- a reply is ever stored. Append-only for the runtime user.
CREATE TABLE registrar_api_checks (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    provider VARCHAR(32) CHARACTER SET ascii NOT NULL,
    trigger_kind VARCHAR(16) CHARACTER SET ascii NOT NULL,
    checked_at DATETIME(6) NOT NULL,
    outcome VARCHAR(16) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(32) CHARACTER SET ascii NULL,
    KEY idx_registrar_api_checks_latest (provider, checked_at),
    CONSTRAINT chk_registrar_api_checks_id CHECK (REGEXP_LIKE(id, '^[0-9a-f]{32}$', 'c')),
    CONSTRAINT chk_registrar_api_checks_provider CHECK (provider IN ('go54')),
    CONSTRAINT chk_registrar_api_checks_trigger CHECK (trigger_kind IN ('manual', 'cli')),
    CONSTRAINT chk_registrar_api_checks_outcome CHECK ((outcome = 'done' AND reason IS NULL) OR (outcome = 'failed' AND reason IS NOT NULL AND REGEXP_LIKE(reason, '^[a-z][a-z_]{0,31}$', 'c')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE registrar_api_check_items (
    check_id CHAR(32) CHARACTER SET ascii NOT NULL,
    seq TINYINT UNSIGNED NOT NULL,
    operation VARCHAR(32) CHARACTER SET ascii NOT NULL,
    http_status SMALLINT UNSIGNED NOT NULL,
    outcome VARCHAR(24) CHARACTER SET ascii NOT NULL,
    content_kind VARCHAR(8) CHARACTER SET ascii NOT NULL,
    body_bytes INT UNSIGNED NOT NULL,
    -- Field names and types only (GO-10); printable ASCII, at most 4,000 characters.
    shape VARCHAR(4000) CHARACTER SET ascii NULL,
    PRIMARY KEY (check_id, seq),
    CONSTRAINT fk_registrar_api_check_items_check FOREIGN KEY (check_id) REFERENCES registrar_api_checks (id),
    CONSTRAINT chk_registrar_api_check_items_seq CHECK (seq < 20),
    CONSTRAINT chk_registrar_api_check_items_operation CHECK (REGEXP_LIKE(operation, '^[a-z][a-z_]{0,31}$', 'c')),
    CONSTRAINT chk_registrar_api_check_items_status CHECK (http_status <= 599),
    CONSTRAINT chk_registrar_api_check_items_outcome CHECK (outcome IN ('ok', 'not_json', 'unauthorised', 'not_found', 'method_not_allowed', 'rate_limited', 'provider_error', 'transport')),
    CONSTRAINT chk_registrar_api_check_items_content CHECK (content_kind IN ('json', 'html', 'text', 'xml', 'other', 'none')),
    CONSTRAINT chk_registrar_api_check_items_bytes CHECK (body_bytes <= 16777216),
    CONSTRAINT chk_registrar_api_check_items_shape CHECK (shape IS NULL OR (CHAR_LENGTH(shape) BETWEEN 1 AND 4000 AND REGEXP_LIKE(shape, '^[ -~]+$', 'c')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
