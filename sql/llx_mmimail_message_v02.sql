-- RM3346 : empreinte de dédoublonnage.
-- Deux exemplaires du MÊME email peuvent porter des Message-ID différents :
-- celui déposé par l'ERP dans les Envoyés et celui conservé par le client de
-- messagerie du commercial. L'empreinte (expéditeur, destinataires, sujet,
-- minute d'envoi) les rapproche là où l'identifiant ne suffit pas.
ALTER TABLE llx_mmimail_message ADD COLUMN IF NOT EXISTS dedup_key varchar(40) AFTER thread_key;
ALTER TABLE llx_mmimail_message ADD COLUMN IF NOT EXISTS trackid varchar(64) AFTER dedup_key;
