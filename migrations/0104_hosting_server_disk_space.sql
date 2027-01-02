-- Disk space for accounts on each hosting server (THREAT-MODEL-HOSTING.md HO-3, changed 2 Jan 2027).
-- WHM answers getdiskusage for root only and our token is a reseller's (HO-5), so the reading
-- adds up the accounts' own disk use and compares it with this figure, in GB, set by staff.
-- NULL until staff set it; a server without it cannot be read, so it cannot be opened.
-- rollback: yes, older code never reads this column, and its rule accepts the NULL that older code writes
ALTER TABLE hosting_servers
    ADD COLUMN disk_gb SMALLINT UNSIGNED NULL AFTER max_disk_percent,
    ADD CONSTRAINT chk_hosting_servers_disk_gb CHECK (disk_gb IS NULL OR disk_gb BETWEEN 10 AND 60000);
