-- Métadonnées des pièces jointes. Le CONTENU n'est jamais stocké — RM3327.
CREATE TABLE llx_mmimail_attachment(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_message integer NOT NULL,
	filename varchar(255) NOT NULL,
	mimetype varchar(128),
	filesize integer,
	part_id varchar(32)
) ENGINE=innodb;
