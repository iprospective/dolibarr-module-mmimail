ALTER TABLE llx_mmimail_folderstate ADD UNIQUE INDEX uk_mmimail_folderstate (fk_account, folder);
