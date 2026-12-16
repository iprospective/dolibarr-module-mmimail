-- RM3337 : règles de tri appliquées à la collecte.
--
-- Une règle = des conditions (expéditeur, destinataire, sujet, dossier, tiers
-- rattaché) et des actions (déplacer, marquer lu, suivre, rattacher, exclure
-- de l'index). Elles s'appliquent dans l'ordre de `position`, et `stop_processing`
-- arrête l'évaluation des suivantes pour un message qui correspond.
--
-- Conditions et actions sont stockées en JSON : leur forme varie d'un type à
-- l'autre, et une table par type ajouterait des jointures sans rien garantir de
-- plus — la validation est faite à l'enregistrement, dans MmimailRule.
--
-- `simulate` : la règle est évaluée et JOURNALISÉE comme si elle agissait, mais
-- rien n'est modifié. C'est le moyen de voir ce qu'elle ferait sur le vrai flux
-- avant de lui confier une boîte.
CREATE TABLE llx_mmimail_rule(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	-- NULL : la règle vaut pour tous les comptes.
	fk_account integer,
	label varchar(255) NOT NULL,
	position integer DEFAULT 0 NOT NULL,
	active smallint DEFAULT 1 NOT NULL,
	simulate smallint DEFAULT 0 NOT NULL,
	-- 'all' : toutes les conditions, et 'any' : au moins une.
	match_mode varchar(8) DEFAULT 'all' NOT NULL,
	stop_processing smallint DEFAULT 0 NOT NULL,
	conditions text NOT NULL,
	actions text NOT NULL,
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer,
	fk_user_modif integer
) ENGINE=innodb;
