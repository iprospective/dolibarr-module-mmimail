-- Dictionnaire des messageries grand public (RM4272)
-- Un domaine de ces fournisseurs n'appartient a aucun tiers ni a l'entreprise
CREATE TABLE llx_c_mmimail_public_domain(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	code varchar(128) NOT NULL,
	label varchar(255),
	active tinyint DEFAULT 1 NOT NULL
) ENGINE=innodb;
