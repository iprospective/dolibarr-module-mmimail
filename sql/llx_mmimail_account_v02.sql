-- RM4091 : collecte sélective et boîte en lecture seule.
--
-- allow_write vaut 0 PAR DÉFAUT, et c'est le point important : un compte
-- nouvellement configuré ne peut RIEN modifier sur la boîte — ni drapeau, ni
-- déplacement, ni dépôt. On l'ouvre explicitement quand on a vu le module à
-- l'œuvre, pas avant. Brancher un module neuf sur sa propre messagerie et
-- découvrir que des messages ont bougé n'est pas une expérience qu'on propose.
ALTER TABLE llx_mmimail_account ADD COLUMN IF NOT EXISTS allow_write smallint DEFAULT 0 NOT NULL AFTER sync_state;

-- Ce qu'on indexe : 'linked' = seulement les messages dont une adresse est
-- rattachée à un tiers ou un contact Dolibarr. 'all' = tout le dossier.
-- 'linked' par défaut : c'est ce qui garde la base petite, et le webmail lit la
-- boîte EN DIRECT pour le reste, donc rien n'est inaccessible.
ALTER TABLE llx_mmimail_account ADD COLUMN IF NOT EXISTS collect_scope varchar(16) DEFAULT 'linked' NOT NULL AFTER allow_write;

-- Liste BLANCHE de dossiers. Vide = tous les dossiers sauf les exclus.
-- Renseignée = ces dossiers et leurs sous-dossiers, rien d'autre.
ALTER TABLE llx_mmimail_account ADD COLUMN IF NOT EXISTS folders_included text AFTER folders_excluded;

-- Dossiers spéciaux à collecter, séparés par des virgules (sent, trash, drafts,
-- junk). Seul 'sent' par défaut : c'est la moitié manquante de chaque échange.
-- Un brouillon n'a jamais été envoyé, une corbeille a été vidée volontairement,
-- et les indésirables sont du bruit — on les ajoute si on les veut.
ALTER TABLE llx_mmimail_account ADD COLUMN IF NOT EXISTS collect_specials varchar(64) DEFAULT 'sent' NOT NULL AFTER folders_included;

-- Dossiers « sémantiques » : le parent sous lequel sont rangés les clients, les
-- fournisseurs. Sert à deviner le rattachement quand l'adresse ne suffit pas, et
-- à présenter l'arborescence.
ALTER TABLE llx_mmimail_account ADD COLUMN IF NOT EXISTS folder_customers varchar(255) AFTER folder_junk;
ALTER TABLE llx_mmimail_account ADD COLUMN IF NOT EXISTS folder_suppliers varchar(255) AFTER folder_customers;
