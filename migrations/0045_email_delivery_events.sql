-- Delivery reports from the email providers (THREAT-MODEL-TRANSACTIONAL-EMAIL
-- E-15, M-19 to M-23). Display-only: a row describes one outbox message and
-- changes nothing else. No address, subject or provider text is stored, only
-- a closed outcome, an optional fixed reason and the times. Written once; a
-- dedupe key stops the same report being stored twice.
CREATE TABLE email_delivery_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    outbox_id CHAR(32) CHARACTER SET ascii NOT NULL,
    provider VARCHAR(16) CHARACTER SET ascii NOT NULL,
    outcome VARCHAR(16) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(32) CHARACTER SET ascii NULL,
    occurred_at DATETIME(6) NOT NULL,
    received_at DATETIME(6) NOT NULL,
    dedupe_key CHAR(64) CHARACTER SET ascii NOT NULL,
    UNIQUE KEY uq_email_delivery_events_dedupe (dedupe_key),
    KEY idx_email_delivery_events_outbox (outbox_id, occurred_at),
    CONSTRAINT fk_email_delivery_events_outbox FOREIGN KEY (outbox_id) REFERENCES email_outbox (id) ON DELETE CASCADE,
    CONSTRAINT chk_email_delivery_events_provider CHECK (provider IN ('brevo', 'postmark', 'resend')),
    CONSTRAINT chk_email_delivery_events_outcome CHECK (outcome IN ('delivered', 'deferred', 'soft_bounce', 'hard_bounce', 'complaint', 'blocked', 'failed')),
    CONSTRAINT chk_email_delivery_events_reason CHECK (reason IS NULL OR reason IN ('invalid_address', 'suppressed', 'dns_error', 'spam_filter')),
    CONSTRAINT chk_email_delivery_events_dedupe CHECK (dedupe_key REGEXP '^[a-f0-9]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
