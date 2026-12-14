-- Customer choice of WHOIS privacy (THREAT-MODEL-PROVISIONING.md §4.14,
-- PV-102 to PV-111). New nullable columns only: no existing row changes, and a
-- line with no choice is registered as private (PV-102).
--
-- order_lines stays insert-only for the runtime user, so the staff switch to
-- private (PV-108) is its own insert-only table; registration reads it first.
ALTER TABLE order_lines
    ADD COLUMN whois_privacy VARCHAR(8) CHARACTER SET ascii NULL,
    ADD COLUMN whois_public_consent_at DATETIME(6) NULL,
    ADD CONSTRAINT chk_order_lines_whois_privacy CHECK (whois_privacy IS NULL OR whois_privacy IN ('private', 'public')),
    -- PV-103: a public line always carries the time the customer consented.
    ADD CONSTRAINT chk_order_lines_whois_consent CHECK ((whois_privacy = 'public') = (whois_public_consent_at IS NOT NULL));

-- PV-108 (1): staff can switch privacy off for an extension; it is offered by default.
ALTER TABLE domain_extension_settings
    ADD COLUMN privacy_offered TINYINT(1) NOT NULL DEFAULT 1,
    ADD CONSTRAINT chk_domain_extension_settings_privacy CHECK (privacy_offered IN (0, 1));

-- PV-108 (2): staff switched a line to private before registration. One row per
-- line; there is no switch to public.
CREATE TABLE order_line_privacy_changes (
    order_id CHAR(32) CHARACTER SET ascii NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    staff_id CHAR(32) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(500) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (order_id, line_no),
    CONSTRAINT fk_order_line_privacy_changes_line FOREIGN KEY (order_id, line_no) REFERENCES order_lines (order_id, line_no),
    CONSTRAINT fk_order_line_privacy_changes_staff FOREIGN KEY (staff_id) REFERENCES staff_members (id),
    CONSTRAINT chk_order_line_privacy_changes_reason CHECK (CHAR_LENGTH(reason) BETWEEN 1 AND 500)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
