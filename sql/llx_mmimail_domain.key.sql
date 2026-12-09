-- Un domaine n'appartient qu'à UN tiers : sans cette contrainte, deux fiches
-- pourraient le revendiquer et le rattachement deviendrait arbitraire.
ALTER TABLE llx_mmimail_domain ADD UNIQUE INDEX uk_mmimail_domain (entity, domain);
ALTER TABLE llx_mmimail_domain ADD INDEX idx_mmimail_domain_soc (fk_soc);
