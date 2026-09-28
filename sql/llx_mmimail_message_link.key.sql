ALTER TABLE llx_mmimail_message_link ADD UNIQUE INDEX uk_mmimail_message_link (fk_message, element_type, fk_element, matched_by);
ALTER TABLE llx_mmimail_message_link ADD INDEX idx_mmimail_message_link_elem (element_type, fk_element);
