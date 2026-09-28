-- Adresses email normalisées (minuscules) — RM3328.
CREATE TABLE llx_mmimail_address(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	email varchar(255) NOT NULL,
	domain varchar(191) NOT NULL,
	display_name_last varchar(191),
	is_generic smallint DEFAULT 0 NOT NULL,
	nb_messages integer DEFAULT 0 NOT NULL,
	date_creation datetime NOT NULL
) ENGINE=innodb;
