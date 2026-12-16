ALTER TABLE llx_mmimail_rule_log ADD INDEX idx_mmimail_rule_log_rule (fk_rule, date_creation);
ALTER TABLE llx_mmimail_rule_log ADD INDEX idx_mmimail_rule_log_message (fk_message);
