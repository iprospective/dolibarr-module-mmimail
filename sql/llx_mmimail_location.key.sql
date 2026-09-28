ALTER TABLE llx_mmimail_location ADD UNIQUE INDEX uk_mmimail_location (fk_account, folder, uidvalidity, uid);
ALTER TABLE llx_mmimail_location ADD INDEX idx_mmimail_location_message (fk_message);
ALTER TABLE llx_mmimail_location ADD INDEX idx_mmimail_location_list (fk_account, folder, state);
