-- RM4098 : domaines déclarés par tiers.
--
-- Une entreprise peut avoir PLUSIEURS domaines — calyclay.com et calyclay.shop
-- sont la même société. Le rattachement automatique ne savait deviner qu'un
-- seul domaine, celui de l'adresse portée par la fiche tiers, et seulement
-- quand aucun autre tiers ne la partageait.
--
-- Déclarer les domaines sert à DEUX choses : rattacher les emails à la bonne
-- fiche, et décider ce qu'on indexe quand le compte est en mode « linked ».
CREATE TABLE llx_mmimail_domain(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	domain varchar(255) NOT NULL,
	fk_soc integer NOT NULL,
	-- Un sous-domaine compte-t-il ? « mail.exemple.fr » appartient-il au
	-- domaine « exemple.fr » déclaré ? Oui par défaut, mais pas toujours
	-- souhaitable : « clients.hebergeur.com » ne désigne pas l'hébergeur.
	with_subdomains smallint DEFAULT 1 NOT NULL,
	-- Indexer les messages de ce domaine même sans adresse connue. C'est le
	-- but principal pour un domaine d'entreprise, mais on veut pouvoir
	-- déclarer un domaine pour le seul rattachement sans ouvrir l'indexation.
	collect smallint DEFAULT 1 NOT NULL,
	note_private text,
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer,
	fk_user_modif integer
) ENGINE=innodb;
