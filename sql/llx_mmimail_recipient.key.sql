ALTER TABLE llx_mmimail_recipient ADD UNIQUE INDEX uk_mmimail_recipient (fk_message, fk_address, kind);
ALTER TABLE llx_mmimail_recipient ADD INDEX idx_mmimail_recipient_address (fk_address);
