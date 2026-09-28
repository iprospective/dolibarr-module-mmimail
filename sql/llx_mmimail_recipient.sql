-- Destinataires d'un message (les receiver_email_ids) — RM3328.
CREATE TABLE llx_mmimail_recipient(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_message integer NOT NULL,
	fk_address integer NOT NULL,
	kind varchar(4) DEFAULT 'to' NOT NULL
) ENGINE=innodb;
