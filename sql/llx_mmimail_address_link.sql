-- Lien adresse <-> fiche Dolibarr (tiers, contact, utilisateur). Multiplicité
-- assumée des deux côtés : une adresse peut désigner plusieurs fiches, une fiche
-- peut porter plusieurs adresses — RM3328.
CREATE TABLE llx_mmimail_address_link(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_address integer NOT NULL,
	element_type varchar(32) NOT NULL,
	fk_element integer NOT NULL,
	source varchar(16) DEFAULT 'fiche' NOT NULL,
	date_creation datetime NOT NULL
) ENGINE=innodb;
