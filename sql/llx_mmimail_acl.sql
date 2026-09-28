-- Droits de lecture d'un compte : utilisateurs ET groupes (RM3331).
CREATE TABLE llx_mmimail_acl(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_account integer NOT NULL,
	grantee_type varchar(8) NOT NULL,
	fk_grantee integer NOT NULL,
	date_creation datetime NOT NULL,
	fk_user_creat integer NOT NULL
) ENGINE=innodb;
