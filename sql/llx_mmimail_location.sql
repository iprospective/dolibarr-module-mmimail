-- Où se trouve un message : un message peut être présent dans plusieurs boîtes.
-- state : present | moved | deleted | unknown (RM3330). Les drapeaux appartiennent
-- à l'EMPLACEMENT, pas au message (lu chez l'un ne vaut pas lu chez l'autre).
CREATE TABLE llx_mmimail_location(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_message integer NOT NULL,
	fk_account integer NOT NULL,
	folder varchar(255) NOT NULL,
	uidvalidity bigint NOT NULL,
	uid bigint NOT NULL,
	state varchar(8) DEFAULT 'present' NOT NULL,
	flag_seen smallint DEFAULT 0 NOT NULL,
	flag_flagged smallint DEFAULT 0 NOT NULL,
	flag_answered smallint DEFAULT 0 NOT NULL,
	flag_draft smallint DEFAULT 0 NOT NULL,
	modseq bigint,
	date_checked datetime,
	date_creation datetime NOT NULL
) ENGINE=innodb;
