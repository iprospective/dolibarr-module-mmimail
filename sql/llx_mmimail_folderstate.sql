-- Suivi de la synchronisation incrémentale, par compte et par dossier — RM3326.
CREATE TABLE llx_mmimail_folderstate(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_account integer NOT NULL,
	folder varchar(255) NOT NULL,
	uidvalidity bigint,
	last_uid bigint DEFAULT 0 NOT NULL,
	highestmodseq bigint,
	nb_messages integer DEFAULT 0 NOT NULL,
	date_last_sync datetime,
	last_error text
) ENGINE=innodb;
