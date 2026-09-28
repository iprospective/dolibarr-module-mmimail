-- Corps nettoyé, en table séparée pour garder llx_mmimail_message étroite.
-- L'index FULLTEXT est créé APRÈS la reprise de l'historique (RM3336).
CREATE TABLE llx_mmimail_body(
	fk_message integer PRIMARY KEY NOT NULL,
	body_text mediumtext,
	is_truncated smallint DEFAULT 0 NOT NULL
) ENGINE=innodb;
