ALTER TABLE llx_mmimail_address_link ADD UNIQUE INDEX uk_mmimail_address_link (fk_address, element_type, fk_element);
ALTER TABLE llx_mmimail_address_link ADD INDEX idx_mmimail_address_link_elem (element_type, fk_element);
