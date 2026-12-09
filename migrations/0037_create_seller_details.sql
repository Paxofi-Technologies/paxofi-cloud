-- Seller details printed on invoices and credit notes (THREAT-MODEL-PAYMENTS.md
-- PD-4, PD-10, PT-68, PT-69). One row (id = 1), edited on the staff console's
-- Seller details page with a fresh authenticator code; every change is
-- audited. No row means not set yet: PDF downloads stay off. The values are
-- validated in code on save and again on every read.
CREATE TABLE seller_details (
    id TINYINT UNSIGNED NOT NULL,
    legal_name VARCHAR(120) NOT NULL,
    address VARCHAR(400) NOT NULL,
    rc_number VARCHAR(32) NULL,
    tin VARCHAR(32) NOT NULL,
    vat_number VARCHAR(32) NULL,
    email VARCHAR(254) NULL,
    updated_by CHAR(32) CHARACTER SET ascii NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT chk_seller_details_single_row CHECK (id = 1),
    CONSTRAINT chk_seller_details_required CHECK (legal_name <> '' AND address <> '' AND tin <> ''),
    CONSTRAINT fk_seller_details_staff FOREIGN KEY (updated_by) REFERENCES staff_members (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
