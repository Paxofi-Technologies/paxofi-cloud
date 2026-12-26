-- Shared hosting, part 7a (THREAT-MODEL-HOSTING.md HO-44 to HO-49, HO-57):
-- renewal invoices and their reminders. Every CHECK guards NULLs, because a
-- CHECK that evaluates to NULL passes.
ALTER TABLE order_lines DROP CHECK chk_order_lines_kind;
ALTER TABLE order_lines DROP CHECK chk_order_lines_years;
ALTER TABLE order_lines DROP CHECK chk_order_lines_source;
ALTER TABLE order_lines DROP CHECK chk_order_lines_renew_privacy;
ALTER TABLE order_lines
    ADD CONSTRAINT chk_order_lines_kind CHECK (kind IN ('domain_register', 'domain_renew', 'domain_transfer_in', 'hosting_create', 'hosting_change', 'hosting_renew')),
    ADD CONSTRAINT chk_order_lines_years CHECK ((kind IN ('hosting_create', 'hosting_change', 'hosting_renew') AND years = 0) OR (kind NOT IN ('hosting_create', 'hosting_change', 'hosting_renew') AND years BETWEEN 1 AND 10)),
    ADD CONSTRAINT chk_order_lines_source CHECK ((kind IN ('hosting_create', 'hosting_change', 'hosting_renew')) = (registrar IS NULL) AND (kind IN ('hosting_create', 'hosting_change', 'hosting_renew')) = (fx_set_id IS NULL)),
    ADD CONSTRAINT chk_order_lines_renew_privacy CHECK (kind NOT IN ('domain_renew', 'hosting_create', 'hosting_change', 'hosting_renew') OR whois_privacy IS NULL);

ALTER TABLE provisioning_jobs DROP CHECK chk_provisioning_jobs_kind;
ALTER TABLE provisioning_jobs ADD CONSTRAINT chk_provisioning_jobs_kind CHECK (kind IN ('domain_register', 'domain_renew', 'domain_transfer_in', 'hosting_create', 'hosting_change', 'hosting_renew'));

ALTER TABLE hosting_services ADD KEY idx_hosting_services_paid_until (paid_until);

CREATE TABLE hosting_renewals (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    -- The end of the paid period it follows, which is where the next one starts.
    term_start DATETIME(6) NOT NULL,
    -- making: the order is being placed. invoiced: see the invoice. paid: the service has the term. taken_back: refunded before it started.
    state VARCHAR(10) CHARACTER SET ascii NOT NULL,
    created_at DATETIME(6) NOT NULL,
    order_id CHAR(32) CHARACTER SET ascii NULL,
    line_no SMALLINT UNSIGNED NULL,
    price_minor BIGINT NULL,
    booked_at DATETIME(6) NULL,
    term_end DATETIME(6) NULL,
    -- HO-57: what the service goes back to when the term is taken back.
    prior_started_at DATETIME(6) NULL,
    prior_price_minor BIGINT NULL,
    -- HO-44: one per service and term. NULLs are not compared, so a cancelled one makes room.
    live_service CHAR(32) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN state <> 'cancelled' THEN service_id ELSE NULL END) STORED,
    UNIQUE KEY uq_hosting_renewals_term (live_service, term_start),
    UNIQUE KEY uq_hosting_renewals_line (order_id, line_no),
    KEY idx_hosting_renewals_service (service_id, term_start),
    KEY idx_hosting_renewals_state (state, term_start),
    CONSTRAINT fk_hosting_renewals_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT fk_hosting_renewals_line FOREIGN KEY (order_id, line_no) REFERENCES order_line_hosting (order_id, line_no),
    CONSTRAINT chk_hosting_renewals_state CHECK (state IN ('making', 'invoiced', 'paid', 'taken_back', 'cancelled')),
    CONSTRAINT chk_hosting_renewals_order CHECK (
        (order_id IS NULL AND line_no IS NULL AND price_minor IS NULL AND state IN ('making', 'cancelled'))
        OR (order_id IS NOT NULL AND line_no IS NOT NULL AND price_minor IS NOT NULL AND price_minor > 0 AND state <> 'making')
    ),
    CONSTRAINT chk_hosting_renewals_booked CHECK (
        (state NOT IN ('paid', 'taken_back') AND booked_at IS NULL AND term_end IS NULL AND prior_started_at IS NULL AND prior_price_minor IS NULL)
        OR (state IN ('paid', 'taken_back') AND booked_at IS NOT NULL AND term_end IS NOT NULL AND term_end > term_start AND prior_started_at IS NOT NULL AND prior_price_minor IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-49: written with the email in one transaction, so each goes out once.
CREATE TABLE hosting_renewal_reminders (
    renewal_id CHAR(32) CHARACTER SET ascii NOT NULL,
    stage VARCHAR(8) CHARACTER SET ascii NOT NULL,
    -- 0 when the account had no owner to write to.
    emailed TINYINT(1) NOT NULL,
    sent_at DATETIME(6) NOT NULL,
    PRIMARY KEY (renewal_id, stage),
    CONSTRAINT fk_hosting_renewal_reminders_renewal FOREIGN KEY (renewal_id) REFERENCES hosting_renewals (id),
    CONSTRAINT chk_hosting_renewal_reminders_stage CHECK (stage IN ('invoice', 'd7', 'd1', 'due', 'late', 'last'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
