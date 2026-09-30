ALTER TABLE llx_mmimail_message ADD INDEX IF NOT EXISTS idx_mmimail_message_dedup (dedup_key, date_msg);
ALTER TABLE llx_mmimail_message ADD INDEX IF NOT EXISTS idx_mmimail_message_trackid (trackid);
