-- NS-5: every zone the primary serves may be copied only with our transfer
-- key, from the moment it exists. PowerDNS has no setting for this, and a
-- zone without the key could not be copied at all.
CREATE TRIGGER sign_zone_transfers AFTER INSERT ON domains FOR EACH ROW
  INSERT INTO domainmetadata (domain_id, kind, content)
  SELECT NEW.id, 'TSIG-ALLOW-AXFR', 'transfer' FROM DUAL
  WHERE NEW.type IN ('MASTER', 'PRODUCER');
