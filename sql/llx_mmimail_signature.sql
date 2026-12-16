-- RM3337 : signatures multiples par compte.
--
-- Une par défaut, d'autres au choix (formelle, courte, en anglais…). Le contenu
-- porte des variables remplacées à l'envoi depuis la fiche de l'utilisateur et
-- de la société : {FULLNAME}, {FIRSTNAME}, {LASTNAME}, {JOB}, {PHONE},
-- {MOBILE}, {EMAIL}, {COMPANY}. Une signature n'est donc écrite qu'une fois
-- pour toute une équipe qui partage un compte.
CREATE TABLE llx_mmimail_signature(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_account integer NOT NULL,
	label varchar(128) NOT NULL,
	content text NOT NULL,
	is_default smallint DEFAULT 0 NOT NULL,
	position integer DEFAULT 0 NOT NULL,
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer,
	fk_user_modif integer
) ENGINE=innodb;
