-- Cles etrangeres des tables mmimail (RM4276)
-- Joue en dernier par Dolibarr (fichier update_) : purge d'abord les orphelins, sans quoi une contrainte
-- echouerait (errno 1452) et ferait echouer l'activation. Rejouable : une contrainte deja posee est ignoree.
-- Modele repris par mmiexchanges (RM4275).

DELETE FROM llx_mmimail_location WHERE fk_message IS NOT NULL AND fk_message NOT IN (SELECT rowid FROM llx_mmimail_message);
DELETE FROM llx_mmimail_location WHERE fk_account IS NOT NULL AND fk_account NOT IN (SELECT rowid FROM llx_mmimail_account);
DELETE FROM llx_mmimail_body WHERE fk_message IS NOT NULL AND fk_message NOT IN (SELECT rowid FROM llx_mmimail_message);
DELETE FROM llx_mmimail_recipient WHERE fk_message IS NOT NULL AND fk_message NOT IN (SELECT rowid FROM llx_mmimail_message);
DELETE FROM llx_mmimail_recipient WHERE fk_address NOT IN (SELECT rowid FROM llx_mmimail_address);
DELETE FROM llx_mmimail_attachment WHERE fk_message IS NOT NULL AND fk_message NOT IN (SELECT rowid FROM llx_mmimail_message);
DELETE FROM llx_mmimail_message_link WHERE fk_message IS NOT NULL AND fk_message NOT IN (SELECT rowid FROM llx_mmimail_message);
UPDATE llx_mmimail_message SET fk_sender_address = NULL WHERE fk_sender_address IS NOT NULL AND fk_sender_address NOT IN (SELECT rowid FROM llx_mmimail_address);
UPDATE llx_mmimail_message SET fk_actioncomm = NULL WHERE fk_actioncomm IS NOT NULL AND fk_actioncomm NOT IN (SELECT id FROM llx_actioncomm);
DELETE FROM llx_mmimail_address_link WHERE fk_address IS NOT NULL AND fk_address NOT IN (SELECT rowid FROM llx_mmimail_address);
DELETE FROM llx_mmimail_acl WHERE fk_account IS NOT NULL AND fk_account NOT IN (SELECT rowid FROM llx_mmimail_account);
DELETE FROM llx_mmimail_folderstate WHERE fk_account IS NOT NULL AND fk_account NOT IN (SELECT rowid FROM llx_mmimail_account);
DELETE FROM llx_mmimail_domain WHERE fk_soc IS NOT NULL AND fk_soc NOT IN (SELECT rowid FROM llx_societe);
DELETE FROM llx_mmimail_rule WHERE fk_account IS NOT NULL AND fk_account NOT IN (SELECT rowid FROM llx_mmimail_account);
DELETE FROM llx_mmimail_rule_log WHERE fk_rule IS NOT NULL AND fk_rule NOT IN (SELECT rowid FROM llx_mmimail_rule);
UPDATE llx_mmimail_rule_log SET fk_message = NULL WHERE fk_message IS NOT NULL AND fk_message NOT IN (SELECT rowid FROM llx_mmimail_message);
UPDATE llx_mmimail_rule_log SET fk_account = NULL WHERE fk_account IS NOT NULL AND fk_account NOT IN (SELECT rowid FROM llx_mmimail_account);
DELETE FROM llx_mmimail_signature WHERE fk_account IS NOT NULL AND fk_account NOT IN (SELECT rowid FROM llx_mmimail_account);

ALTER TABLE llx_mmimail_location ADD CONSTRAINT fk_mmimail_location_message FOREIGN KEY (fk_message) REFERENCES llx_mmimail_message (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_location ADD CONSTRAINT fk_mmimail_location_account FOREIGN KEY (fk_account) REFERENCES llx_mmimail_account (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_body ADD CONSTRAINT fk_mmimail_body_message FOREIGN KEY (fk_message) REFERENCES llx_mmimail_message (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_recipient ADD CONSTRAINT fk_mmimail_recipient_message FOREIGN KEY (fk_message) REFERENCES llx_mmimail_message (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_recipient ADD CONSTRAINT fk_mmimail_recipient_address FOREIGN KEY (fk_address) REFERENCES llx_mmimail_address (rowid);
ALTER TABLE llx_mmimail_attachment ADD CONSTRAINT fk_mmimail_attachment_message FOREIGN KEY (fk_message) REFERENCES llx_mmimail_message (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_message_link ADD CONSTRAINT fk_mmimail_message_link_message FOREIGN KEY (fk_message) REFERENCES llx_mmimail_message (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_message ADD CONSTRAINT fk_mmimail_message_sender_address FOREIGN KEY (fk_sender_address) REFERENCES llx_mmimail_address (rowid) ON DELETE SET NULL;
ALTER TABLE llx_mmimail_message ADD CONSTRAINT fk_mmimail_message_actioncomm FOREIGN KEY (fk_actioncomm) REFERENCES llx_actioncomm (id) ON DELETE SET NULL;
ALTER TABLE llx_mmimail_address_link ADD CONSTRAINT fk_mmimail_address_link_address FOREIGN KEY (fk_address) REFERENCES llx_mmimail_address (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_acl ADD CONSTRAINT fk_mmimail_acl_account FOREIGN KEY (fk_account) REFERENCES llx_mmimail_account (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_folderstate ADD CONSTRAINT fk_mmimail_folderstate_account FOREIGN KEY (fk_account) REFERENCES llx_mmimail_account (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_domain ADD CONSTRAINT fk_mmimail_domain_soc FOREIGN KEY (fk_soc) REFERENCES llx_societe (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_rule ADD CONSTRAINT fk_mmimail_rule_account FOREIGN KEY (fk_account) REFERENCES llx_mmimail_account (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_rule_log ADD CONSTRAINT fk_mmimail_rule_log_rule FOREIGN KEY (fk_rule) REFERENCES llx_mmimail_rule (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmimail_rule_log ADD CONSTRAINT fk_mmimail_rule_log_message FOREIGN KEY (fk_message) REFERENCES llx_mmimail_message (rowid) ON DELETE SET NULL;
ALTER TABLE llx_mmimail_rule_log ADD CONSTRAINT fk_mmimail_rule_log_account FOREIGN KEY (fk_account) REFERENCES llx_mmimail_account (rowid) ON DELETE SET NULL;
ALTER TABLE llx_mmimail_signature ADD CONSTRAINT fk_mmimail_signature_account FOREIGN KEY (fk_account) REFERENCES llx_mmimail_account (rowid) ON DELETE CASCADE;
