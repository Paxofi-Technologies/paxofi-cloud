-- Registrant contacts are stored encrypted (THREAT-MODEL-PROVISIONING.md
-- section 4.47, PV-390 to PV-392). `sealed` replaces the ten contact columns:
-- the contact under the key ring CONTACT_DATA_KEYS, bound to its change id.
--
-- SQL cannot encrypt the rows from before. Contact changes were never switched
-- on in production, so only simulated domains can have one: those rows go, and
-- a simulated change still waiting is closed. A real domain with a row stops
-- this migration at the ALTER, before any column is removed: its empty `sealed`
-- breaks the check.
UPDATE domain_contact_changes c JOIN domains d ON d.id = c.domain_id
SET c.state = 'failed', c.last_code = 'contact_removed', c.next_attempt_at = NULL,
    c.lease_token = NULL, c.lease_expires_at = NULL, c.state_changed_at = UTC_TIMESTAMP(6)
WHERE d.simulated = 1 AND c.state IN ('queued', 'running', 'retry_wait');

DELETE rc FROM domain_registrant_contacts rc JOIN domains d ON d.id = rc.domain_id WHERE d.simulated = 1;

ALTER TABLE domain_registrant_contacts
    DROP CHECK chk_domain_registrant_contacts_text,
    DROP CHECK chk_domain_registrant_contacts_email,
    DROP CHECK chk_domain_registrant_contacts_phone,
    DROP CHECK chk_domain_registrant_contacts_postcode,
    DROP CHECK chk_domain_registrant_contacts_country,
    ADD COLUMN sealed TEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL AFTER account_id,
    ADD CONSTRAINT chk_domain_registrant_contacts_sealed CHECK (
        REGEXP_LIKE(LEFT(sealed, 40), '^v1[.][a-z0-9][a-z0-9-]{0,31}[.]', 'c') AND CHAR_LENGTH(sealed) BETWEEN 100 AND 20000),
    DROP COLUMN full_name,
    DROP COLUMN company,
    DROP COLUMN email,
    DROP COLUMN phone,
    DROP COLUMN address_line1,
    DROP COLUMN address_line2,
    DROP COLUMN city,
    DROP COLUMN region,
    DROP COLUMN postcode,
    DROP COLUMN country;
