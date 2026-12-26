-- Shared hosting, part 6 (THREAT-MODEL-HOSTING.md HO-22, HO-40 to HO-43):
-- changing the plan of a hosting service. Every CHECK guards NULLs, because a
-- CHECK that evaluates to NULL passes.
ALTER TABLE order_lines DROP CHECK chk_order_lines_kind;
ALTER TABLE order_lines DROP CHECK chk_order_lines_years;
ALTER TABLE order_lines DROP CHECK chk_order_lines_source;
ALTER TABLE order_lines DROP CHECK chk_order_lines_renew_privacy;
ALTER TABLE order_lines
    ADD CONSTRAINT chk_order_lines_kind CHECK (kind IN ('domain_register', 'domain_renew', 'domain_transfer_in', 'hosting_create', 'hosting_change')),
    ADD CONSTRAINT chk_order_lines_years CHECK ((kind IN ('hosting_create', 'hosting_change') AND years = 0) OR (kind NOT IN ('hosting_create', 'hosting_change') AND years BETWEEN 1 AND 10)),
    ADD CONSTRAINT chk_order_lines_source CHECK ((kind IN ('hosting_create', 'hosting_change')) = (registrar IS NULL) AND (kind IN ('hosting_create', 'hosting_change')) = (fx_set_id IS NULL)),
    ADD CONSTRAINT chk_order_lines_renew_privacy CHECK (kind NOT IN ('domain_renew', 'hosting_create', 'hosting_change') OR whois_privacy IS NULL);

ALTER TABLE provisioning_jobs DROP CHECK chk_provisioning_jobs_kind;
ALTER TABLE provisioning_jobs ADD CONSTRAINT chk_provisioning_jobs_kind CHECK (kind IN ('domain_register', 'domain_renew', 'domain_transfer_in', 'hosting_create', 'hosting_change'));

-- HO-40: what the current term was sold for, so a change is worked out from it. Set when the account is made.
ALTER TABLE hosting_services
    ADD COLUMN plan_name VARCHAR(120) NULL,
    ADD COLUMN term_started_at DATETIME(6) NULL,
    ADD COLUMN term_price_minor BIGINT NULL,
    ADD COLUMN currency CHAR(3) CHARACTER SET ascii NULL;

UPDATE hosting_services s
    JOIN order_lines l ON l.order_id = s.order_id AND l.line_no = s.line_no
    JOIN order_line_hosting h ON h.order_id = s.order_id AND h.line_no = s.line_no
    JOIN orders o ON o.id = s.order_id
    SET s.plan_name = h.plan_name, s.term_started_at = s.activated_at, s.term_price_minor = l.price_minor, s.currency = o.currency
    WHERE s.activated_at IS NOT NULL;

ALTER TABLE hosting_services
    ADD CONSTRAINT chk_hosting_services_term CHECK (
        (activated_at IS NULL AND plan_name IS NULL AND term_started_at IS NULL AND term_price_minor IS NULL AND currency IS NULL)
        OR (activated_at IS NOT NULL AND plan_name IS NOT NULL AND term_started_at IS NOT NULL AND term_price_minor IS NOT NULL AND term_price_minor > 0 AND currency IS NOT NULL)
    );

