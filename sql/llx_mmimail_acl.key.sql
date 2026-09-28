ALTER TABLE llx_mmimail_acl ADD UNIQUE INDEX uk_mmimail_acl (fk_account, grantee_type, fk_grantee);
