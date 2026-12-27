-- The staff console's notification bell (THREAT-MODEL-NOTIFICATIONS.md NB-9).
-- One row per alert email to a staff member. `kind` is the email's template;
-- the permissions a kind needs are in StaffNotices and checked on every read.
CREATE TABLE staff_notices (
    id CHAR(32) CHARACTER SET ascii NOT NULL,
    staff_id CHAR(32) CHARACTER SET ascii NOT NULL,
    kind VARCHAR(64) CHARACTER SET ascii NOT NULL,
    title VARCHAR(255) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    read_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    KEY idx_staff_notices_staff (staff_id, created_at),
    KEY idx_staff_notices_created (created_at),
    CONSTRAINT fk_staff_notices_staff FOREIGN KEY (staff_id) REFERENCES staff_members (id),
    CONSTRAINT chk_staff_notices_title CHECK (title <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
