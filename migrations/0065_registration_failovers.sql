-- Registrar failover for new registrations (THREAT-MODEL-PROVISIONING.md
-- section 4.37, PV-312 to PV-321). order_lines is written once and never
-- edited, so a move to another registrar is recorded here instead: one row
-- per move, written before the new registrar is called (PV-318). The line's
-- registrar is the newest row's to_registrar, or the order line's own when
-- there is none. The unique keys stop a job moving back to a registrar it
-- has left. Append-only: the runtime user may only select and insert.
CREATE TABLE registration_failovers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id CHAR(32) CHARACTER SET ascii NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    from_registrar VARCHAR(32) CHARACTER SET ascii NOT NULL,
    to_registrar VARCHAR(32) CHARACTER SET ascii NOT NULL,
    cost_minor BIGINT NOT NULL,
    moved_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_registration_failovers_from (order_id, line_no, from_registrar),
    UNIQUE KEY uq_registration_failovers_to (order_id, line_no, to_registrar),
    CONSTRAINT fk_registration_failovers_line FOREIGN KEY (order_id, line_no) REFERENCES order_lines (order_id, line_no),
    CONSTRAINT chk_registration_failovers_move CHECK (from_registrar <> to_registrar AND cost_minor > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
