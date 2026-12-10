-- Recording an outside refund in the books (THREAT-MODEL-PAYMENTS.md §13.4,
-- ER-10 to ER-13, PT-77, PT-78).

-- ER-12: an outside refund is booked once, as exactly one of our refunds.
-- refund_id is set when a member asks to record it (the refund then waits for
-- a second approver); recorded_at when that approval books it.
ALTER TABLE external_refunds
    ADD COLUMN refund_id CHAR(32) CHARACTER SET ascii NULL,
    ADD COLUMN recorded_at DATETIME(6) NULL,
    ADD UNIQUE KEY uq_external_refunds_refund (refund_id),
    ADD CONSTRAINT fk_external_refunds_refund FOREIGN KEY (refund_id) REFERENCES refunds (id),
    ADD CONSTRAINT chk_external_refunds_recorded CHECK ((recorded_at IS NULL OR refund_id IS NOT NULL) AND (refund_id IS NULL OR status = 'completed'));
