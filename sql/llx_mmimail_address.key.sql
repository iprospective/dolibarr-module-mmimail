ALTER TABLE llx_mmimail_address ADD UNIQUE INDEX uk_mmimail_address_email (email);
ALTER TABLE llx_mmimail_address ADD INDEX idx_mmimail_address_domain (domain);
