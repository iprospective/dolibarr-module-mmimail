-- Un message, indépendamment de ses emplacements IMAP — RM3326.
CREATE TABLE llx_mmimail_message(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	message_id varchar(255) NOT NULL,
	date_msg datetime NOT NULL,
	direction varchar(8) DEFAULT 'in' NOT NULL,
	subject varchar(512),
	fk_sender_address integer,
	in_reply_to varchar(255),
	thread_key varchar(255),
	has_attachments smallint DEFAULT 0 NOT NULL,
	size_bytes integer,
	fk_actioncomm integer,
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
