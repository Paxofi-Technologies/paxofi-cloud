-- Refunds the gateway gives no final answer about (payments threat model §19.3, PS-2).
-- The refund stays `submitted`, so its amount stays held back, through daily
-- checks to day 30. Then two members of staff say whether it was paid.
ALTER TABLE refunds
    DROP CHECK chk_refunds_checks,
    DROP CHECK chk_refunds_submitted,
    ADD COLUMN checks_ended_at DATETIME(6) NULL AFTER next_check_at,
    ADD COLUMN settle_answer VARCHAR(8) CHARACTER SET ascii NULL AFTER checks_ended_at,
    ADD COLUMN settle_by CHAR(32) CHARACTER SET ascii NULL AFTER settle_answer,
    ADD COLUMN settle_at DATETIME(6) NULL AFTER settle_by,
    ADD COLUMN settled_by CHAR(32) CHARACTER SET ascii NULL AFTER settle_at,
    ADD CONSTRAINT fk_refunds_settle_by FOREIGN KEY (settle_by) REFERENCES staff_members (id),
    ADD CONSTRAINT fk_refunds_settled_by FOREIGN KEY (settled_by) REFERENCES staff_members (id),
    ADD CONSTRAINT chk_refunds_checks CHECK (checks <= 30),
    ADD CONSTRAINT chk_refunds_submitted CHECK (state <> 'submitted' OR (destination = 'gateway' AND submitted_at IS NOT NULL
        AND (next_check_at IS NOT NULL OR checks_ended_at IS NOT NULL))),
    ADD CONSTRAINT chk_refunds_settle CHECK ((settle_answer IS NULL) = (settle_by IS NULL) AND (settle_answer IS NULL) = (settle_at IS NULL)
        AND (settle_answer IS NULL OR (settle_answer IN ('paid', 'not_paid') AND checks_ended_at IS NOT NULL))),
    -- Never one person alone.
    ADD CONSTRAINT chk_refunds_settle_two_people CHECK (settled_by IS NULL OR (settle_by IS NOT NULL AND settled_by <> settle_by));
