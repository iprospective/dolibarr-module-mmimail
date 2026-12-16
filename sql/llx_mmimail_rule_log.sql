-- RM3337 : ce que les règles ont fait — ou auraient fait, en simulation.
--
-- Sans journal, une règle qui déplace un message le fait disparaître de la
-- boîte de réception sans explication. Chaque application y laisse une ligne :
-- quelle règle, sur quel message, quelle action, avec quel résultat.
--
-- `fk_message` est NULL pour un message EXCLU de l'index : il n'a pas de ligne
-- dans llx_mmimail_message, on garde alors son Message-ID et son sujet.
CREATE TABLE llx_mmimail_rule_log(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_rule integer NOT NULL,
	fk_message integer,
	fk_account integer,
	message_id varchar(255),
	subject varchar(255),
	action varchar(32) NOT NULL,
	-- 'done' | 'simulated' | 'skipped' | 'error'
	result varchar(16) NOT NULL,
	detail varchar(255),
	date_creation datetime NOT NULL
) ENGINE=innodb;
