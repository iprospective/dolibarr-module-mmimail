-- Corps nettoyé, en table séparée pour garder llx_mmimail_message étroite.
-- Index plein texte : llx_mmimail_body.key.sql (RM4273).
CREATE TABLE llx_mmimail_body(
	fk_message integer PRIMARY KEY NOT NULL,
	body_text mediumtext,
	is_truncated smallint DEFAULT 0 NOT NULL
) ENGINE=innodb;
