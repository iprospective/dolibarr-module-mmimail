ALTER TABLE llx_mmimail_rule ADD INDEX idx_mmimail_rule_order (entity, active, position);
ALTER TABLE llx_mmimail_rule ADD INDEX idx_mmimail_rule_account (fk_account);