CREATE TABLE hosting_plan_changes (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    identity_id CHAR(32) CHARACTER SET ascii NOT NULL,
    from_package VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    plan_id CHAR(32) CHARACTER SET ascii NOT NULL,
    plan_name VARCHAR(120) NOT NULL,
    package VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    -- checking: the worker compares usage with the plan. ordered: more to pay. applying, crediting: nothing to pay.
    state VARCHAR(10) CHARACTER SET ascii NOT NULL,
    code VARCHAR(32) CHARACTER SET ascii NULL,
    requested_at DATETIME(6) NOT NULL,
    order_id CHAR(32) CHARACTER SET ascii NULL,
    line_no SMALLINT UNSIGNED NULL,
    term_price_minor BIGINT NULL,
    next_at DATETIME(6) NULL,
    tries SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    finished_at DATETIME(6) NULL,
    -- HO-41: one change at a time per service. NULLs are not compared.
    live_service CHAR(32) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN state IN ('checking', 'fits', 'ordered', 'applying', 'crediting') THEN service_id ELSE NULL END) STORED,
    UNIQUE KEY uq_hosting_plan_changes_live (live_service),
    UNIQUE KEY uq_hosting_plan_changes_line (order_id, line_no),
    KEY idx_hosting_plan_changes_service (service_id, requested_at),
    KEY idx_hosting_plan_changes_due (state, next_at),
    CONSTRAINT fk_hosting_plan_changes_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT fk_hosting_plan_changes_plan FOREIGN KEY (plan_id) REFERENCES catalogue_plans (id),
    CONSTRAINT fk_hosting_plan_changes_line FOREIGN KEY (order_id, line_no) REFERENCES order_line_hosting (order_id, line_no),
    CONSTRAINT chk_hosting_plan_changes_state CHECK (state IN ('checking', 'fits', 'refused', 'ordered', 'applying', 'crediting', 'done', 'failed', 'cancelled')),
    CONSTRAINT chk_hosting_plan_changes_line CHECK ((order_id IS NULL) = (line_no IS NULL)),
    CONSTRAINT chk_hosting_plan_changes_ordered CHECK (state <> 'ordered' OR order_id IS NOT NULL),
    CONSTRAINT chk_hosting_plan_changes_price CHECK (state IN ('checking', 'fits', 'refused', 'cancelled') OR (term_price_minor IS NOT NULL AND term_price_minor > 0)),
    CONSTRAINT chk_hosting_plan_changes_finished CHECK ((state IN ('refused', 'done', 'failed', 'cancelled')) = (finished_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-42: what a smaller plan gives back, fixed when the customer confirms, one row per invoice it comes from.
CREATE TABLE hosting_plan_change_credits (
    change_id CHAR(32) CHARACTER SET ascii NOT NULL,
    invoice_id CHAR(32) CHARACTER SET ascii NOT NULL,
    amount_minor BIGINT NOT NULL,
    -- booked: a refund to credit exists; its state says whether staff still have to approve it. needs_staff: it could not be made.
    result VARCHAR(12) CHARACTER SET ascii NULL,
    refund_id CHAR(32) CHARACTER SET ascii NULL,
    PRIMARY KEY (change_id, invoice_id),
    KEY idx_hosting_plan_change_credits_invoice (invoice_id),
    CONSTRAINT fk_hosting_plan_change_credits_change FOREIGN KEY (change_id) REFERENCES hosting_plan_changes (id),
    CONSTRAINT fk_hosting_plan_change_credits_invoice FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT fk_hosting_plan_change_credits_refund FOREIGN KEY (refund_id) REFERENCES refunds (id),
    CONSTRAINT chk_hosting_plan_change_credits_amount CHECK (amount_minor > 0),
    CONSTRAINT chk_hosting_plan_change_credits_result CHECK (result IS NULL OR result IN ('booked', 'needs_staff')),
    CONSTRAINT chk_hosting_plan_change_credits_refund CHECK ((result <=> 'booked') = (refund_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Payments RC-6: a plan change gives account credit with a credit note, never money back.
ALTER TABLE refunds DROP CHECK chk_refunds_reason;
ALTER TABLE refunds DROP CHECK chk_refunds_requested_via;
ALTER TABLE refunds DROP CHECK chk_refunds_credit_return;
ALTER TABLE refunds
    ADD CONSTRAINT chk_refunds_reason CHECK (reason IN ('customer_request', 'duplicate_payment', 'not_delivered', 'provisioning_failed', 'goodwill', 'suspected_fraud', 'plan_change', 'other')),
    ADD CONSTRAINT chk_refunds_requested_via CHECK (requested_via IN ('staff', 'compensation', 'plan_change')),
    ADD CONSTRAINT chk_refunds_plan_change CHECK ((requested_via = 'plan_change') = (reason = 'plan_change') AND (requested_via <> 'plan_change' OR destination = 'credit')),
    ADD CONSTRAINT chk_refunds_credit_return CHECK (
        attempt_id IS NOT NULL OR (destination = 'credit' AND ((requested_via = 'compensation' AND reason = 'provisioning_failed') OR requested_via = 'plan_change'))
    );
