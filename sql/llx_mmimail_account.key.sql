ALTER TABLE llx_mmimail_account ADD UNIQUE INDEX uk_mmimail_account_label (entity, label);
ALTER TABLE llx_mmimail_account ADD INDEX idx_mmimail_account_state (sync_state);
