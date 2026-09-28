-- Rattachement calculé d'un message aux fiches et objets Dolibarr.
-- Table matérialisée : la jointure directe est impraticable à 1 M de messages.
-- matched_by : sender | recipient | domain | actioncomm | ref | manuel (RM3328, RM3329).
CREATE TABLE llx_mmimail_message_link(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_message integer NOT NULL,
	element_type varchar(32) NOT NULL,
	fk_element integer NOT NULL,
	matched_by varchar(16) NOT NULL,
	date_creation datetime NOT NULL
) ENGINE=innodb;
