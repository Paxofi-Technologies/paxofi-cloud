-- Checking on demand and seeing webhooks arrive (THREAT-MODEL-PAYMENTS.md
-- §13.3, ER-7 to ER-9).

-- ER-8: the outcome of the last outside-refund check on a payment.
ALTER TABLE external_refund_checks
    ADD COLUMN last_checked_at DATETIME(6) NULL,
    ADD COLUMN last_result VARCHAR(16) CHARACTER SET ascii NULL,
    ADD COLUMN last_error VARCHAR(32) CHARACTER SET ascii NULL,
    ADD CONSTRAINT chk_external_refund_checks_result CHECK (last_result IS NULL OR last_result IN ('none', 'found', 'unverifiable', 'failed', 'no_transaction')),
    ADD CONSTRAINT chk_external_refund_checks_error CHECK (last_error IS NULL OR last_error REGEXP '^[a-z0-9_]{1,32}$');

-- ER-9: the last genuine and the last rejected webhook, one row per gateway.
-- No payload, IP address or reference is kept.
CREATE TABLE gateway_webhook_status (
    gateway VARCHAR(16) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    last_genuine_at DATETIME(6) NULL,
    last_genuine_event VARCHAR(48) CHARACTER SET ascii NULL,
    last_rejected_at DATETIME(6) NULL,
    last_rejected_reason VARCHAR(32) CHARACTER SET ascii NULL,
    CONSTRAINT chk_gateway_webhook_status_gateway CHECK (gateway IN ('paystack', 'flutterwave')),
    CONSTRAINT chk_gateway_webhook_status_event CHECK (last_genuine_event IS NULL OR last_genuine_event REGEXP '^[a-z]+([.][a-z_]+){1,2}$'),
    CONSTRAINT chk_gateway_webhook_status_reason CHECK (last_rejected_reason IS NULL OR last_rejected_reason REGEXP '^[a-z_]{1,32}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
