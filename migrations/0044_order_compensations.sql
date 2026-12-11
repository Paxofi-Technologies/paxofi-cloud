-- Automatic refund of lines that could not be delivered
-- (THREAT-MODEL-PROVISIONING.md §4.3, PV-33 to PV-40; THREAT-MODEL-PAYMENTS.md
-- §15, AC-1 to AC-4). A refund may now be requested by the system: then
-- `requested_via` is 'compensation' and there is no staff requester. The
-- four-eyes CHECK is unchanged. One compensation row per order, written in
-- the same transaction as the refund it creates.
ALTER TABLE refunds MODIFY requested_by CHAR(32) CHARACTER SET ascii NULL;
ALTER TABLE refunds ADD COLUMN requested_via VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'staff' AFTER requested_by;
ALTER TABLE refunds ADD CONSTRAINT chk_refunds_requested_via CHECK (requested_via IN ('staff', 'compensation'));
ALTER TABLE refunds ADD CONSTRAINT chk_refunds_requester CHECK ((requested_via = 'staff') = (requested_by IS NOT NULL));

CREATE TABLE order_compensations (
    order_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    outcome VARCHAR(12) CHARACTER SET ascii NOT NULL,
    code VARCHAR(32) CHARACTER SET ascii NULL,
    refund_id CHAR(32) CHARACTER SET ascii NULL,
    amount_minor BIGINT NULL,
    currency CHAR(3) CHARACTER SET ascii NULL,
    created_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_order_compensations_refund (refund_id),
    CONSTRAINT fk_order_compensations_order FOREIGN KEY (order_id) REFERENCES orders (id),
    CONSTRAINT fk_order_compensations_refund FOREIGN KEY (refund_id) REFERENCES refunds (id),
    CONSTRAINT chk_order_compensations_outcome CHECK (outcome IN ('requested', 'nothing_left', 'needs_staff')),
    CONSTRAINT chk_order_compensations_code CHECK (code IS NULL OR code REGEXP '^[a-z][a-z_]{0,31}$'),
    CONSTRAINT chk_order_compensations_refund CHECK ((outcome = 'requested') = (refund_id IS NOT NULL)
        AND (outcome = 'requested') = (amount_minor IS NOT NULL AND amount_minor > 0 AND currency IN ('NGN', 'USD'))),
    CONSTRAINT chk_order_compensations_needs_code CHECK (outcome <> 'needs_staff' OR code IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
