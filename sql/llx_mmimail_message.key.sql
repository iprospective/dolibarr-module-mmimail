ALTER TABLE llx_mmimail_message ADD UNIQUE INDEX uk_mmimail_message_msgid (message_id);
ALTER TABLE llx_mmimail_message ADD INDEX idx_mmimail_message_date (date_msg);
ALTER TABLE llx_mmimail_message ADD INDEX idx_mmimail_message_thread (thread_key);
ALTER TABLE llx_mmimail_message ADD INDEX idx_mmimail_message_sender (fk_sender_address);
ALTER TABLE llx_mmimail_message ADD INDEX idx_mmimail_message_actioncomm (fk_actioncomm);
-- Plein texte du sujet (RM4273), avec celui des corps.
ALTER TABLE llx_mmimail_message ADD FULLTEXT INDEX ft_mmimail_message_subject (subject);
